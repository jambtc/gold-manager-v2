<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\DailyActionsBuilder;
use app\components\SeasonHelper;
use app\models\Team;
use app\models\TransferOffer;
use Codeception\Test\Unit;
use Yii;
use yii\db\Transaction;

/**
 * Issue #39: the wage warning compares the weekly share, and every place counts
 * incoming transfer offers the same way.
 */
final class DashboardCountsIssue39Test extends Unit
{
    private ?Transaction $transaction = null;
    private int $teamId;
    private int $buyerId;

    protected function _before(): void
    {
        $this->transaction = Yii::$app->db->beginTransaction();
        $this->teamId = $this->insertTeam('Seller');
        $this->buyerId = $this->insertTeam('Buyer');
    }

    protected function _after(): void
    {
        $this->transaction?->rollBack();
        $this->transaction = null;
    }

    private function insertTeam(string $name): int
    {
        $now = time();
        Yii::$app->db->createCommand()->insert('{{%team}}', [
            'name' => $name . '-' . bin2hex(random_bytes(4)), 'budget' => 0, 'is_cpu' => 0, 'is_active' => 0,
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();

        return (int) Yii::$app->db->getLastInsertID();
    }

    private function insertPlayer(int $number, int $salary): int
    {
        $now = time();
        $db = Yii::$app->db;
        $db->createCommand()->insert('{{%player}}', [
            'name' => 'Issue39', 'position' => 'MF', 'team_id' => $this->teamId, 'number' => $number,
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $playerId = (int) $db->getLastInsertID();
        if ($salary > 0) {
            $db->createCommand()->insert('{{%contract}}', [
                'player_id' => $playerId, 'team_id' => $this->teamId, 'salary' => $salary, 'status' => 'active',
                'created_at' => $now, 'updated_at' => $now,
            ])->execute();
        }

        return $playerId;
    }

    private function insertOffer(int $playerId, string $status, int $expiresAt): void
    {
        $now = time();
        $db = Yii::$app->db;
        $db->createCommand()->insert('{{%transfer}}', [
            'player_id' => $playerId, 'from_team_id' => $this->teamId, 'status' => 'bid_made',
            'listed_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $db->createCommand()->insert('{{%transfer_offer}}', [
            'transfer_id' => (int) $db->getLastInsertID(), 'from_team_id' => $this->buyerId, 'to_team_id' => $this->teamId,
            'player_id' => $playerId, 'offered_fee' => 1000, 'status' => $status, 'expires_at' => $expiresAt,
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();
    }

    private function setBudget(int $budget): Team
    {
        Yii::$app->db->createCommand()->update('{{%team}}', ['budget' => $budget], ['id' => $this->teamId])->execute();
        $team = Team::findOne($this->teamId);
        $this->assertNotNull($team);

        return $team;
    }

    /** @param list<array{icon:string,label:string,url:string,urgency:string}> $actions */
    private function hasWageWarning(array $actions): bool
    {
        foreach ($actions as $action) {
            if ($action['label'] === Yii::t('app', 'Budget covers less than 2 weeks of wages.')) {
                return true;
            }
        }

        return false;
    }

    public function testPendingIncomingCountSkipsExpiredAndAnswered(): void
    {
        $now = time();
        $this->insertOffer($this->insertPlayer(2, 0), TransferOffer::STATUS_PENDING, $now + 3600);
        $this->insertOffer($this->insertPlayer(3, 0), TransferOffer::STATUS_PENDING, $now + 7200);
        $this->insertOffer($this->insertPlayer(4, 0), TransferOffer::STATUS_PENDING, $now - 60);
        $this->insertOffer($this->insertPlayer(5, 0), TransferOffer::STATUS_REJECTED, $now + 3600);

        $this->assertSame(2, TransferOffer::pendingIncomingCount($this->teamId, $now));
        $this->assertSame(0, TransferOffer::pendingIncomingCount($this->buyerId, $now));
    }

    public function testBoardMandateBonusAndPenaltyShowUpInTheMovements(): void
    {
        $db = Yii::$app->db;
        $now = time();
        $tag = bin2hex(random_bytes(4));
        $db->createCommand()->insert('{{%user}}', [
            'username' => 'board-' . $tag, 'password_hash' => 'x', 'auth_key' => $tag, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $userId = (int) $db->getLastInsertID();
        $db->createCommand()->update('{{%team}}', ['user_id' => $userId, 'budget' => 1_000_000], ['id' => $this->teamId])->execute();
        $db->createCommand()->insert('{{%board_mandate}}', [
            'team_id' => $this->teamId, 'competition_id' => 0, 'season' => 9001, 'objective' => 'champion', 'budget_bonus' => 250_000,
            'penalty_pct' => 10, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $db->createCommand()->insert('{{%board_mandate}}', [
            'team_id' => $this->teamId, 'competition_id' => 0, 'season' => 9002, 'objective' => 'champion', 'budget_bonus' => 1,
            'penalty_pct' => 10, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ])->execute();

        // Champion objective: 1st of 2 earns the bonus, 2nd of 2 takes the 10% penalty.
        \app\components\BoardMandateService::evaluate($this->teamId, 9001, [$this->teamId, $this->buyerId]);
        \app\components\BoardMandateService::evaluate($this->teamId, 9002, [$this->buyerId, $this->teamId]);

        $budget = (int) $db->createCommand('SELECT budget FROM {{%team}} WHERE id = :id', [':id' => $this->teamId])->queryScalar();
        $this->assertSame(1_125_000, $budget);
        $amounts = array_map('intval', (new \yii\db\Query())->select('amount')->from('{{%team_transaction}}')
            ->where(['team_id' => $this->teamId, 'category' => \app\models\TeamTransaction::CAT_BOARD_MANDATE])->orderBy('id')->column());
        $this->assertSame([250_000, -125_000], $amounts);
    }

    public function testWageWarningUsesTheWeeklyShareOfTheSeasonBill(): void
    {
        $this->insertPlayer(6, 1_200_000); // season bill
        $weekly = SeasonHelper::periodicWage(1_200_000);

        // Three weeks covered but far below the season bill: no warning (the old bug).
        $this->assertFalse($this->hasWageWarning(DailyActionsBuilder::build($this->setBudget($weekly * 3))));
        $this->assertTrue($this->hasWageWarning(DailyActionsBuilder::build($this->setBudget($weekly * 2 - 1))));
    }
}
