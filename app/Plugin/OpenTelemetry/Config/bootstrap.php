<?php
// Without the OpenTelemetry API on the include path there is nothing to do
if (!class_exists('OpenTelemetry\API\Globals')) {
    return;
}

CakeLog::config('otel', [
    'engine' => 'OpenTelemetry.OtelLog',
]);

$filters = Configure::read('Dispatcher.filters') ?: [];
$filters[] = 'OpenTelemetry.OtelDispatcher';
Configure::write('Dispatcher.filters', $filters);
