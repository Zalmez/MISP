<?php
App::uses('DispatcherFilter', 'Routing');
App::uses('Inflector', 'Utility');

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\ScopeInterface;

/**
 * Opens the server span of a request and records the request metrics. Both
 * are closed on shutdown, which a request ending in an exception reaches too.
 */
class OtelDispatcher extends DispatcherFilter
{
    const METHODS = [
        'GET', 'HEAD', 'POST', 'PUT', 'DELETE',
        'CONNECT', 'OPTIONS', 'TRACE', 'PATCH', 'QUERY',
    ];

    // Identifiers are kept in url.path, anything else may be a secret
    const IDENTIFIER = '/^(?:\d{1,19}'
        . '|[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})$/i';

    // A named parameter as MISP spells them; other text before a colon is
    // part of an argument
    const NAME = '/^[a-z][a-z0-9_]{0,63}$/i';

    // The default boundaries of the SDK are meant for milliseconds
    const DURATION_BUCKETS = [
        0.005, 0.01, 0.025, 0.05, 0.075, 0.1, 0.25, 0.5, 0.75, 1, 1.5, 2,
        2.5, 5, 7.5, 10, 30, 60, 120, 300,
    ];

    // In MiB; PHP reports its peak memory in steps of 2 MiB
    const MEMORY_BUCKETS = [
        2, 4, 6, 8, 12, 16, 24, 32, 48, 64, 96, 128, 192, 256, 384, 512, 768,
        1024, 1536, 2048,
    ];

    const TRUST_SETTING = 'Plugin.OpenTelemetry_trust_traceparent';

    public $priority = 1;

    /** @var bool */
    private static $started = false;

    public function beforeDispatch(CakeEvent $event)
    {
        // A dispatch from within a request (requestAction) is part of the
        // request that is already traced
        if (self::$started) {
            return;
        }
        self::$started = true;
        $request = $event->data['request'];
        $original = (string)$request->method();
        $method = self::method($original);
        $scheme = $request->is('ssl') ? 'https' : 'http';
        $start = $_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true);
        $headers = function_exists('getallheaders') ? getallheaders() : [];

        $builder = Globals::tracerProvider()
            ->getTracer('misp')
            ->spanBuilder($method === '_OTHER' ? 'HTTP' : $method)
            ->setSpanKind(SpanKind::KIND_SERVER)
            ->setStartTimestamp((int)($start * 1e9))
            ->setAttribute('http.request.method', $method)
            ->setAttribute('url.scheme', $scheme)
            ->setAttribute('url.path', self::path('/' . $request->url));
        if ($method === '_OTHER') {
            $builder->setAttribute(
                'http.request.method_original',
                substr($original, 0, 32)
            );
        }
        list($host, $port) = self::server((string)$request->host(), $scheme);
        if ($host !== null) {
            $builder->setAttribute('server.address', $host);
            $builder->setAttribute('server.port', $port);
        }
        $agent = (string)$request->header('User-Agent');
        if ($agent !== '') {
            $builder->setAttribute('user_agent.original', $agent);
        }

        // The caller is not authenticated yet: its trace is continued only
        // on request, otherwise it is linked from a trace of our own
        $remote = Globals::propagator()->extract($headers);
        if (self::trustsCaller()) {
            $builder->setParent($remote);
        } else {
            $builder->setParent(false);
            $context = Span::fromContext($remote)->getContext();
            if ($context->isValid()) {
                $builder->addLink($context);
            }
        }

        $span = $builder->startSpan();
        $scope = $span->activate();

