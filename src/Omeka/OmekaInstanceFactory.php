<?php

namespace OSC\Omeka;

use Exception;
use LogicException;

/**
 * Starts Omeka S, once per process: PHP loads Omeka's classes (and every active module's) only once,
 * so a process runs one Omeka S. A later request for the same directory gets the running instance; a
 * request for another directory is an error.
 */
class OmekaInstanceFactory
{
    protected static ?OmekaInstance $instance = null;

    /**
     * @throws LogicException When another Omeka S is already running in this process
     * @throws Exception      When Omeka S fails to start
     */
    public static function createInstance(string $path): OmekaInstance
    {
        $path = rtrim($path, DIRECTORY_SEPARATOR);
        if (static::$instance) {
            $running = static::$instance->getPath();
            if ($running !== $path) {
                throw new LogicException("Omeka S at {$running} is already running in this process; cannot start the one at {$path}.");
            }
            return static::$instance;
        }

        return static::$instance = static::bootstrap($path);
    }

    public static function reset(): void
    {
        static::$instance = null;
    }

    /**
     * Bootstrap and run the Omeka S application at $path (its output is discarded), restoring the
     * working directory afterwards.
     *
     * @throws Exception When Omeka S fails to start
     */
    protected static function bootstrap(string $path): OmekaInstance
    {
        try {
            $cwd = getcwd();

            ob_start();
            require $path . "/bootstrap.php";
            $application = \Omeka\Mvc\Application::init(require $path . '/application/config/application.config.php');
            $application->run();
            ob_end_clean();

            if ($cwd) {
                chdir($cwd);
            }

            return new OmekaInstance($path, $application);
        } catch (Exception $e) {
            throw new Exception("Failed to initialize Omeka S instance: " . $e->getMessage(), 0, $e);
        }
    }
}
