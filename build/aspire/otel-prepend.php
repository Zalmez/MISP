<?php
/**
 * auto_prepend_file of the Aspire development image: puts the OpenTelemetry
 * SDK, kept outside the checkout, on the include path. The OpenTelemetry
 * plugin and TraceTool take it from there.
 */
if (!getenv('OTEL_EXPORTER_OTLP_ENDPOINT')) {
    return;
}

// A command traces only as part of a trace that started elsewhere; without
// this the long-running workers export each query as a trace of its own
if (PHP_SAPI === 'cli') {
    putenv('OTEL_TRACES_SAMPLER=parentbased_always_off');
    $_SERVER['OTEL_TRACES_SAMPLER'] = 'parentbased_always_off';
}

require '/opt/otel/vendor/autoload.php';
