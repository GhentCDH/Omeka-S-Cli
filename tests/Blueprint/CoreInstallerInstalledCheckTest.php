<?php
namespace Tests\Blueprint;

use OSC\Blueprint\Blueprint;
use OSC\Blueprint\CoreInstaller;
use OSC\Cli\Application;
use OSC\Cli\Interactor;
use OSC\Cli\Reporter;
use OSC\Commands\AbstractCommand;
use OSC\Helper\Config\DatabaseConfig;
use OSC\Helper\Config\UserConfig;
use OSC\Helper\Path;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * Whether Omeka S is installed is core:status's answer, in a child process (0 yes, 1 no, else it could
 * not check); the core phase resets through db:clear. CoreInstaller itself never queries the database.
 */
#[CoversClass(CoreInstaller::class)]
#[UsesClass(AbstractCommand::class)]
#[UsesClass(Blueprint::class)]
#[UsesClass(DatabaseConfig::class)]
#[UsesClass(UserConfig::class)]
#[UsesClass(Path::class)]
class CoreInstallerInstalledCheckTest extends TestCase
{
    private const M8 = "Resetting an installed Omeka S with --force is deprecated and will be removed in 2.0: run 'omeka-s-cli db:clear --force' first.";

    private string $target;

    /** @var list<string> The sub-commands that ran, in order */
    private array $ran = [];

    private ?bool $clearForce = null;

    private ?bool $clearNested = null;

    protected function setUp(): void
    {
        $this->target = sys_get_temp_dir() . '/osc-core-check-' . uniqid();
        mkdir("{$this->target}/config", 0700, true);
    }

    protected function tearDown(): void
    {
        Path::removeFolder($this->target);
    }

    // ── --skip core ─────────────────────────────────────────────────────────────────────────

    /** A deploy command whose core:status child exits with $exitCode, at /srv/omeka. */
    private function syncCommand(int $exitCode): AbstractCommand
    {
        return new class ('blueprint:deploy', $exitCode) extends AbstractCommand {
            public ?array $child = null;

            public function __construct(string $name, private int $exitCode)
            {
                parent::__construct($name);
            }

            public function resolveOmekaPath(): string
            {
                return '/srv/omeka';
            }

            public function runInNewProcess(array $arguments, array $globalOverrides = []): int
            {
                $this->child = [$arguments, $globalOverrides];
                return $this->exitCode;
            }
        };
    }

    public function testASyncAsksCoreStatus(): void
    {
        $command = $this->syncCommand(0);
        (new CoreInstaller($command, $this->createStub(Reporter::class)))->assertExistingInstallDeployable(true);
        $this->assertSame([['core:status', '--is-installed'], ['nested' => true]], $command->child);
    }

    public function testASyncOntoAnInstalledInstanceNeedsForce(): void
    {
        $this->expectExceptionMessage('Omeka S is already installed at /srv/omeka. Pass --force to deploy onto it.');
        (new CoreInstaller($this->syncCommand(0), $this->createStub(Reporter::class)))->assertExistingInstallDeployable(false);
    }

    public function testASyncOntoAnInstanceThatIsNotInstalledIsRefused(): void
    {
        $this->expectExceptionMessage("Omeka S is not installed at /srv/omeka. Omit '--skip core' to install it.");
        (new CoreInstaller($this->syncCommand(1), $this->createStub(Reporter::class)))->assertExistingInstallDeployable(true);
    }

    public function testASyncStopsWhenTheCheckFails(): void
    {
        $this->expectExceptionMessage(
            'Could not check whether Omeka S is installed at /srv/omeka (core:status exited with 255). '
            . 'If its database does not exist yet, create it and grant access first: deploy does not create databases.'
        );
        (new CoreInstaller($this->syncCommand(255), $this->createStub(Reporter::class)))->assertExistingInstallDeployable(true);
    }

    // ── the core phase ──────────────────────────────────────────────────────────────────────