        register_shutdown_function(
            function () use (
                $request,
                $span,
                $scope,
                $method,
                $scheme,
                $start
            ) {
                $this->finish(
                    $request,
                    $span,
                    $scope,
                    $method,
                    $scheme,
                    $start
                );
            }
        );
    }

    private function finish(
        CakeRequest $request,
        SpanInterface $span,
        ScopeInterface $scope,
        $method,
        $scheme,
        $start
    ) {
        $status = http_response_code();
        $attributes = [
            'http.request.method' => $method,
            'http.response.status_code' => $status,
            'url.scheme' => $scheme,
        ];
        $route = self::route($request->params);
        if ($route !== null) {
            $attributes['http.route'] = $route;
            $span->updateName(
                ($method === '_OTHER' ? 'HTTP' : $method) . ' ' . $route
            );
            $span->setAttribute('http.route', $route);
            $span->setAttribute(
                'url.path',
                self::path('/' . $request->url, $request->params, $route)
            );
        }
        $span->setAttribute('http.response.status_code', $status);
        if ($status >= 500) {
            $attributes['error.type'] = (string)$status;
            $span->setAttribute('error.type', (string)$status);
            $span->setStatus(StatusCode::STATUS_ERROR);
        }

        $meter = Globals::meterProvider()->getMeter('misp');
        $meter->createHistogram(
            'http.server.request.duration',
            's',
            'Duration of HTTP server requests',
            ['ExplicitBucketBoundaries' => self::DURATION_BUCKETS]
        )->record(microtime(true) - $start, $attributes);
        $meter->createHistogram(
            'misp.request.memory.peak',
            'By',
            'Peak memory allocated by PHP for a request',
            ['ExplicitBucketBoundaries' => array_map(
                static function ($mib) {
                    return $mib * 1048576;
                },
                self::MEMORY_BUCKETS
            )]
        )->record(memory_get_peak_usage(true), $attributes);

        $scope->detach();
        $span->end();

        // Under FPM the response goes out before the export that follows
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
    }

    /**
     * Settings from the environment and the database are loaded by the
     * controller, after this filter, so the variable is read here.
     *
     * @return bool Whether to continue the trace of the caller
     */
    private static function trustsCaller()
    {
        $name = 'MISP_SETTING_' . str_replace('.', '__', self::TRUST_SETTING);
        $value = getenv($name);
        if ($value === false) {
            $value = Configure::read(self::TRUST_SETTING);
        }
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * @param string $method
     * @return string A known HTTP method in upper case, or _OTHER
     */
    public static function method($method)
    {
        $method = strtoupper((string)$method);
        return in_array($method, self::METHODS, true) ? $method : '_OTHER';
    }

    /**
     * The route of a request that reached an action of a loaded controller.
     * The dispatcher has loaded the controller class by the time the request
     * ends, so a class that is not there was never dispatched to.
     *
     * @param array $params Routing parameters of the request
     * @param string $base Class every controller extends
     * @return string|null Null when no action was routed to
     */
    public static function route(array $params, $base = 'Controller')
    {
        $name = $params['controller'] ?? null;
        $action = $params['action'] ?? null;
        if (!$name || !$action || !is_string($name) || !is_string($action)) {
            return null;
        }
        $class = Inflector::camelize($name) . 'Controller';
        if (
            !class_exists($class, false) ||
            !is_subclass_of($class, $base)
        ) {
            return null;
        }
        $controller = new ReflectionClass($class);
        if ($controller->isAbstract() || !$controller->hasMethod($action)) {
            return null;
        }
        $action = $controller->getMethod($action);
        if (
            !$action->isPublic() || $action->name[0] === '_' ||
            method_exists($base, $action->name)
        ) {
            return null;
        }
        $name = substr($controller->getName(), 0, -strlen('Controller'));
        $route = '/' . Inflector::underscore($name) . '/' . $action->name;
        if (!empty($params['plugin']) && is_string($params['plugin'])) {
            $route = '/' . Inflector::underscore($params['plugin']) . $route;
        }
        return $route;
    }

    /**
     * @param string $path Path as requested
     * @param array $params Routing parameters, once there is a route
     * @param string|null $route
     * @return string The path with every argument that is not a plain
     *                identifier replaced
     */
    public static function path($path, array $params = [], $route = null)
    {
        if ($route === null) {
            $segments = explode('/', trim((string)$path, '/'));
            foreach ($segments as $i => $segment) {
                $segments[$i] = $i < 2 ?
                    substr($segment, 0, 64) : self::argument($segment);
            }
            return '/' . implode('/', $segments);
        }
        foreach ((array)($params['pass'] ?? []) as $argument) {
            $route .= '/' . self::argument($argument);
        }
        foreach ((array)($params['named'] ?? []) as $name => $argument) {
            $route .= '/' . (preg_match(self::NAME, (string)$name) ?
                $name . ':' . self::argument($argument) :
                '{redacted}:{redacted}');
        }
        return $route;
    }

    private static function argument($value)
    {
        $keep = is_scalar($value) &&
            preg_match(self::IDENTIFIER, (string)$value);
        return $keep ? (string)$value : '{redacted}';
    }

    /**
     * @param string $host Host header
     * @param string $scheme
     * @return array Host name without port, and the port
     */
    public static function server($host, $scheme)
    {
        $parts = parse_url($scheme . '://' . $host);
        $name = is_array($parts) ? trim($parts['host'] ?? '', '[]') : '';
        if (!preg_match('/^[a-z0-9._:-]{1,255}$/i', $name)) {
            return [null, null];
        }
        return [
            strtolower($name),
            $parts['port'] ?? ($scheme === 'https' ? 443 : 80),
        ];
    }
}
