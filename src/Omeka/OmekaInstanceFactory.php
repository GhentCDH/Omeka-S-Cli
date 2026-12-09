<?php

namespace OSC\Omeka;

use Exception;
use LogicException;
use OSC\Helper\Config\DatabaseConfig;

/**
 * Starts Omeka S, once: PHP loads Omeka's classes (and every active module's) only once, so a process
 * can run one Omeka S. A later request for the same directory gets the running instance; a request for
 * another directory is an error. One factory serves a run: the Application's OmekaContext holds it.
 */
class OmekaInstanceFactory
{
    /**
     * The database connect timeout of Omeka S's connection: an unreachable database fails a command (or
     * the command list, which looks for extension commands) quickly.
     */
    public const CONNECT_TIMEOUT = DatabaseConfig::CONNECT_TIMEOUT;

    private ?OmekaInstance $instance = null;

    /**
     * The running Omeka S at $path: started on the first call, the same instance after that.
     *
     * @throws LogicException When this factory already runs the Omeka S of another directory
     * @throws Exception      When Omeka S fails to start
     */
    public function instanceAt(string $path): OmekaInstance
    {
        $path = rtrim($path, DIRECTORY_SEPARATOR);
        if ($this->instance) {
            $running = $this->instance->getPath();
            if ($running !== $path) {
                throw new LogicException("Omeka S at {$running} is already running in this process; cannot start the one at {$path}.");
            }
            return $this->instance;
        }

        return $this->instance = $this->bootstrap($path);
    }

    /**
     * Bootstrap and run the Omeka S application at $path. Its output is discarded and the working
     * directory restored, also when it fails to start.
     *
     * @throws Exception When Omeka S fails to start
     */
    protected function bootstrap(string $path): OmekaInstance
    {
        $cwd = getcwd();
        $level = ob_get_level();
        ob_start();
        try {
            require $path . "/bootstrap.php";
            $application = \Omeka\Mvc\Application::init($this->applicationConfig($path));
            $application->run();

            return new OmekaInstance($path, $application);
        } catch (\Throwable $e) {
            throw new Exception("Failed to initialize Omeka S instance: " . $e->getMessage(), 0, $e);
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            if ($cwd) {
                chdir($cwd);
            }
        }
    }

    /**
     * Omeka S's application config, in this process only, with CONNECT_TIMEOUT as the database connect
     * timeout (PDO::ATTR_TIMEOUT, pdo_mysql's connect timeout, also for MariaDB) unless the config sets
     * one. A config without a connection is left to Omeka S to report.
     */
    protected function applicationConfig(string $path): array
    {
        $config = require $path . '/application/config/application.config.php';
        if (isset($config['connection'])) {
            $config['connection']['driverOptions'][\PDO::ATTR_TIMEOUT] ??= self::CONNECT_TIMEOUT;
        }
        return $config;
    }
}
