<?php
/**
 * The parts of the OpenTelemetry plugin that work without the SDK: how a
 * CakeLog level becomes a severity number and a routed request a route.
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Vendor/autoload.php';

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

require_once __DIR__ . '/../Plugin/OpenTelemetry/Lib/Log/Engine/OtelLog.php';
require_once __DIR__ . '/../Plugin/OpenTelemetry/Routing/Filter/OtelDispatcher.php';

class OpenTelemetryPluginTest extends TestCase
{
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
        $this->assertSame('/events/view', OtelDispatcher::route([
            'plugin' => null,
            'controller' => 'events',
            'action' => 'view',
            'pass' => ['12'],
        ]));
        $this->assertSame('/assets/files/get', OtelDispatcher::route([
            'plugin' => 'assets',
            'controller' => 'files',
            'action' => 'get',
        ]));
    }

    public function testNoRouteBeforeRouting(): void
    {
        $this->assertNull(OtelDispatcher::route([]));
        $this->assertNull(OtelDispatcher::route(['controller' => 'events']));
    }
}
