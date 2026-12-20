<?php
/**
 * A job process gets the environment of its worker, the id of the job and
 * the trace context the job was queued with, never the worker's own.
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Lib/Tools/BackgroundJobs/BackgroundJob.php';

class BackgroundJobEnvironmentTest extends TestCase
{
    const QUEUED = '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01';
    const WORKER = '00-11111111111111111111111111111111-2222222222222222-01';

    protected function setUp(): void
    {
        putenv('TRACEPARENT=' . self::WORKER);
        putenv('TRACESTATE=worker=1');
        putenv('MISP_SETTING_TEST__value=kept');
    }

    protected function tearDown(): void
    {
        putenv('TRACEPARENT');
        putenv('TRACESTATE');
        putenv('MISP_SETTING_TEST__value');
    }

    private function job(array $metadata): BackgroundJob
    {
        return new BackgroundJob([
            'id' => 'job-1',
            'command' => 'event',
            'metadata' => $metadata,
        ]);
    }

    public function testJobContinuesTheTraceItWasQueuedWith(): void
    {
        $environment = $this->job([
            'trace' => ['traceparent' => self::QUEUED],
        ])->environment();

        $this->assertSame(self::QUEUED, $environment['TRACEPARENT']);
        $this->assertArrayNotHasKey('TRACESTATE', $environment);
        $this->assertSame('job-1', $environment['BACKGROUND_JOB_ID']);
        $this->assertSame('kept', $environment['MISP_SETTING_TEST__value']);
    }

    public function testJobWithoutTraceDoesNotInheritTheWorkersContext(): void
    {
        foreach ([[], ['trace' => 'not an array']] as $metadata) {
            $environment = $this->job($metadata)->environment();

            $this->assertArrayNotHasKey('TRACEPARENT', $environment);
            $this->assertArrayNotHasKey('TRACESTATE', $environment);
            $this->assertSame('kept', $environment['MISP_SETTING_TEST__value']);
        }
    }
}