    /**
     * A deploy on the target (Omeka S already downloaded there), whose core:status child exits with
     * $exitCode, with fake db:clear and core:install commands that record they ran.
     */
    private function coreCommand(int $exitCode, bool $isOmekaDir = true): AbstractCommand
    {
        $app = new Application('test');
        $app->io(new Interactor(null, 'php://memory'));
        $deploy = new class ('blueprint:deploy', $exitCode, $isOmekaDir) extends AbstractCommand {
            public ?array $child = null;

            public function __construct(string $name, private int $exitCode, private bool $isOmekaDir)
            {
                parent::__construct($name);
            }

            public function isOmekaDir($dir): bool
            {
                return $this->isOmekaDir;
            }

            public function runInNewProcess(array $arguments, array $globalOverrides = []): int
            {
                $this->child = [$arguments, $globalOverrides];
                return $this->exitCode;
            }
        };
        $test = $this;
        $clear = new class ('db:clear', $test) extends AbstractCommand {
            public function __construct(string $name, private CoreInstallerInstalledCheckTest $test)
            {
                parent::__construct($name);
            }

            public function execute(bool $force = false): void
            {
                $this->test->recordClear($force, $this->isNested());
            }
        };
        $install = new class ('core:install', $test) extends AbstractCommand {
            public function __construct(string $name, private CoreInstallerInstalledCheckTest $test)
            {
                parent::__construct($name);
            }

            public function execute(string $title, string $timezone, string $locale, string $email, string $name, string $password): void
            {
                $this->test->recordInstall();
            }
        };
        // the release ZIP brings Omeka's empty database.ini template
        $download = new class ('core:download', $test) extends AbstractCommand {
            public function __construct(string $name, private CoreInstallerInstalledCheckTest $test)
            {
                parent::__construct($name);
            }

            public function execute(?string $version, string $path): void
            {
                file_put_contents("{$path}/config/database.ini", "user = \"\"\npassword = \"\"\ndbname = \"\"\nhost = \"\"\n");
                $this->test->recordDownload();
            }
        };
        $app->add($deploy);
        $app->add($download);
        $app->add($clear);
        $app->add($install);
        $app->globalOptions()->parse(['omeka-s-cli', 'blueprint:deploy', '-b', $this->target]);
        return $deploy;
    }

    /** @internal for the fake db:clear */
    public function recordClear(bool $force, bool $isNested): void
    {
        $this->ran[] = 'db:clear';
        $this->clearForce = $force;
        $this->clearNested = $isNested;
    }

    /** @internal for the fake core:download */
    public function recordDownload(): void
    {
        $this->ran[] = 'core:download';
    }

    /** @internal for the fake core:install */
    public function recordInstall(): void
    {
        $this->ran[] = 'core:install';
    }

    private function configuredIni(): void
    {
        file_put_contents("{$this->target}/config/database.ini", "user = \"omeka\"\npassword = \"x\"\ndbname = \"omeka\"\nhost = \"db\"\n");
    }

    /** @param array<string, ?string> $databaseOptions The deploy's --db-* options, as DatabaseConfig::fromOmekaPath() overrides */
    private function runCore(AbstractCommand $command, bool $force, array $databaseOptions = [], ?Reporter $reporter = null): void
    {
        (new CoreInstaller($command, $reporter ?? $this->createStub(Reporter::class)))->run(
            new Blueprint([]),
            $this->target,
            $databaseOptions,
            new UserConfig('Admin', 'admin@example.org', 'secret'),
            $force
        );
    }

    public function testTheCorePhaseInstallsAnInstanceThatIsNotInstalled(): void
    {
        $this->configuredIni();
        $command = $this->coreCommand(1);
        $this->runCore($command, false);
        $this->assertSame(['core:install'], $this->ran);
        $this->assertSame([['core:status', '--is-installed'], ['basePath' => $this->target, 'nested' => true]], $command->child);
    }

