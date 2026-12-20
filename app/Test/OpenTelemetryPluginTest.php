<?php
/**
 * The parts of the OpenTelemetry plugin that work without the SDK: how a
 * CakeLog level becomes a severity number and a routed request a route.
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Vendor/autoload.php';
require_once __DIR__ . '/../Lib/cakephp/lib/Cake/Utility/Inflector.php';

if (!class_exists('App', false)) {
    class App
    {
        public static function uses($class, $package = null)
        {
        }
    }
}
if (!interface_exists('CakeLogInterface', false)) {
    interface CakeLogInterface
    {
        public function write($type, $message);
    }
}
if (!class_exists('DispatcherFilter', false)) {
    abstract class DispatcherFilter
    {
    }
}
// Other tests define a Controller of their own, without its methods
class OtelTestBaseController
{
    public function redirect()
    {
    }
}

class OtelTestEventsController extends OtelTestBaseController
{
    public function view($id = null)
    {
    }

    public function redirect()
    {
    }

    public function _hidden()
    {
    }

    protected function guarded()
    {
    }
}

abstract class OtelTestAbstractController extends OtelTestBaseController
{
    public function index()
    {
    }
}

require_once __DIR__ . '/../Plugin/OpenTelemetry/Lib/Log/Engine/OtelLog.php';
require_once __DIR__ . '/../Plugin/OpenTelemetry/Routing/Filter/OtelDispatcher.php';

class OpenTelemetryPluginTest extends TestCase
{
    private static function route(array $params)
    {
        return OtelDispatcher::route($params, 'OtelTestBaseController');
    }

    public function testPathKeepsOnlyTheNameOfANamedParameter(): void
    {
        $this->assertSame(
            '/events/index/{redacted}:{redacted}/{redacted}:{redacted}'
            . '/limit:10/searchall:{redacted}',
            OtelDispatcher::path('/x', ['named' => [
                'evil.example.com' => '8080',
                'user@example.com' => 'hunter2',
                'limit' => '10',
                'searchall' => 'secret',
            ]], '/events/index')
        );
    }

    public function testSeverityFollowsTheSyslogOrder(): void
    {
        $levels = [
            'debug', 'info', 'notice', 'warning',
            'error', 'critical', 'alert', 'emergency',
        ];
        $numbers = array_map(['OtelLog', 'severity'], $levels);
        $sorted = $numbers;
        sort($sorted);

        $this->assertSame($sorted, $numbers);
        $this->assertSame(count($levels), count(array_unique($numbers)));
        $this->assertSame(17, OtelLog::severity('error'));
    }

    public function testCustomLogTypeIsInfo(): void
    {
        $this->assertSame(9, OtelLog::severity('sql'));
    }

    public function testRouteOfARoutedRequest(): void
    {
        $this->assertSame('/otel_test_events/view', self::route([
            'plugin' => null,
            'controller' => 'otel_test_events',
            'action' => 'view',
            'pass' => ['12'],
        ]));
        $this->assertSame(
            '/assets/otel_test_events/view',
            self::route([
                'plugin' => 'assets',
                'controller' => 'otel_test_events',
                'action' => 'view',
            ])
        );
    }

    public function testRouteIsSpelledAsDeclared(): void
    {
        $this->assertSame('/otel_test_events/view', self::route([
            'controller' => 'OtelTestEvents',
            'action' => 'VIEW',
        ]));
    }

    public function testNoRouteBeforeRouting(): void
    {
        $this->assertNull(self::route([]));
        $this->assertNull(self::route(['controller' => 'events']));
    }

    public function testNoRouteWithoutAnAction(): void
    {
        $controller = 'otel_test_events';
        foreach (['nosuch', '_hidden', 'guarded', 'redirect'] as $action) {
            $this->assertNull(
                self::route(compact('controller', 'action')),
                $action
            );
        }
        $this->assertNull(self::route([
            'controller' => 'wp-login.php',
            'action' => 'index',
        ]));
        $this->assertNull(self::route([
            'controller' => 'otel_test_abstract',
            'action' => 'index',
        ]));
        $this->assertNull(self::route([
            'controller' => 'otel_dispatcher_filter',
            'action' => 'beforeDispatch',
        ]));
    }

    public function testUnknownMethodIsOther(): void
    {
        $this->assertSame('GET', OtelDispatcher::method('get'));
        $this->assertSame('PATCH', OtelDispatcher::method('PATCH'));
        $this->assertSame('_OTHER', OtelDispatcher::method('PROPFIND'));
        $this->assertSame('_OTHER', OtelDispatcher::method('x-override'));
    }

    public function testPathKeepsIdentifiersOnly(): void
    {
        $this->assertSame(
            '/users/password_reset/{redacted}',
            OtelDispatcher::path('/users/password_reset/s3cr3tT0ken')
        );
        $this->assertSame(
            '/attributes/downloadAttachment/{redacted}/12',
            OtelDispatcher::path(
                '/attributes/downloadAttachment/0123456789abcdef/12',
                ['pass' => ['0123456789abcdef', '12']],
                '/attributes/downloadAttachment'
            )
        );
        $this->assertSame(
            '/events/index/searchall:{redacted}/page:2',
            OtelDispatcher::path(
                '/events/index/searchall:apt/page:2',
                ['named' => ['searchall' => 'apt', 'page' => '2']],
                '/events/index'
            )
        );
        $uuid = '5f1c2a7e-0b1c-4d2e-9f3a-0a1b2c3d4e5f';
        $this->assertSame(
            '/events/view/' . $uuid,
            OtelDispatcher::path('/events/view/' . $uuid)
        );
    }

    public function testServerAddressAndPort(): void
    {
        $this->assertSame(
            ['localhost', 8443],
            OtelDispatcher::server('LocalHost:8443', 'https')
        );
        $this->assertSame(
            ['misp.example.org', 443],
            OtelDispatcher::server('misp.example.org', 'https')
        );
        $this->assertSame(['::1', 80], OtelDispatcher::server('[::1]', 'http'));
        $this->assertSame(
            [null, null],
            OtelDispatcher::server('a b<script>', 'http')
        );
    }
}
