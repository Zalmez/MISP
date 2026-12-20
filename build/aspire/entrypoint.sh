#!/usr/bin/env bash
set -euo pipefail

MISP=/var/www/MISP
APP=$MISP/app
VENV=/opt/misp-venv

# Not app/Console/cake: a Windows checkout gives that script CRLF endings
cake() {
    runuser -u www-data -- env HOME=/var/www/.home \
        php -q "$APP/Console/cake.php" -working "$APP" "$@"
}

# Aspire's development certificate secures the dashboard's OTLP endpoint;
# PHP's curl reads the system bundle only, not SSL_CERT_DIR
if [ -d /usr/lib/ssl/aspire/certs ]; then
    for pem in /usr/lib/ssl/aspire/certs/*.pem; do
        [ -e "$pem" ] || continue
        cp "$pem" "/usr/local/share/ca-certificates/$(basename "$pem" .pem).crt"
    done
    update-ca-certificates > /dev/null
fi

if [ ! -d "$APP/Lib/cakephp/lib" ]; then
    echo "[misp] ERROR: the git submodules are missing; run" \
        "'git submodule update --init --recursive' in the checkout" >&2
    exit 1
fi

# On a Linux host the bind mount keeps the owner of the checkout: MISP
# runs as that user, so it can write there
owner=$(stat -c %u "$MISP")
if [ "$owner" != 0 ] && [ "$owner" != "$(id -u www-data)" ]; then
    usermod -o -u "$owner" www-data
fi

for f in bootstrap core config; do
    [ -f "$APP/Config/$f.php" ] \
        || cp "$APP/Config/$f.default.php" "$APP/Config/$f.php"
done
# MISP saves its settings into config.php as www-data
chown www-data:www-data "$APP/Config/config.php"
if [ ! -f "$APP/Config/database.php" ]; then
    cp /usr/local/share/misp/database.php "$APP/Config/database.php"
elif ! cmp -s /usr/local/share/misp/database.php "$APP/Config/database.php"
then
    echo "[misp] WARNING: app/Config/database.php is not" \
        "build/aspire/database.php; MISP connects with what that file" \
        "says, not with MISP_DB_*"
fi
if [ -n "${OTEL_EXPORTER_OTLP_ENDPOINT:-}" ] \
    && ! grep -q "CakePlugin::load('OpenTelemetry'" "$APP/Config/bootstrap.php"
then
    echo "[misp] WARNING: app/Config/bootstrap.php does not load the" \
        "OpenTelemetry plugin, so every SQL statement becomes a trace of" \
        "its own. Copy the block from bootstrap.default.php"
fi

# app/tmp is a tmpfs: appends from several processes lose lines on a
# Windows bind mount
mkdir -p "$APP"/tmp/{logs,sessions,files,yara,cached_exports/rpz} \
    "$APP"/tmp/cache/{models,persistent,views,feeds,ingest,browscap}
touch "$APP/tmp/logs/error.log" "$APP/tmp/logs/debug.log"
chown -R www-data:www-data "$APP/tmp"

if [ ! -f "$APP/Vendor/autoload.php" ]; then
    echo "[misp] Installing PHP dependencies"
    (cd "$APP" && COMPOSER_ALLOW_SUPERUSER=1 \
        composer install --no-interaction --no-progress)
fi

requirements=$(sha256sum "$MISP/requirements.txt" | cut -d' ' -f1)
if [ "$(cat "$VENV/.installed" 2>/dev/null)" != "$requirements" ]; then
    echo "[misp] Installing Python dependencies"
    python3 -m venv "$VENV"
    if "$VENV/bin/pip" install --no-cache-dir -r "$MISP/requirements.txt"; then
        echo "$requirements" > "$VENV/.installed"
    else
        echo "[misp] WARNING: Python dependencies failed to install"
    fi
fi

if [ "${MISP_DB_ENGINE:-}" = "postgres" ]; then
    export PGPASSWORD=$MISP_DB_PASSWORD
    sql() {
        psql -h "$MISP_DB_HOST" -p "$MISP_DB_PORT" -U "$MISP_DB_USER" \
            -d "$MISP_DB_NAME" -v ON_ERROR_STOP=1 "$@"
    }
    has_schema() {
        [ "$(sql -tAc "SELECT to_regclass('public.admin_settings') IS NOT NULL")" = "t" ]
    }
    load_baseline() { sql -q -f "$MISP/INSTALL/POSTGRESQL.sql"; }
    # The baseline is loaded in one transaction
    baseline_complete() { true; }
else
    export MYSQL_PWD=$MISP_DB_PASSWORD
    sql() {
        mariadb --skip-ssl -h "$MISP_DB_HOST" -P "$MISP_DB_PORT" \
            -u "$MISP_DB_USER" "$MISP_DB_NAME" "$@"
    }
    has_schema() {
        [ -n "$(sql -N -e "SHOW TABLES LIKE 'admin_settings'")" ]
    }
    load_baseline() { sql < "$MISP/INSTALL/MARIADB.sql"; }
    # The last statement of the baseline fills schema_migrations; a
    # database from before that table has db_version instead
    baseline_complete() {
        if [ -n "$(sql -N -e "SHOW TABLES LIKE 'schema_migrations'")" ]; then
            [ "$(sql -N -e \
                'SELECT COUNT(*) FROM schema_migrations')" -gt 0 ]
        else
            [ -n "$(sql -N -e \
                "SELECT 1 FROM admin_settings WHERE setting = 'db_version'")" ]
        fi
    }
fi

fresh=0
if ! has_schema; then
    echo "[misp] Empty database: loading the install baseline"
    load_baseline
    fresh=1
elif ! baseline_complete; then
    echo "[misp] ERROR: the database holds a partly loaded baseline." \
        "Remove the data volume of the database and start again" >&2
    exit 1
fi

cake Admin runUpdates
if [ "$fresh" = 1 ]; then
    echo "[misp] Admin auth key (login admin@admin.test / admin):"
    cake User init
fi

mkdir -p /etc/supervisor/conf.d
sed -e 's/\r$//' "$MISP/build/supervisor/supervisord.conf" \
    > /etc/supervisord.conf
sed -e 's/\r$//' \
    -e "s#/home/runner/work/MISP/MISP/app/Console/cake#php -q $APP/Console/cake.php -working $APP#" \
    -e "s#/home/runner/work/MISP/MISP#$MISP#" \
    -e 's/^autostart=false/autostart=true/' \
    "$MISP/build/supervisor/50-workers.conf" \
    > /etc/supervisor/conf.d/50-workers.conf
rm -f /tmp/supervisor.sock /tmp/supervisord.pid
touch /tmp/misp-workers.log /tmp/misp-workers-errors.log
HOME=/var/www/.home supervisord -c /etc/supervisord.conf \
    -l /tmp/supervisord.log
tail -n 0 -F /tmp/misp-workers.log /tmp/misp-workers-errors.log \
    /tmp/supervisord.log "$APP/tmp/logs/error.log" \
    "$APP/tmp/logs/debug.log" &

rm -f /var/run/apache2/apache2.pid
exec apache2-foreground