    public function testTheCorePhaseRefusesAnInstalledInstanceWithoutForce(): void
    {
        $this->configuredIni();
        try {
            $this->runCore($this->coreCommand(0), false);
            $this->fail('the core phase went on onto an installed instance');
        } catch (\Exception $e) {
            $this->assertSame(
                "Omeka S is already installed at {$this->target}. Use --skip core to deploy onto it, "
                . "or empty its database with 'omeka-s-cli db:clear --force' to install it again.",
                $e->getMessage()
            );
        }
        $this->assertSame([], $this->ran);
    }

    public function testTheCorePhaseResetsWithForceAndSaysItIsDeprecated(): void
    {
        $this->configuredIni();
        $reporter = $this->createMock(Reporter::class);
        $reporter->expects($this->once())->method('warning')->with(self::M8);
        $this->runCore($this->coreCommand(0), true, reporter: $reporter);
        $this->assertSame(['db:clear', 'core:install'], $this->ran);
        $this->assertTrue($this->clearForce);
        $this->assertTrue($this->clearNested);
    }

    public function testTheCorePhaseStopsWhenTheCheckFails(): void
    {
        $this->configuredIni();
        try {
            $this->runCore($this->coreCommand(255), true);
            $this->fail('the core phase went on without an answer from core:status');
        } catch (\Exception $e) {
            $this->assertStringStartsWith(
                "Could not check whether Omeka S is installed at {$this->target} (core:status exited with 255).",
                $e->getMessage()
            );
        }
        $this->assertSame([], $this->ran);
    }

    public function testAConfiguredDatabaseIniIsKept(): void
    {
        $ini = "driver = \"pdo_sqlite\"\npath = \"/data/omeka.db\"\n";
        file_put_contents("{$this->target}/config/database.ini", $ini);
        $this->runCore($this->coreCommand(1), false);
        $this->assertSame($ini, file_get_contents("{$this->target}/config/database.ini"));
    }

    /** Options that are not used say so, instead of being dropped silently. */
    public function testDatabaseOptionsForAConfiguredIniAreNotedAsUnused(): void
    {
        $this->configuredIni();
        $notes = [];
        $reporter = $this->createStub(Reporter::class);
        $reporter->method('note')->willReturnCallback(function (string $message) use (&$notes): void {
            $notes[] = $message;
        });
        $this->runCore($this->coreCommand(1), false, ['dbname' => 'other', 'host' => null], $reporter);
        $this->assertContains('config/database.ini already configures a database: the --db-* options are not used.', $notes);
        $this->assertStringContainsString('dbname = "omeka"', file_get_contents("{$this->target}/config/database.ini"));
    }

    public function testNoNoteWithoutDatabaseOptions(): void
    {
        $this->configuredIni();
        $notes = [];
        $reporter = $this->createStub(Reporter::class);
        $reporter->method('note')->willReturnCallback(function (string $message) use (&$notes): void {
            $notes[] = $message;
        });
        $this->runCore($this->coreCommand(1), false, ['dbname' => null, 'host' => ''], $reporter);
        $this->assertSame([], preg_grep('/--db-\* options/', $notes));
    }

    public function testADatabaseIniWithoutADatabaseIsWritten(): void
    {
        $this->runCore($this->coreCommand(1), false, ['dbname' => 'omeka', 'username' => 'omeka', 'password' => 'secret', 'host' => 'db']);
        $this->assertStringContainsString('dbname = "omeka"', file_get_contents("{$this->target}/config/database.ini"));
    }

    /** Missing --db-* options on a fresh target are refused before the core is downloaded, not after, naming the options. */
    public function testMissingDatabaseOptionsAreRefusedBeforeTheDownload(): void
    {
        try {
            $this->runCore($this->coreCommand(1, isOmekaDir: false), false);
            $this->fail('a deploy without database options went on');
        } catch (\Exception $e) {
            $this->assertSame(
                "Could not read the database configuration from '{$this->target}/config/database.ini'. "
                . "Create it with 'config:create-db-ini'. The deploy takes the database from --db-name, --db-user and --db-password.",
                $e->getMessage()
            );
        }
        $this->assertSame([], $this->ran);
    }
}
