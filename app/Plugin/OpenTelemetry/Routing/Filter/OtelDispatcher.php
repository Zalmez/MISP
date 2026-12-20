<?php
App::uses('DispatcherFilter', 'Routing');

use OpenTelemetry\API\Globals;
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
    public $priority = 1;

    public function beforeDispatch(CakeEvent $event)
    {
        $request = $event->data['request'];
        $method = $request->method();
        $start = $_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true);
        $headers = function_exists('getallheaders') ? getallheaders() : [];

        $span = Globals::tracerProvider()
            ->getTracer('misp')
            ->spanBuilder($method)
            ->setParent(Globals::propagator()->extract($headers))
            ->setSpanKind(SpanKind::KIND_SERVER)
            ->setStartTimestamp((int)($start * 1e9))
            ->setAttribute('http.request.method', $method)
            ->setAttribute('url.path', '/' . $request->url)
            ->setAttribute('server.address', (string)$request->host())
            ->setAttribute(
                'user_agent.original',
                (string)$request->header('User-Agent')
            )
            ->startSpan();
        $scope = $span->activate();

        register_shutdown_function(
            function () use ($request, $span, $scope, $method, $start) {
                $this->finish($request, $span, $scope, $method, $start);
            }
        );
    }

    private function finish(
        CakeRequest $request,
        SpanInterface $span,
        ScopeInterface $scope,
        $method,
        $start
    ) {
        $status = http_response_code();
        $attributes = [
            'http.request.method' => $method,
            'http.response.status_code' => $status,
        ];
        $route = self::route($request->params);
        if ($route !== null) {
            $attributes['http.route'] = $route;
            $span->updateName($method . ' ' . $route);
            $span->setAttribute('http.route', $route);
        }
        $span->setAttribute('http.response.status_code', $status);
        if ($status >= 500) {
            $span->setStatus(StatusCode::STATUS_ERROR);
        }

        $meter = Globals::meterProvider()->getMeter('misp');
        $meter->createHistogram(
            'http.server.request.duration',
            's',
            'Duration of HTTP server requests'
        )->record(microtime(true) - $start, $attributes);
        $meter->createHistogram(
            'misp.request.memory.peak',
            'By',
            'Peak memory allocated by PHP for a request'
        )->record(memory_get_peak_usage(true), $attributes);

        $scope->detach();
        $span->end();
    }

    /**
     * @param array $params Routing parameters of the request
     * @return string|null Null before the request has been routed
     */
    public static function route(array $params)
    {
        if (empty($params['controller']) || empty($params['action'])) {
            return null;
        }
        $route = '/' . $params['controller'] . '/' . $params['action'];
        if (!empty($params['plugin'])) {
            $route = '/' . $params['plugin'] . $route;
        }
        return $route;
    }
}
