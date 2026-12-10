<?php

namespace OSC\Database;

use OSC\Helper\ProcessRunner;
use Symfony\Component\Process\ExecutableFinder;

/**
 * Finds the dump tool and the client the database commands run.
 *
 * MariaDB's tools come first, whatever the server: only mariadb-dump can leave out a table's rows
 * (--ignore-table-data), and it works against MySQL too. MySQL's are used when MariaDB's are not
 * installed. The dump tool and the client always come from the same pair.
 */
final class ClientToolsLocator
{
    /** The pairs of [dump tool, client], in order of preference. */
    private const PAIRS = [['mariadb-dump', 'mariadb'], ['mysqldump', 'mysql']];

    /** @var \Closure(string): ?string */
    private readonly \Closure $find;

    /**
     * @param \Closure(string): ?string|null $find The path of a program on the PATH, or null (default: Symfony's ExecutableFinder)
     */
    public function __construct(private readonly ProcessRunner $runner, ?\Closure $find = null)
    {
        $this->find = $find ?? fn (string $name): ?string => (new ExecutableFinder())->find($name);
    }

    /**
     * @throws ClientToolsNotFoundException When no complete pair is installed, or processes can't be started
     */
    public function locate(): ClientTools
    {
        if (!$this->runner->canRun()) {
            throw ClientToolsNotFoundException::cannotStartProcesses();
        }
        foreach (self::PAIRS as [$dumpToolName, $clientName]) {
            $dumpTool = ($this->find)($dumpToolName);
            $client = ($this->find)($clientName);
            if ($dumpTool !== null && $client !== null) {
                return new ClientTools($dumpTool, $client, $this->runner);
            }
        }
        throw ClientToolsNotFoundException::missing();
    }
}
