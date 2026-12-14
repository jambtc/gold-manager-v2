<?php

declare(strict_types=1);

namespace app\tests\Unit\Controllers;

use app\controllers\LiveActionController;

/**
 * Live match choices are fixture state, not training.
 *
 * This architecture check protects against the regression that replaced a team's
 * trained levels with style presets after every live click.
 */
final class LiveTacticIsolationTest extends \Codeception\Test\Unit
{
    public function testLiveControllerDoesNotWriteTacticalTrainingLevels(): void
    {
        $source = (string) file_get_contents(
            dirname(__DIR__, 3) . '/controllers/LiveActionController.php'
        );

        $this->assertStringNotContainsString(
            'training_tactic',
            $source,
            'Live commands must never mutate trained tactic levels.'
        );
        $this->assertStringNotContainsString(
            'preset_levels',
            $source,
            'Style presets must not be sent as persistent training data.'
        );
        $this->assertStringNotContainsString(
            'pending_home_actions',
            $source,
            'Go match_command is the only live command queue.'
        );
        $this->assertStringNotContainsString(
            'pending_away_actions',
            $source,
            'Go match_command is the only live command queue.'
        );
    }

    public function testLiveSseKeepsTacticStateFields(): void
    {
        $source = (string) file_get_contents(
            dirname(__DIR__, 3) . '/web/bundles/fixture/live.js'
        );

        foreach (['tactic', 'marking', 'offside_trap', 'trained_tactic'] as $field) {
            $this->assertStringContainsString(
                $field . ': payload.' . $field . ' ?? null',
                $source,
                "SSE normalization must preserve {$field}."
            );
        }

        $this->assertStringContainsString(
            'ev.tactic || LIVE_STYLE || INITIAL_STYLE',
            $source,
            'Incomplete tactic events must keep current live state instead of restoring page-load state.'
        );
    }

    public function testShootoutLocksTacticAndEffortCommands(): void
    {
        $this->assertFalse(LiveActionController::phaseAllowsLiveCommands('shootout_wait'));
        $this->assertFalse(LiveActionController::phaseAllowsLiveCommands('shootout'));
        $this->assertFalse(LiveActionController::phaseAllowsLiveCommands('finished'));
        $this->assertTrue(LiveActionController::phaseAllowsLiveCommands('extra_time_second'));
    }
}
