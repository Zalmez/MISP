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

// An uncaught error is part of the request it ended. Its message is left
// out: that goes to the log, with whatever data it carries
$handler = Configure::read('Exception.handler');
if (is_callable($handler)) {
    Configure::write(
        'Exception.handler',
        static function ($exception) use ($handler) {
            $code = $exception instanceof CakeException ?
                (int)$exception->getCode() : 500;
            if ($code < 400 || $code >= 500) {
                $span = \OpenTelemetry\API\Trace\Span::getCurrent();
                $span->recordException($exception, [
                    'exception.message' => get_class($exception),
                ]);
                $span->setStatus(
                    \OpenTelemetry\API\Trace\StatusCode::STATUS_ERROR
                );
            }
            return call_user_func($handler, $exception);
        }
    );
}
