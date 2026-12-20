<?php
/**
 * AppShell file
 *
 * PHP 5
 *
 * CakePHP(tm) : Rapid Development Framework (http://cakephp.org)
 * Copyright 2005-2012, Cake Software Foundation, Inc. (http://cakefoundation.org)
 *
 * Licensed under The MIT License
 * Redistributions of files must retain the above copyright notice.
 *
 * @copyright     Copyright 2005-2012, Cake Software Foundation, Inc. (http://cakefoundation.org)
 * @link          http://cakephp.org CakePHP(tm) Project
 * @since         CakePHP(tm) v 2.0
 * @license       MIT License (http://www.opensource.org/licenses/mit-license.php)
 */

App::uses('AppModel', 'Model');
App::uses('BackgroundJobsTool', 'Tools');
App::uses('BenchmarkTool', 'Tools');
App::uses('TraceTool', 'Tools');


/**
 * Application Shell
 *
 * Add your application-wide methods in the class below, your shells
 * will inherit them.
 *
 * @package       app.Console.Command
 */
abstract class AppShell extends Shell
{
    /** @var BackgroundJobsTool */
    private $BackgroundJobsTool;

    /** @var Throwable|string|null Why the command failed */
    private static $failure;

    /** @var bool */
    private static $traceContinued = false;

    public function initialize()
    {
        if (PHP_VERSION_ID < 80000) {
            require_once ROOT . DS . APP_DIR . DS . 'Lib' . DS . 'polyfill.php';
        }

        $configLoad = $this->Tasks->load('ConfigLoad');
        $configLoad->execute();
        if (Configure::read('Plugin.Benchmarking_enable')) {
            $Benchmark = new BenchmarkTool(ClassRegistry::init('User'));
            $start_time = $Benchmark->startBenchmark();
            register_shutdown_function(function () use ($start_time, $Benchmark) {
                $Benchmark->stopBenchmark([
                    'user' => 0,
                    'controller' => 'Shell::' . $this->modelClass,
                    'action' => $this->command,
                    'start_time' => $start_time
                ]);
            });
        }
        $this->continueTrace();
        parent::initialize();
    }

    /**
     * A command started by a traced request or job runs as a span of that
     * trace. One started by hand stays untraced.
     */
    private function continueTrace()
    {
        // A shell dispatched by another shell is part of the same command
        if (self::$traceContinued) {
            return;
        }
        self::$traceContinued = true;
        $parent = TraceTool::inheritedCarrier();
        if (!$parent) {
            return;
        }
        $jobId = getenv('BACKGROUND_JOB_ID');
        $endSpan = TraceTool::start(
            'cake ' . $this->name,
            $jobId === false ? 'internal' : 'consumer',
            $jobId === false ? [] : ['misp.background_job.id' => $jobId],
            $parent
        );
        $end = function ($error = null) use (&$endSpan) {
            if ($endSpan === null) {
                return;
            }
            $name = trim('cake ' . $this->name . ' ' . $this->command);
            $endSpan([], $error ?? self::$failure, $name);
            $endSpan = null;
        };
        register_shutdown_function($end);

        // After a fatal error the console error handler exits, and the
        // shutdown functions registered after CakePHP's never run
        $onFatal = Configure::read('Error.consoleHandler');
        if (!is_callable($onFatal)) {
            return;
        }
        Configure::write(
            'Error.consoleHandler',
            function ($code, $description, ...$rest) use ($onFatal, $end) {
                $end((string)$description);
                TraceTool::flush();
                return call_user_func($onFatal, $code, $description, ...$rest);
            }
        );
    }

    public function runCommand($command, $argv)
    {
        try {
            $result = parent::runCommand($command, $argv);
        } catch (Throwable $e) {
            self::$failure = $e;
            throw $e;
        }
        // The outermost shell returns last; its result is the exit status
        self::$failure = $result === false ?
            'The command returned false' : null;
        return $result;
    }

    public function error($title, $message = null)
    {
        self::$failure = (string)$title;
        return parent::error($title, $message);
    }

    protected function _stop($status = 0)
    {
        if ($status !== 0 && self::$failure === null) {
            self::$failure = 'Exit status ' . $status;
        }
        parent::_stop($status);
    }

    public function perform()
    {
        $this->initialize();
        $this->{array_shift($this->args)}();
    }

    protected function _welcome()
    {
        // disable welcome message
    }

    /**
     * @param mixed $data
     * @return string
     * @throws JsonException
     */
    protected function json($data)
    {
        return JsonTool::encode($data, true);
    }

    /**
     * @param mixed $value
     * @return bool
     */
    protected function toBoolean($value)
    {
        $value = strtolower($value);
        switch ($value) {
            case 'true':
            case '1':
                return true;
            case 'false':
            case '0':
                return false;
            default:
                $this->error("Invalid state value `$value`, it must be `true`, `false`, `1`, or `0`.");
        }
    }

    /**
     * @param string $newCommand
     * @return void
     */
    protected function deprecated($newCommand)
    {
        $this->err("<warning>Warning: This method is deprecated. Next time please use `$newCommand`.</warning>");
    }

    /**
     * @return BackgroundJobsTool
     * @throws Exception
     */
    protected function getBackgroundJobsTool()
    {
        if (!isset($this->BackgroundJobsTool)) {
            $this->BackgroundJobsTool = new BackgroundJobsTool(Configure::read('SimpleBackgroundJobs') ?: []);
        }
        return $this->BackgroundJobsTool;
    }
}
