<?php
namespace Tests\Commands;

use OSC\Blueprint\ExportOptions;
use OSC\Commands\Blueprint\ExportCommand;
use OSC\Exceptions\OmekaNotInstalledException;
use OSC\Omeka\OmekaInstance;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ExportCommand::class)]
#[UsesClass(ExportOptions::class)]
#[UsesClass(OmekaNotInstalledException::class)]
class BlueprintExportNotInstalledTest extends TestCase
{
    public function testExportOfANotInstalledOmekaSKeepsItsMessage(): void
    {
        $command = new class extends ExportCommand {
            public function getOmekaInstance(): OmekaInstance
            {
                throw new OmekaNotInstalledException();
            }
        };
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Omeka S is not installed at this location; there is nothing to export.');
        $command->execute();
    }
}
