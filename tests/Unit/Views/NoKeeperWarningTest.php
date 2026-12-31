<?php

declare(strict_types=1);

namespace app\tests\Unit\Views;

use app\components\FormationStrengthHelper;
use app\models\FormationSlot;
use app\models\Player;

/**
 * Issue #151 (Sergio, option 2): Tactics warns when nobody is in goal, without blocking the save
 * (the drag swaps pass through an empty goal). The engine puts the best saver in goal at kick-off.
 */
final class NoKeeperWarningTest extends \Codeception\Test\Unit
{
    private const MESSAGE = 'No goalkeeper in goal: at kick-off, the player with the best saving skill will go in goal.';

    private function source(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/' . $path);
    }

    private function slot(int $zone, ?string $position): FormationSlot
    {
        $slot = new FormationSlot();
        $slot->zone = $zone;
        $player = null;
        if ($position !== null) {
            $player = new Player();
            $player->position = $position;
        }
        $slot->populateRelation('player', $player);
        return $slot;
    }

    public function testKeeperInGoalIsRecognisedInBothGoalZones(): void
    {
        $this->assertTrue(FormationStrengthHelper::hasKeeperInGoal([$this->slot(1002, 'DF'), $this->slot(64, 'GK')]));
        $this->assertTrue(FormationStrengthHelper::hasKeeperInGoal([$this->slot(10, 'gk')]));
    }

    public function testEmptyGoalOrOutfieldPlayerInGoalIsNoKeeper(): void
    {
        $this->assertFalse(FormationStrengthHelper::hasKeeperInGoal([]));
        $this->assertFalse(FormationStrengthHelper::hasKeeperInGoal([$this->slot(1002, 'DF'), $this->slot(1013, 'GK')]));
        $this->assertFalse(FormationStrengthHelper::hasKeeperInGoal([$this->slot(64, 'DF')]));
        $this->assertFalse(FormationStrengthHelper::hasKeeperInGoal([$this->slot(64, null)]));
    }

    public function testTacticsNoticeIsAlwaysInThePageAndToggledByHidden(): void
    {
        $src = $this->source('views/formation/view.php');
        $this->assertStringContainsString('id="no-keeper-warn"', $src);
        $this->assertStringContainsString("\$showNoKeeperWarning ? '' : ' hidden'", $src);
        $this->assertStringContainsString('FormationStrengthHelper::hasKeeperInGoal($slots)', $src);
        $this->assertStringContainsString("Yii::t('app', '" . self::MESSAGE . "')", $src);
        $this->assertMatchesRegularExpression('/class="gm-lineup-warn gm-lineup-warn-long mb-3" id="no-keeper-warn"<\?=/', $src, 'same look as the incomplete-lineup notice, no inline style');
        $this->assertStringContainsString('.gm-lineup-warn.gm-lineup-warn-long', $this->source('web/bundles/formation/formation.css'));
    }

    public function testSavingAnEmptyGoalIsNotBlocked(): void
    {
        // The notice must not turn into a block: clearing the goal stays allowed in save-slot.
        $controller = $this->source('controllers/FormationController.php');
        $this->assertStringNotContainsString('hasKeeperInGoal', $controller);
    }

    public function testLoadingALineupUpdatesTheNoticeLive(): void
    {
        $this->assertStringContainsString("'keeper' => FormationStrengthHelper::hasKeeperInGoal(\$slots)", $this->source('components/FormationPresetService.php'));
        $js = $this->source('web/bundles/formation/formation.js');
        $this->assertStringContainsString("getElementById('no-keeper-warn')", $js);
        $this->assertStringContainsString('st.keeper', $js);
    }

    public function testNoticeIsTranslated(): void
    {
        $it = require dirname(__DIR__, 3) . '/messages/it-IT/app.php';
        $this->assertSame("Nessun portiere in porta: al calcio d'inizio ci andrà il giocatore con la parata migliore.", $it[self::MESSAGE] ?? '');
        $en = require dirname(__DIR__, 3) . '/messages/en-US/app.php';
        $this->assertArrayHasKey(self::MESSAGE, $en);
    }
}
