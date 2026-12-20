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
App::uses('TraceTool', 'Tools');
$handler = Configure::read('Exception.handler');
if (is_callable($handler)) {
    Configure::write(
        'Exception.handler',
        static function ($exception) use ($handler) {
            $code = (int)$exception->getCode();
            if (
                $exception instanceof PDOException ||
                $code < 400 || $code >= 500
            ) {
                $class = get_class($exception);
                $span = \OpenTelemetry\API\Trace\Span::getCurrent();
                $span->recordException($exception, [
                    'exception.message' => $class,
                    'exception.stacktrace' => TraceTool::stackTrace(
                        $exception,
                        $class
                    ),
                ]);
                $span->setStatus(
                    \OpenTelemetry\API\Trace\StatusCode::STATUS_ERROR
                );
            }
            return call_user_func($handler, $exception);
        }
    );
}
