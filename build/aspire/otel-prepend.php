<?php
/**
 * auto_prepend_file of the Aspire development image: puts the OpenTelemetry
 * SDK, kept outside the checkout, on the include path of web requests. The
 * OpenTelemetry plugin takes it from there. Not on the command line, where
 * the long-running workers would trace every query as a trace of its own.
 */
if (PHP_SAPI === 'cli' || !getenv('OTEL_EXPORTER_OTLP_ENDPOINT')) {
    return;
}

require '/opt/otel/vendor/autoload.php';
