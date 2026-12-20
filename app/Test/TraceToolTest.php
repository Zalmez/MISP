<?php
/**
 * TraceTool without the OpenTelemetry API installed: it hands trace context
 * on as given and otherwise stays out of the way.
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Vendor/autoload.php';
require_once __DIR__ . '/../Lib/Tools/TraceTool.php';

class TraceToolTest extends TestCase
{
    const TRACEPARENT = '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01';

    protected function setUp(): void
    {
        putenv('TRACEPARENT');
        putenv('TRACESTATE');
    }

    protected function tearDown(): void
    {
        putenv('TRACEPARENT');
        putenv('TRACESTATE');
    }

    public function testEnvironmentCarriesOnlyTraceContext(): void
    {
        $environment = TraceTool::environment([
            'traceparent' => self::TRACEPARENT,
            'tracestate' => 'vendor=value',
            'authorization' => 'secret',
            'baggage' => ['not', 'a', 'string'],
        ]);

        $this->assertSame([
            'TRACEPARENT' => self::TRACEPARENT,
            'TRACESTATE' => 'vendor=value',
        ], $environment);
        $this->assertSame([], TraceTool::environment([]));
    }

    public function testInheritedCarrierReadsTheEnvironment(): void
    {
        $this->assertSame([], TraceTool::inheritedCarrier());

        putenv('TRACEPARENT=' . self::TRACEPARENT);
        $this->assertSame(
            ['traceparent' => self::TRACEPARENT],
            TraceTool::inheritedCarrier()
        );
    }

    public function testRestoreEnvironmentPutsBackWhatWasThere(): void
    {
        putenv('TRACEPARENT=' . self::TRACEPARENT);
        putenv('TRACESTATE=other=1');

        TraceTool::restoreEnvironment([
            'TRACEPARENT' => 'before',
            'TRACESTATE' => false,
        ]);

        $this->assertSame('before', getenv('TRACEPARENT'));
        $this->assertFalse(getenv('TRACESTATE'));
    }

    public function testRedactUrlDropsCredentialsAndQuery(): void
    {
        $this->assertSame(
            'https://misp.example:8443/events/index',
            TraceTool::redactUrl('https://user:pass@misp.example:8443/events/index?key=secret#top')
        );
        $this->assertSame('http://misp.example/', TraceTool::redactUrl('http://misp.example'));
        $this->assertSame('', TraceTool::redactUrl('not a url'));
    }

    public function testWithoutTheApiNothingIsTraced(): void
    {
        if (TraceTool::enabled()) {
            $this->markTestSkipped('The OpenTelemetry API is installed.');
        }

        $this->assertSame([], TraceTool::carrier());
        putenv('TRACEPARENT=' . self::TRACEPARENT);
        $previous = TraceTool::exportContext();
        $this->assertSame([], $previous);
        $this->assertSame(self::TRACEPARENT, getenv('TRACEPARENT'));
        $endSpan = TraceTool::start('test', 'client', ['a' => 'b']);
        $endSpan(['c' => 'd'], new RuntimeException('ignored'));
    }
}
