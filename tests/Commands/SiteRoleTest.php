<?php
namespace Tests\Commands;

use InvalidArgumentException;
use OSC\Commands\Site\AbstractSiteCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/** The site role check of the site:* commands (site:set-permission, blueprint site permissions). */
#[CoversClass(AbstractSiteCommand::class)]
class SiteRoleTest extends TestCase
{
    private function command(): AbstractSiteCommand
    {
        return new class ('test:site-role') extends AbstractSiteCommand {
            public function check(string $role): void
            {
                $this->assertValidSiteRole($role);
            }
            public function execute(): void
            {
            }
        };
    }

    public function testASiteRoleIsAccepted(): void
    {
        $this->command()->check('editor');
        $this->addToAssertionCount(1);
    }

    public function testAnUnknownRoleIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid site role: owner. Valid roles are: viewer, editor, admin');
        $this->command()->check('owner');
    }
}
