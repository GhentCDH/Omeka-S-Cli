<?php
namespace Tests\Database;

use OSC\Database\DropStatements;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(DropStatements::class)]
class DropStatementsTest extends TestCase
{
    public function testViewsThenTablesThenRoutinesThenEvents(): void
    {
        $drops = DropStatements::fromObjects(['item', 'p`q'], ['osc_view'], [['name' => 'osc_f', 'type' => 'FUNCTION'], ['name' => 'osc_p', 'type' => 'PROCEDURE']], ['osc_e']);
        $this->assertSame(
            "SET @osc_foreign_key_checks = @@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS = 0;\n"
            . "DROP VIEW IF EXISTS `osc_view`;\n"
            . "DROP TABLE IF EXISTS `item`;\n"
            . "DROP TABLE IF EXISTS `p``q`;\n"
            . "DROP FUNCTION IF EXISTS `osc_f`;\n"
            . "DROP PROCEDURE IF EXISTS `osc_p`;\n"
            . "DROP EVENT IF EXISTS `osc_e`;\n"
            . "SET FOREIGN_KEY_CHECKS = @osc_foreign_key_checks;\n",
            $drops->sql
        );
        $this->assertSame([2, 1, 2, 1], [$drops->tables, $drops->views, $drops->routines, $drops->events]);
    }

    public function testAnEmptyDatabaseNeedsNoDrops(): void
    {
        $drops = DropStatements::fromObjects([], [], [], []);
        $this->assertStringNotContainsString('DROP', $drops->sql);
        $this->assertSame([0, 0, 0, 0], [$drops->tables, $drops->views, $drops->routines, $drops->events]);
    }

    public function testOnlyProceduresAndFunctionsAreDropped(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        DropStatements::fromObjects([], [], [['name' => 'x', 'type' => 'TABLE; DROP DATABASE y']], []);
    }

    public function testTheStatementsAreListedInRunOrder(): void
    {
        $drops = DropStatements::fromObjects(['item'], ['v'], [], []);
        $this->assertSame([
            'SET @osc_foreign_key_checks = @@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS = 0',
            'DROP VIEW IF EXISTS `v`',
            'DROP TABLE IF EXISTS `item`',
            'SET FOREIGN_KEY_CHECKS = @osc_foreign_key_checks',
        ], $drops->statements);
    }

    public function testNoObjectsGiveNoStatements(): void
    {
        $this->assertSame([], DropStatements::fromObjects([], [], [], [])->statements);
    }
}
