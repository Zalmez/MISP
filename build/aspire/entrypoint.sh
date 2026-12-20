#!/usr/bin/env bash
set -euo pipefail

MISP=/var/www/MISP
APP=$MISP/app
VENV=/opt/misp-venv

# Not app/Console/cake: a Windows checkout gives that script CRLF endings
cake() {
    runuser -u www-data -- php -q "$APP/Console/cake.php" -working "$APP" "$@"
}

# Aspire's development certificate secures the dashboard's OTLP endpoint;
# PHP's curl reads the system bundle only, not SSL_CERT_DIR
if [ -d /usr/lib/ssl/aspire/certs ]; then
    for pem in /usr/lib/ssl/aspire/certs/*.pem; do
        cp "$pem" "/usr/local/share/ca-certificates/$(basename "$pem" .pem).crt"
    done
    update-ca-certificates > /dev/null
fi

for f in bootstrap core config; do
    [ -f "$APP/Config/$f.php" ] \
        || cp "$APP/Config/$f.default.php" "$APP/Config/$f.php"
done
[ -f "$APP/Config/database.php" ] \
    || cp /usr/local/share/misp/database.php "$APP/Config/database.php"
mkdir -p "$APP/tmp/logs"

if [ ! -f "$APP/Vendor/autoload.php" ]; then
    echo "[misp] Installing PHP dependencies"
    (cd "$APP" && COMPOSER_ALLOW_SUPERUSER=1 \
        composer install --no-interaction --no-progress)
fi

if [ ! -f "$VENV/.installed" ]; then
    echo "[misp] Installing Python dependencies"
    python3 -m venv "$VENV"
    if "$VENV/bin/pip" install --no-cache-dir -r "$MISP/requirements.txt"; then
        touch "$VENV/.installed"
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
fi

fresh=0
if ! has_schema; then
    echo "[misp] Empty database: loading the install baseline"
    load_baseline
    fresh=1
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
supervisord -c /etc/supervisord.conf -l /tmp/supervisord.log
tail -n 0 -F /tmp/misp-workers.log /tmp/misp-workers-errors.log &

rm -f /var/run/apache2/apache2.pid
exec apache2-foreground
