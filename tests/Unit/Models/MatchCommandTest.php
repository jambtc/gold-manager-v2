<?php

declare(strict_types=1);

namespace app\tests\Unit\Models;

use app\models\MatchCommand;

/**
 * Audit 2026-07-17: the command catalog described a type that was never created
 * (`intensity`) and stayed silent about the one that was (`effort_change`, written as a bare
 * string). Nothing failed, because `command_type` was validated only for length.
 */
final class MatchCommandTest extends \Codeception\Test\Unit
{
    public function testCatalogListsExactlyTheTypesInUse(): void
    {
        $this->assertSame(
            ['substitution', 'tactic', 'effort_change'],
            MatchCommand::TYPES,
            'the catalog must describe what the app really creates'
        );
    }

    public function testAnUnknownTypeCannotBeSaved(): void
    {
        $cmd = new MatchCommand([
            'fixture_id' => 1,
            'team_id' => 1,
            'command_type' => 'intensity', // the type the catalog used to promise
            'minute_submitted' => 10,
        ]);

        $this->assertFalse($cmd->validate(), 'an unlisted command type must be refused');
        $this->assertArrayHasKey('command_type', $cmd->getErrors());
    }

    public function testEveryCatalogTypeValidates(): void
    {
        foreach (MatchCommand::TYPES as $type) {
            $cmd = new MatchCommand([
                'fixture_id' => 1,
                'team_id' => 1,
                'command_type' => $type,
                'minute_submitted' => 10,
            ]);
            $this->assertTrue($cmd->validate(), "{$type} must be accepted: the app creates it");
        }
    }
}
