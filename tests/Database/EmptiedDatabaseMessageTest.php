<?php
namespace Tests\Database;

use OSC\Database\DropStatements;
use OSC\Database\EmptiedDatabaseMessage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(EmptiedDatabaseMessage::class)]
#[UsesClass(DropStatements::class)]
class EmptiedDatabaseMessageTest extends TestCase
{
    public function testItCountsWhatWasDropped(): void
    {
        $drops = DropStatements::fromObjects(['item', 'resource'], ['v'], [['name' => 'p', 'type' => 'PROCEDURE']], ['e']);
        $this->assertSame(
            "Emptied database 'omeka': 2 table(s), 1 view(s), 1 routine(s), 1 event(s) dropped.",
            (new EmptiedDatabaseMessage('omeka', $drops))->text()
        );
    }

    public function testAnEmptyDatabaseCountsNothing(): void
    {
        $this->assertSame(
            "Emptied database 'omeka': 0 table(s), 0 view(s), 0 routine(s), 0 event(s) dropped.",
            (new EmptiedDatabaseMessage('omeka', DropStatements::fromObjects([], [], [], [])))->text()
        );
    }
}
