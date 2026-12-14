<?php

declare(strict_types=1);

namespace app\tests\Unit\Commands;

use app\commands\EconomyController;
use app\models\ClubInfrastructure;
use app\models\Player;
use Codeception\Test\Unit;
use Yii;
use yii\db\Transaction;

/**
 * SIP-0289 DEP-09: medical_center moved from a flat +1 week/level recovery
 * (unbounded, already moot past level ~4 since injuries cap at 4 weeks) to a
 * percentage cut of the remaining weeks (capped 0.90), applied before the
 * existing flat doctor/base reduction.
 */
final class EconomyApplyWeeklyRecoveryMedicalTest extends Unit
{
    private ?Transaction $_transaction = null;
    private EconomyController $_ec;
    private int $_teamId;

    protected function _before(): void
    {
        $this->_transaction = Yii::$app->db->beginTransaction();
        $this->_ec = new EconomyController('economy', Yii::$app);
        $now = Yii::$app->db;
        $t = time();
        $now->createCommand()->insert('{{%team}}', [
            'name' => 'EconRecovery-' . bin2hex(random_bytes(6)), 'is_cpu' => 1, 'is_active' => 0,
            'budget' => 0, 'created_at' => $t, 'updated_at' => $t,
        ])->execute();
        $this->_teamId = (int) $now->getLastInsertID();
    }

    protected function _after(): void
    {
        $this->_transaction?->rollBack();
    }

    private function injuredPlayer(int $weeks): Player
    {
        $player = new Player(['team_id' => $this->_teamId, 'name' => 'Injured Player', 'position' => 'MF',
            'injury_weeks' => $weeks, 'injury_type' => 'medio', 'condition' => 0]);
        $this->assertTrue($player->save(false));
        return $player;
    }

    private function medicalCenter(int $level): void
    {
        $building = new ClubInfrastructure(['team_id' => $this->_teamId, 'type' => ClubInfrastructure::TYPE_MEDICAL_CENTER, 'level' => $level]);
        $this->assertTrue($building->save(false));
    }

    public function testNoMedicalCenterKeepsTheFlatBaselineReduction(): void
    {
        $player = $this->injuredPlayer(8);

        $this->_ec->actionApplyWeeklyRecovery();

        $this->assertSame(7, (int) Player::findOne($player->id)->injury_weeks);
    }

    public function testPartialLevelScalesWithRemainingSeverity(): void
    {
        $this->medicalCenter(3); // 3 * 0.10 = 0.30
        $player = $this->injuredPlayer(8);

        $this->_ec->actionApplyWeeklyRecovery();

        // ceil(8 * (1 - 0.30)) = 6, then the existing flat -1 (no doctor) = 5.
        $this->assertSame(5, (int) Player::findOne($player->id)->injury_weeks);
    }

    public function testMaxLevelCapsAtNinetyPercentNotFullHealing(): void
    {
        $this->medicalCenter(10); // min(0.90, 10*0.10) = 0.90
        $player = $this->injuredPlayer(8);

        $this->_ec->actionApplyWeeklyRecovery();

        // ceil(8 * (1 - 0.90)) = 1, then the existing flat -1 (no doctor) = 0: healed,
        // but because of the flat step, not because the percentage alone reached 100%.
        $healed = Player::findOne($player->id);
        $this->assertSame(0, (int) $healed->injury_weeks);
        $this->assertNull($healed->injury_type);
        $this->assertSame(50, (int) $healed->condition);
    }

    public function testSeverityStillMattersAtMaxLevel(): void
    {
        $this->medicalCenter(10); // 0.90
        $player = $this->injuredPlayer(20);

        $this->_ec->actionApplyWeeklyRecovery();

        // ceil(20 * 0.10) = 2, then -1 = 1: a severe injury is NOT instantly cleared
        // even at the cap, unlike the old flat formula once level >= severity.
        $this->assertSame(1, (int) Player::findOne($player->id)->injury_weeks);
    }
}
