<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\WagePaymentService;
use app\models\Team;
use app\models\TeamTransaction;
use app\models\TeamWageDue;
use Codeception\Test\Unit;
use Yii;
use yii\db\Transaction;

/**
 * SIP-0317: managed teams pay player wages within 48 hours; on time lifts morale,
 * late is charged anyway and lowers it, repeated outcomes weigh more.
 */
final class WagePaymentServiceTest extends Unit
{
    private ?Transaction $transaction = null;
    private int $teamId;
    private int $userId;
    private int $playerId;
    private int $youthId;

    protected function _before(): void
    {
        $this->transaction = Yii::$app->db->beginTransaction();
        $db = Yii::$app->db;
        $now = time();
        $tag = bin2hex(random_bytes(5));
        $db->createCommand()->insert('{{%user}}', [
            'username' => 'wage-' . $tag, 'password_hash' => 'x', 'auth_key' => $tag,
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $this->userId = (int) $db->getLastInsertID();
        $db->createCommand()->insert('{{%team}}', [
            'name' => 'WageTest-' . $tag, 'budget' => 100000, 'user_id' => $this->userId,
            'is_cpu' => 0, 'is_active' => 0, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $this->teamId = (int) $db->getLastInsertID();
        $this->playerId = $this->insertPlayer(0, 8);
        $this->youthId = $this->insertPlayer(1, 9);
    }

    protected function _after(): void
    {
        $this->transaction?->rollBack();
        $this->transaction = null;
    }

    private function insertPlayer(int $youth, int $number): int
    {
        $now = time();
        Yii::$app->db->createCommand()->insert('{{%player}}', [
            'name' => 'WagePlayer', 'position' => 'MF', 'team_id' => $this->teamId, 'number' => $number,
            'is_youth' => $youth, 'morale' => 50, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();

        return (int) Yii::$app->db->getLastInsertID();
    }

    private function team(): Team
    {
        $team = Team::findOne($this->teamId);
        $this->assertNotNull($team);

        return $team;
    }

    private function morale(int $playerId): int
    {
        return (int) Yii::$app->db->createCommand('SELECT morale FROM {{%player}} WHERE id = :id', [':id' => $playerId])->queryScalar();
    }

    public function testOpenDueIsIdempotentPerDayAndDoesNotCharge(): void
    {
        $now = time();
        $first = WagePaymentService::openDue($this->team(), 30000, $now);
        $second = WagePaymentService::openDue($this->team(), 30000, $now + 60);

        $this->assertNotNull($first);
        $this->assertSame((int) $first->id, (int) $second?->id);
        $this->assertSame($now + WagePaymentService::WINDOW_SECONDS, (int) $first->due_at);
        $this->assertSame(100000, (int) $this->team()->budget);
        $this->assertSame(1, (int) TeamWageDue::find()->where(['team_id' => $this->teamId])->count());
    }

    public function testCpuTeamGetsNoDue(): void
    {
        Yii::$app->db->createCommand()->update('{{%team}}', ['user_id' => null], ['id' => $this->teamId])->execute();

        $this->assertNull(WagePaymentService::openDue($this->team(), 30000, time()));
        $this->assertFalse(WagePaymentService::isManaged($this->team()));
    }

    public function testPayingOnTimeChargesAndLiftsFirstTeamMorale(): void
    {
        $now = time();
        WagePaymentService::openDue($this->team(), 30000, $now);

        $result = WagePaymentService::payNow($this->team(), $now + 3600);

        $this->assertTrue($result['ok']);
        $this->assertSame(70000, (int) $this->team()->budget);
        $this->assertSame(50 + WagePaymentService::ON_TIME_BONUS, $this->morale($this->playerId));
        $this->assertSame(50, $this->morale($this->youthId));
        $due = TeamWageDue::findOne(['team_id' => $this->teamId]);
        $this->assertSame(TeamWageDue::STATUS_PAID, $due?->status);
        $this->assertSame(-30000, (int) TeamTransaction::find()
            ->where(['team_id' => $this->teamId, 'category' => TeamTransaction::CAT_PLAYER_WAGES])->sum('amount'));
        $this->assertFalse(WagePaymentService::payNow($this->team(), $now + 7200)['ok']);
    }

    public function testPayNowRefusesWithoutEnoughBudget(): void
    {
        WagePaymentService::openDue($this->team(), 150000, time());

        $result = WagePaymentService::payNow($this->team(), time());

        $this->assertFalse($result['ok']);
        $this->assertSame(100000, (int) $this->team()->budget);
        $this->assertNotNull(WagePaymentService::pendingFor($this->teamId));
    }

    public function testOverdueDueIsChargedLateEvenBelowZero(): void
    {
        $now = time();
        WagePaymentService::openDue($this->team(), 150000, $now);

        $this->assertSame(0, WagePaymentService::settleOverdue($now + 3600));
        $this->assertSame(1, WagePaymentService::settleOverdue($now + WagePaymentService::WINDOW_SECONDS));

        $this->assertSame(-50000, (int) $this->team()->budget);
        $this->assertSame(50 - WagePaymentService::LATE_PENALTY, $this->morale($this->playerId));
        $this->assertSame(TeamWageDue::STATUS_LATE, TeamWageDue::findOne(['team_id' => $this->teamId])?->status);
        $this->assertNull(WagePaymentService::pendingFor($this->teamId));
    }

    public function testRepeatedOutcomesWeighMore(): void
    {
        $day = 86400;
        $start = time();
        for ($week = 0; $week < 3; $week++) {
            $t = $start + $week * 7 * $day;
            WagePaymentService::openDue($this->team(), 1000, $t);
            WagePaymentService::settleOverdue($t + WagePaymentService::WINDOW_SECONDS);
        }
        $late = TeamWageDue::find()->select('morale_delta')->where(['team_id' => $this->teamId])->orderBy(['id' => SORT_ASC])->column();
        $this->assertSame([-5, -7, -9], array_map('intval', $late));

        $this->assertSame(WagePaymentService::ON_TIME_BONUS, WagePaymentService::moraleDelta($this->teamId, true));
    }

    public function testOnTimeStreakBonusFromThirdPayment(): void
    {
        $day = 86400;
        $start = time();
        $deltas = [];
        for ($week = 0; $week < 3; $week++) {
            $t = $start + $week * 7 * $day;
            WagePaymentService::openDue($this->team(), 1000, $t);
            WagePaymentService::payNow($this->team(), $t + 60);
        }
        foreach (TeamWageDue::find()->where(['team_id' => $this->teamId])->orderBy(['id' => SORT_ASC])->all() as $due) {
            $deltas[] = (int) $due->morale_delta;
        }
        $this->assertSame([2, 2, 3], $deltas);
    }

    public function testOpeningANewDueSettlesTheOldOneLateFirst(): void
    {
        $now = time();
        WagePaymentService::openDue($this->team(), 1000, $now);
        WagePaymentService::openDue($this->team(), 1000, $now + 7 * 86400);

        $statuses = TeamWageDue::find()->select('status')->where(['team_id' => $this->teamId])->orderBy(['id' => SORT_ASC])->column();
        $this->assertSame([TeamWageDue::STATUS_LATE, TeamWageDue::STATUS_PENDING], $statuses);
    }

    public function testMoraleStaysWithinBounds(): void
    {
        Yii::$app->db->createCommand()->update('{{%player}}', ['morale' => 99], ['id' => $this->playerId])->execute();
        WagePaymentService::openDue($this->team(), 1000, time());
        WagePaymentService::payNow($this->team(), time());
        $this->assertSame(100, $this->morale($this->playerId));
    }
}
