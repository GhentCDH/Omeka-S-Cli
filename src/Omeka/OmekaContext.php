<?php

namespace OSC\Omeka;

use Exception;
use OSC\Cli\Reporter;
use OSC\Exceptions\OmekaNeedsMigrationException;
use OSC\Exceptions\OmekaDatabaseUnreachableException;
use OSC\Exceptions\OmekaNotInstalledException;
use OSC\Helper\OmekaVersion;
use OSC\Helper\Path;

/**
 * Where Omeka S is, and what can be done without starting it.
 *
 * Built from the --base-path value (or null) and the working directory; it never bootstraps by itself.
 * It finds the Omeka S directory, reads its version from the files, and hands out the running
 * OmekaInstance on request: bootstrapped only (Omeka S may not be installed yet), or installed and
 * with administrator rights. The bootstrap happens once, by its OmekaInstanceFactory. The Application
 * holds the one of a run (Application::omekaContext()), shared by its commands and the extension loader.
 */
class OmekaContext
{
    private ?string $path = null;
    private ?string $version = null;

    /**
     * @param string|null          $basePath         The --base-path value as given (relative to $workingDirectory), or null to search
     * @param string               $workingDirectory Where the search starts and a relative base path is resolved from
     * @param OmekaInstanceFactory $factory          Starts Omeka S, once
     * @param Reporter|null        $reporter         Reports the found path (debug)
     */
    public function __construct(
        private ?string $basePath,
        private string $workingDirectory,
        private OmekaInstanceFactory $factory,
        private ?Reporter $reporter = null,
    ) {
    }

    /**
     * Find the Omeka S directory, without bootstrapping.
     *
     * An explicit base path is strict: if it does not exist or is not an Omeka S directory, this throws
     * (a deliberate user error). Without one it searches upward from the working directory.
     *
     * @return string|null The Omeka S directory, or null when no base path was given and none was found
     * @throws Exception When an explicit base path does not exist or is not an Omeka S directory
     */
    public function findPath(): ?string
    {
        if ($this->basePath) {
            $resolved = realpath(Path::toAbsolutePath(rtrim($this->basePath, DIRECTORY_SEPARATOR), $this->workingDirectory));
            if ($resolved === false) {
                throw new Exception("The provided base path does not exist.");
            }
            if (!self::isOmekaDir($resolved)) {
                throw new Exception("The provided base path {$resolved} does not contain a valid Omeka S context.");
            }
            return $resolved;
        }

        return $this->searchUpward();
    }

    /**
     * Whether an Omeka S directory is found. Soft only for the search: an explicit but invalid base
     * path still throws.
     *
     * @throws Exception When an explicit base path is invalid
     */
    public function isAvailable(): bool
    {
        return $this->findPath() !== null;
    }

    /**
     * The Omeka S directory.
     *
     * @throws Exception When none is found
     */
    public function path(): string
    {
        if ($this->path !== null) {
            return $this->path;
        }

        $path = $this->findPath();
        if (!$path) {
            throw new Exception("Could not find a valid Omeka S context.");
        }
        $this->path = $path;
        $this->reporter?->debug("Omeka S found at {$path}");

        return $path;
    }

    /** The Omeka S version, read from application/Module.php; null when it cannot be read. */
    public function version(): ?string
    {
        return $this->version ??= OmekaVersion::getVersion($this->path());
    }

    /** Whether $dir has the files and folders of an Omeka S installation. */
    public static function isOmekaDir(string $dir): bool
    {
        $dir = rtrim($dir, DIRECTORY_SEPARATOR);
        foreach (['bootstrap.php', 'application/config/application.config.php', 'modules', 'themes', 'files'] as $entry) {
            if (!file_exists($dir . DIRECTORY_SEPARATOR . $entry)) {
                return false;
            }
        }
        return true;
    }

    /** The running Omeka S, installed or not (for core:status, core:install, ...). */
    public function bootstrappedInstance(): OmekaInstance
    {
        return $this->factory->instanceAt($this->path());
    }

    /**
     * The running Omeka S, installed, with the identity of an active global administrator.
     *
     * @throws OmekaNotInstalledException        When Omeka S is not installed
     * @throws OmekaDatabaseUnreachableException When its database can't be reached
     * @throws Exception                         When no administrator identity can be set
     */
    public function installedInstance(): OmekaInstance
    {
        $instance = $this->bootstrappedInstance();
        $instance->assertInstalled();
        $this->elevatePrivileges($instance);

        return $instance;
    }

    /**
     * The running Omeka S, ready to work on: installed, no database migrations pending
     * ({@see OmekaInstance::assertReady()}), with the identity of an active global administrator. What every
     * command works on (AbstractCommand::getOmekaInstance(), extension commands); only core:migrate takes
     * installedInstance().
     *
     * @throws OmekaNotInstalledException        When Omeka S is not installed
     * @throws OmekaDatabaseUnreachableException When its database can't be reached
     * @throws OmekaNeedsMigrationException      When database migrations are pending
     * @throws Exception                         When no administrator identity can be set
     */
    public function readyInstance(): OmekaInstance
    {
        $instance = $this->bootstrappedInstance();
        $instance->assertReady();
        $this->elevatePrivileges($instance);

        return $instance;
    }

    /** Act as an active global administrator: private resources are invisible to an anonymous identity. */
    private function elevatePrivileges(OmekaInstance $instance): void
    {
        try {
            $serviceLocator = $instance->getServiceManager();
            $auth = $serviceLocator->get('Omeka\AuthenticationService');

            $entityManager = $serviceLocator->get('Omeka\EntityManager');
            $userRepository = $entityManager->getRepository('Omeka\Entity\User');
            $identity = $userRepository->findOneBy(['role' => 'global_admin', 'isActive' => true]);
            $auth->getStorage()->write($identity);
        } catch (\Throwable $e) {
            throw new Exception("Failed to elevate privileges.");
        }
    }

    private function searchUpward(): ?string
    {
        $dir = realpath($this->workingDirectory);
        while ($dir !== false && $dir !== '/' && !self::isOmekaDir($dir)) {
            $dir = realpath($dir . '/..');
        }

        return $dir !== false && $dir !== '/' ? $dir : null;
    }
}
