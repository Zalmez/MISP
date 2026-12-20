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
    const TRACEPARENT = '00-0af7651916cd43dd8448eb211c80319c'
        . '-b7ad6b7169203331-01';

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
            TraceTool::redactUrl(
                'https://user:pass@misp.example:8443/events/index?key=s#top'
            )
        );
        $this->assertSame(
            'http://misp.example/',
            TraceTool::redactUrl('http://misp.example')
        );
        $this->assertSame('', TraceTool::redactUrl('not a url'));
    }

    public function testRedactUrlDropsWhatLooksLikeAToken(): void
    {
        $key = 'tlryf2HRLbV9eEG4uOL8mhXpEohhcXQdAbmyUrQS';
        $uuid = '5f1c2a7e-0b1c-4d2e-9f3a-0a1b2c3d4e5f';
        $this->assertSame(
            'https://misp.example/attributes/downloadAttachment/{redacted}/12',
            TraceTool::redactUrl(
                "https://misp.example/attributes/downloadAttachment/$key/12"
            )
        );
        $this->assertSame(
            "https://misp.example/events/view/$uuid",
            TraceTool::redactUrl("https://misp.example/events/view/$uuid")
        );
    }

    public function testRedactTextRedactsEveryUrl(): void
    {
        $this->assertSame(
            'Refused to follow the redirect from https://a.example/feed'
            . ' to http://b.example/x.',
            TraceTool::redactText(
                'Refused to follow the redirect from'
                . ' https://user:pw@a.example/feed?key=secret'
                . ' to http://b.example/x?token=1.'
            )
        );
        $this->assertSame('no url here', TraceTool::redactText('no url here'));
    }

    public function testRedactTextDoesNotStopAtAQuote(): void
    {
        $this->assertSame(
            "fetching https://host.example/feed.",
            TraceTool::redactText(
                "fetching https://host.example/feed?name=o'brien&key=SECRET."
            )
        );
        $this->assertStringNotContainsString(
            'ss@',
            TraceTool::redactText('for "https://user:p"ss@host.example/a".')
        );
    }

    public function testStackTraceStartsWhereTheErrorWasThrown(): void
    {
        $line = __LINE__ + 1;
        $error = new RuntimeException('outer', 0, new LogicException(
            'inner https://host.example/a?key=SECRET'
        ));
        $trace = TraceTool::stackTrace($error, 'redacted');
        $lines = explode("\n", $trace);

        $this->assertSame('RuntimeException: redacted', $lines[0]);
        $this->assertStringContainsString(
            __FUNCTION__ . '(' . basename(__FILE__) . ":$line)",
            $lines[1]
        );
        $this->assertStringContainsString(
            'Caused by: LogicException: inner https://host.example/a',
            $trace
        );
        $this->assertStringNotContainsString('SECRET', $trace);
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
