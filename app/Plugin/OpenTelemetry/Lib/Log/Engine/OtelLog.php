<?php
App::uses('CakeLogInterface', 'Log');

/**
 * Emits every CakeLog message as an OpenTelemetry log record. A record
 * written during a request carries that request's trace and span ids.
 */
class OtelLog implements CakeLogInterface
{
    const SEVERITY = [
        'debug' => 5,
        'info' => 9,
        'notice' => 10,
        'warning' => 13,
        'error' => 17,
        'critical' => 18,
        'alert' => 19,
        'emergency' => 21,
    ];

    /**
     * @param string $type
     * @return int OpenTelemetry severity number; INFO for a custom log type
     */
    public static function severity($type)
    {
        return self::SEVERITY[$type] ?? self::SEVERITY['info'];
    }

    /**
     * @param string $type
     * @param string $message
     * @return void
     */
    public function write($type, $message)
    {
        $record = new \OpenTelemetry\API\Logs\LogRecord($message);
        $record->setSeverityNumber(self::severity($type));
        $record->setSeverityText($type);
        \OpenTelemetry\API\Globals::loggerProvider()
            ->getLogger('misp')
            ->emit($record);
    }
}
