# Local development image for the Aspire AppHost (apphost.cs). The MISP
# checkout is bind-mounted at /var/www/MISP; nothing from it is baked in.
FROM php:8.3-apache

COPY --from=mlocati/php-extension-installer:2 /usr/bin/install-php-extensions /usr/local/bin/
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        git unzip gnupg mariadb-client postgresql-client supervisor \
        python3 python3-venv python3-dev build-essential libfuzzy-dev \
        libmagic1 \
    && rm -rf /var/lib/apt/lists/* \
    && install-php-extensions \
        pdo_mysql pdo_pgsql redis gd apcu bcmath intl zip pcntl sockets \
        opcache opentelemetry protobuf

# Tracing lives outside the checkout, so MISP's composer.json stays as it is.
# No Guzzle: a second copy mixes with the one in app/Vendor and breaks. No curl
# instrumentation: it traces the exports themselves.
RUN mkdir -p /opt/otel && cd /opt/otel \
    && export COMPOSER_ALLOW_SUPERUSER=1 \
    && composer init --no-interaction --name misp/aspire-otel \
    && composer config allow-plugins.php-http/discovery true \
    && composer config allow-plugins.tbachert/spi true \
    && composer require --no-interaction --no-progress \
        open-telemetry/sdk open-telemetry/exporter-otlp \
        open-telemetry/opentelemetry-auto-pdo \
        symfony/http-client nyholm/psr7
COPY otel-prepend.php /opt/otel/prepend.php

ENV OTEL_PHP_AUTOLOAD_ENABLED=true \
    OTEL_TRACES_EXPORTER=otlp \
    OTEL_METRICS_EXPORTER=otlp \
    OTEL_LOGS_EXPORTER=otlp \
    OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE=delta \
    OTEL_PROPAGATORS=tracecontext,baggage

RUN a2enmod rewrite \
    && sed -ri 's!/var/www/html!/var/www/MISP/app/webroot!g' \
        /etc/apache2/sites-available/000-default.conf \
    && { \
        echo 'memory_limit = 2048M'; \
        echo 'max_execution_time = 300'; \
        echo 'upload_max_filesize = 50M'; \
        echo 'post_max_size = 50M'; \
        echo 'opcache.revalidate_freq = 0'; \
        echo 'auto_prepend_file = /opt/otel/prepend.php'; \
    } > /usr/local/etc/php/conf.d/misp.ini

# Supervisor runs in this container, with the credentials from
# build/supervisor/supervisord.conf
ENV MISP_SETTING_MISP__python_bin=/opt/misp-venv/bin/python \
    MISP_SETTING_SimpleBackgroundJobs__supervisor_host=127.0.0.1 \
    MISP_SETTING_SimpleBackgroundJobs__supervisor_port=9001 \
    MISP_SETTING_SimpleBackgroundJobs__supervisor_user=supervisor \
    MISP_SETTING_SimpleBackgroundJobs__supervisor_password=supervisor

COPY database.php /usr/local/share/misp/database.php
COPY entrypoint.sh /usr/local/bin/misp-entrypoint
RUN sed -i 's/\r$//' /usr/local/bin/misp-entrypoint \
    && chmod +x /usr/local/bin/misp-entrypoint

WORKDIR /var/www/MISP
ENTRYPOINT ["misp-entrypoint"]
