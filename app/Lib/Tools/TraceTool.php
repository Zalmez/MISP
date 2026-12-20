<?php

/**
 * Distributed tracing for the code paths that leave the current process:
 * outgoing HTTP requests, background jobs and child processes. Everything
 * here does nothing unless the OpenTelemetry API is installed.
 */
class TraceTool
{
    /** @var bool|null */
    private static $enabled;

    /**
     * @return bool
     */
    public static function enabled()
    {
        if (self::$enabled === null) {
            self::$enabled = class_exists('OpenTelemetry\API\Globals');
        }
        return self::$enabled;
    }

    /**
     * @return array W3C trace context headers of the current span, if any
     */
    public static function carrier()
    {
        $carrier = [];
        if (self::enabled()) {
            \OpenTelemetry\API\Globals::propagator()->inject($carrier);
        }
        return $carrier;
    }

    /**
     * @param array $carrier
     * @return array Environment variables that hand the context to a child
     */
    public static function environment(array $carrier)
    {
        $environment = [];
        foreach (['traceparent', 'tracestate'] as $header) {
            if (isset($carrier[$header]) && is_string($carrier[$header])) {
                $environment[strtoupper($header)] = $carrier[$header];
            }
        }
        return $environment;
    }

    /**
     * Puts the context of the current span in the environment of this
     * process, for the child process started next to continue the trace.
     *
     * @return array The values it replaced, for restoreEnvironment()
     */
    public static function exportContext()
    {
        $trace = self::environment(self::carrier());
        if (!$trace || !function_exists('putenv')) {
            return [];
        }
        $previous = [];
        foreach ($trace + ['TRACESTATE' => null] as $name => $value) {
            $previous[$name] = getenv($name, true);
            putenv($value === null ? $name : "$name=$value");
        }
        return $previous;
    }

    /**
     * @param array $previous
     * @return void
     */
    public static function restoreEnvironment(array $previous)
    {
        foreach ($previous as $name => $value) {
            putenv($value === false ? $name : "$name=$value");
        }
    }

    /**
     * @return array Trace context this process was started with
     */
    public static function inheritedCarrier()
    {
        $carrier = [];
        foreach (['traceparent', 'tracestate'] as $header) {
            $value = getenv(strtoupper($header));
            if ($value !== false && $value !== '') {
                $carrier[$header] = $value;
            }
        }
        return $carrier;
    }

    /**
     * Starts a span and makes it the current one.
     *
     * @param string $name
     * @param string $kind internal, client or consumer
     * @param array $attributes
     * @param array|null $parent Carrier of a remote parent, instead of the
     *                           current span
     * @return callable Ends the span: fn(array $attributes = [],
     *                  Throwable|string|null $error = null,
     *                  ?string $name = null)
     */
    public static function start(
        $name,
        $kind = 'internal',
        array $attributes = [],
        $parent = null
    ) {
        if (!self::enabled()) {
            return static function () {
            };
        }

        $kinds = [
            'client' => \OpenTelemetry\API\Trace\SpanKind::KIND_CLIENT,
            'consumer' => \OpenTelemetry\API\Trace\SpanKind::KIND_CONSUMER,
            'internal' => \OpenTelemetry\API\Trace\SpanKind::KIND_INTERNAL,
        ];
        $builder = \OpenTelemetry\API\Globals::tracerProvider()
            ->getTracer('misp')
            ->spanBuilder($name)
            ->setSpanKind($kinds[$kind] ?? $kinds['internal'])
            ->setAttributes($attributes);
        if ($parent !== null) {
            $builder->setParent(
                \OpenTelemetry\API\Globals::propagator()->extract($parent)
            );
        }
        $span = $builder->startSpan();
        $scope = $span->activate();

        return static function (
            array $attributes = [],
            $error = null,
            $name = null
        ) use (
            $span,
            $scope
        ) {
            $span->setAttributes($attributes);
            if ($name !== null) {
                $span->updateName($name);
            }
            if ($error instanceof Throwable) {
                $message = self::redactText($error->getMessage());
                $span->recordException($error, [
                    'exception.message' => $message,
                    'exception.stacktrace' => self::stackTrace(
                        $error,
                        $message
                    ),
                ]);
                $span->setAttribute('error.type', get_class($error));
                $error = $message;
            } elseif ($error !== null) {
                $error = self::redactText($error);
            }
            if ($error !== null) {
                $span->setStatus(
                    \OpenTelemetry\API\Trace\StatusCode::STATUS_ERROR,
                    (string)$error
                );
            }
            $scope->detach();
            $span->end();
        };
    }

    /**
     * Exports what is queued, for a process that will not reach the
     * exporter's own shutdown function.
     *
     * @return void
     */
    public static function flush()
    {
        if (!self::enabled()) {
            return;
        }
        $providers = [
            \OpenTelemetry\API\Globals::tracerProvider(),
            \OpenTelemetry\API\Globals::loggerProvider(),
        ];
        foreach ($providers as $provider) {
            if (method_exists($provider, 'forceFlush')) {
                $provider->forceFlush();
            }
        }
    }

    /**
     * @param string $url
     * @return string The URL without credentials, query string, fragment
     *                and path segments that look like a token
     */
    public static function redactUrl($url)
    {
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['host'])) {
            return '';
        }
        $redacted = ($parts['scheme'] ?? 'http') . '://' . $parts['host'];
        if (isset($parts['port'])) {
            $redacted .= ':' . $parts['port'];
        }
        $segments = explode('/', $parts['path'] ?? '/');
        foreach ($segments as $i => $segment) {
            if (self::looksLikeToken($segment)) {
                $segments[$i] = '{redacted}';
            }
        }
        return $redacted . implode('/', $segments);
    }

    /**
     * @param string $text
     * @return string The text with every URL in it redacted
     */
    public static function redactText($text)
    {
        return preg_replace_callback(
            '~\bhttps?://\S+~i',
            static function (array $match) {
                $url = rtrim($match[0], '.,;:)]}>"\'');
                return self::redactUrl($url)
                    . substr($match[0], strlen($url));
            },
            (string)$text
        );
    }

    /**
     * @param string $segment Part of a URL path
     * @return bool True for 20 or more characters that mix letters and
     *              digits and are not a UUID
     */
    private static function looksLikeToken($segment)
    {
        $name = preg_replace('/\.[a-z0-9]{1,5}$/i', '', $segment);
        $uuid = '/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i';
        if (strlen($name) < 20 || preg_match($uuid, $name)) {
            return false;
        }
        return preg_match('/[a-z]/i', $name) && preg_match('/\d/', $name);
    }

    /**
     * The stack trace the SDK records carries each message as it is.
     *
     * @param Throwable $error
     * @param string $message
     * @return string
     */
    public static function stackTrace($error, $message)
    {
        $trace = get_class($error) . ': ' . $message;
        // A frame names a function and the place it was called from
        $file = $error->getFile();
        $line = $error->getLine();
        $frames = $error->getTrace();
        $frames[] = ['function' => '{main}'];
        foreach ($frames as $frame) {
            $trace .= "\n\tat " . ($frame['class'] ?? '')
                . ($frame['type'] ?? '') . $frame['function']
                . '(' . basename($file ?? '?') . ':' . ($line ?? 0) . ')';
            $file = $frame['file'] ?? null;
            $line = $frame['line'] ?? null;
        }
        $cause = $error->getPrevious();
        if ($cause !== null) {
            $trace .= "\nCaused by: " . self::stackTrace(
                $cause,
                self::redactText($cause->getMessage())
            );
        }
        return $trace;
    }
}
