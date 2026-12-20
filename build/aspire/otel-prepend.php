<?php
/**
 * auto_prepend_file of the Aspire development image: puts the OpenTelemetry
 * SDK, kept outside the checkout, on the include path. The OpenTelemetry
 * plugin and TraceTool take it from there.
 */
if (!getenv('OTEL_EXPORTER_OTLP_ENDPOINT')) {
    return;
}

$role = 'web';
if (PHP_SAPI === 'cli') {
    $worker = array_intersect(
        ['start_worker', 'scheduler_worker'],
        $_SERVER['argv'] ?? []
    );
    if ($worker) {
        $role = 'worker';
    } else {
        $role = getenv('BACKGROUND_JOB_ID') === false ? 'cli' : 'job';
    }

    // MISP_OTEL_TRACE_CLI=1 traces a command that no request started
    if (!$worker && getenv('MISP_OTEL_TRACE_CLI') && !getenv('TRACEPARENT')) {
        putenv('TRACEPARENT=00-' . bin2hex(random_bytes(16)) . '-'
            . bin2hex(random_bytes(8)) . '-01');
    }

    // A command traces only as part of a trace that started elsewhere;
    // without this the long-running workers export each query as a trace of
    // its own
    putenv('OTEL_TRACES_SAMPLER=parentbased_always_off');
    $_SERVER['OTEL_TRACES_SAMPLER'] = 'parentbased_always_off';

    // A worker has no later moment at which a batch would be sent
    putenv('OTEL_PHP_LOGS_PROCESSOR=simple');
    $_SERVER['OTEL_PHP_LOGS_PROCESSOR'] = 'simple';
}

$resource = getenv('OTEL_RESOURCE_ATTRIBUTES');
$resource = ($resource ? $resource . ',' : '') . 'misp.process.role=' . $role;
putenv('OTEL_RESOURCE_ATTRIBUTES=' . $resource);
$_SERVER['OTEL_RESOURCE_ATTRIBUTES'] = $resource;

require '/opt/otel/vendor/autoload.php';

// Build the SDK before MISP's autoloader can hand it the Guzzle of the
// checkout
\OpenTelemetry\API\Globals::tracerProvider();
