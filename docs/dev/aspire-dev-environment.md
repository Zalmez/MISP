# Aspire development environment

`apphost.cs` runs this checkout in a development container (PHP 8.3, Apache,
supervisor workers) with Redis and MariaDB or PostgreSQL, and shows logs,
traces and metrics in the Aspire dashboard. Development only: default
credentials and a superuser database account.

Prerequisites: Docker, a .NET SDK that runs file-based apps (10 or later),
the Aspire CLI in the version `apphost.cs` pins, and the git submodules
(`git submodule update --init --recursive`).

## Start and stop

From the repository root:

```bash
aspire start          # background; `aspire run` stays in the foreground
aspire ps             # dashboard URL including its login token
aspire describe       # resources, their state and the MISP URL
aspire logs misp      # entrypoint, worker and MISP log output
aspire stop
```

The first start builds the image, runs `composer install` and fills the
Python venv. `aspire stop` leaves Redis and the database running: they are
persistent containers, and the database has a data volume of its own.

## Database engine

MariaDB 10.11 is the default. `MISP_DB_ENGINE=postgres` in the environment of
the shell that starts the AppHost selects PostgreSQL; any other value than
`mariadb` or `postgres` is refused. In PowerShell:
`$env:MISP_DB_ENGINE = 'postgres'; aspire start`.

The AppHost passes `MISP_DB_ENGINE`, `MISP_DB_HOST`, `_PORT`, `_USER`,
`_PASSWORD` and `_NAME` to the container; `build/aspire/database.php` reads
them. Each engine has its own container and data. Only the selected engine is
started, but the container of the other one keeps running after a switch
until it is removed (`docker rm -f mariadb-<suffix>` or `postgres-<suffix>`).

## URLs and login

- MISP: the `http` URL of `misp` in `aspire describe`; the port changes with
  each start.
- Dashboard: the URL with the login token from `aspire ps`.
- Login `admin@admin.test` / `admin`; a new password is asked at first login.
- Auth key: printed once in `aspire logs misp`, under `[misp] Admin auth key`,
  on the start that fills an empty database. Later: `User change_authkey
  admin@admin.test` through cake.

## cake and PHPUnit

```bash
C=$(docker ps --format '{{.Names}}' | grep '^misp-')
docker exec -u www-data $C php app/Console/cake.php \
    -working /var/www/MISP/app Admin getSetting MISP.baseurl
docker exec -u www-data $C php -d auto_prepend_file= \
    app/Vendor/bin/phpunit app/Test/
```

Run `cake.php` through `php`, as `www-data`, with an absolute `-working`: a
relative one leaves paths in CakePHP's class cache that no other process can
resolve. `-d auto_prepend_file=` runs PHPUnit without the OpenTelemetry SDK.
Git Bash on Windows rewrites the paths unless `MSYS_NO_PATHCONV=1` is set.

## What the container writes

Into the checkout, all gitignored: `app/Config/bootstrap.php`, `core.php`,
`config.php` and `database.php`, `app/Vendor` and `app/composer.lock`. The
config files are created only when missing. The entrypoint warns when an
existing `database.php` takes the place of `MISP_DB_*`, or an existing
`bootstrap.php` does not load the OpenTelemetry plugin.

`app/tmp` is a tmpfs inside the container: logs, caches and sessions are gone
after a restart and never reach the checkout. `error.log` and `debug.log` are
part of `aspire logs misp`.

## Telemetry

What is exported, and what it contains, is described in
`app/Plugin/OpenTelemetry/README.md`. Specific to this environment:

- The dashboard works out which resource a database span went to only once
  its UI has been opened in a browser. Until then `aspire otel
  spans` lists those spans without a destination.
- A cake command is traced when a traced request started it, or with
  `MISP_OTEL_TRACE_CLI=1` in its environment.
- The health check requests `/users/login` about every 30 seconds; each
  one is a trace.
- Every SQL statement is a span that carries the statement in full. The
  dashboard keeps what it receives under `~/.aspire/dashboard/runs`.
