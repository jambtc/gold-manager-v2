<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\WeeklyMissionService;
use app\models\ClubInfrastructure;
use app\models\NewsItem;
use app\models\Stadium;
use app\models\Team;
use app\models\TeamTransaction;
use app\models\WeeklyMissionProgress;
use Codeception\Test\Unit;
use Yii;
use yii\base\Event;
use yii\base\ModelEvent;
use yii\db\Transaction;

final class InfrastructureLifecycleAtomicityTest extends Unit
{
    private ?Transaction $_transaction = null;
    private int $_teamId;

    protected function _before(): void
    {
        $this->_transaction = Yii::$app->db->beginTransaction();
        Yii::$app->db->createCommand()->insert('{{%team}}', [
            'name' => 'Infrastructure lifecycle ' . bin2hex(random_bytes(6)), 'is_cpu' => 1,
            'is_active' => 0, 'budget' => 1000000, 'created_at' => time(), 'updated_at' => time(),
        ])->execute();
        $this->_teamId = (int) Yii::$app->db->getLastInsertID();
    }

    protected function _after(): void
    {
        $this->_transaction?->rollBack();
    }

    private function asset(bool $stadium): Stadium|ClubInfrastructure
    {
        $asset = $stadium
            ? new Stadium(['team_id' => $this->_teamId, 'name' => 'Lifecycle stadium', 'capacity' => 10000, 'upgrade_cost' => 100000, 'level' => 1])
            : new ClubInfrastructure(['team_id' => $this->_teamId, 'type' => 'medical_center', 'level' => 1]);
        $asset->failure_active = 1;
        $asset->condition = 20;
        $this->assertTrue($asset->save(false));
        return $asset::findOne($asset->id);
    }

    private function completedAsset(bool $stadium): Stadium|ClubInfrastructure
    {
        $asset = $this->asset($stadium);
        if ($asset instanceof Stadium) {
            $asset->construction_started_at = time() - 100;
            $asset->construction_ends_at = time() - 1;
            $asset->construction_capacity_delta = 5000;
            $asset->construction_level_delta = 1;
            $asset->construction_next_upgrade_cost = 140000;
        } else {
            $asset->build_started_at = time() - 100;
            $asset->build_ends_at = time() - 1;
        }
        $this->assertTrue($asset->save(false));
        return $asset;
    }

    private function wallet(): array
    {
        return [
            (int) Team::findOne($this->_teamId)->budget,
            TeamTransaction::find()->where(['team_id' => $this->_teamId])->orderBy('id')->asArray()->all(),
        ];
    }

    public static function assetProvider(): array
    {
        return [[false], [true]];
    }

    /** @dataProvider assetProvider */
    public function testStaleRepairCannotChargeTwice(bool $stadium): void
    {
        $first = $this->asset($stadium);
        $second = $first::findOne($first->id);
        $firstTeam = Team::findOne($this->_teamId);
        $secondTeam = Team::findOne($this->_teamId);
        $cost = $first->repairCost();
        $this->assertTrue($first->repair($firstTeam));
        $this->assertFalse($second->repair($secondTeam));
        $this->assertSame(1000000 - $cost, (int) $firstTeam->budget);
        $this->assertSame(1000000 - $cost, $this->wallet()[0]);
        $this->assertSame(1, count($this->wallet()[1]));
        $this->assertSame(0, (int) $first->failure_active);
        $this->assertGreaterThanOrEqual(50, (int) $first->condition);
    }

    public function testIndependentRepairsCannotLoseStaleWalletDebits(): void
    {
        $building = $this->asset(false);
        $stadium = $this->asset(true);
        $firstTeam = Team::findOne($this->_teamId);
        $secondTeam = Team::findOne($this->_teamId);
        $cost = $building->repairCost() + $stadium->repairCost();
        $this->assertTrue($building->repair($firstTeam));
        $this->assertTrue($stadium->repair($secondTeam));
        $this->assertSame(1000000 - $cost, $this->wallet()[0]);
        $this->assertSame(-$cost, array_sum(array_column($this->wallet()[1], 'amount')));
    }

    /** @dataProvider assetProvider */
    public function testRepairPriceUsesCurrentAssetAndExactBudget(bool $stadium): void
    {
        $asset = $this->asset($stadium);
        if ($stadium) {
            Stadium::updateAll(['capacity' => 15000], ['id' => $asset->id]);
        } else {
            ClubInfrastructure::updateAll(['level' => 2], ['id' => $asset->id]);
        }
        $current = $asset::findOne($asset->id);
        $cost = $current->repairCost();
        Team::updateAll(['budget' => $cost], ['id' => $this->_teamId]);
        $this->assertTrue($asset->repair(Team::findOne($this->_teamId)));
        $this->assertSame(0, $this->wallet()[0]);
        $this->assertSame(-$cost, (int) $this->wallet()[1][0]['amount']);
    }

    /** @dataProvider assetProvider */
    public function testNegativeRepairCostCannotCreditWallet(bool $stadium): void
    {
        $previous = getenv('GM_INFRA_REPAIR_COST_RATE');
        $asset = $this->asset($stadium);
        try {
            putenv('GM_INFRA_REPAIR_COST_RATE=-1');
            $this->assertFalse($asset->repair(Team::findOne($this->_teamId)));
            $this->assertSame([1000000, []], $this->wallet());
        } finally {
            putenv($previous === false ? 'GM_INFRA_REPAIR_COST_RATE' : 'GM_INFRA_REPAIR_COST_RATE=' . $previous);
        }
    }

    /** @dataProvider assetProvider */
    public function testRepairUsesCurrentBudgetAndRejectsForeignWallet(bool $stadium): void
    {
        $asset = $this->asset($stadium);
        $team = Team::findOne($this->_teamId);
        Team::updateAll(['budget' => 0], ['id' => $this->_teamId]);
        $this->assertFalse($asset->repair($team));
        $this->assertSame([0, []], $this->wallet());
        $foreign = new Team(['name' => 'Foreign repair wallet', 'budget' => 1000000, 'is_cpu' => 1, 'is_active' => 0]);
        $this->assertTrue($foreign->save(false));
        $this->assertFalse($asset->repair($foreign));
        $this->assertSame([0, []], $this->wallet());
        $this->assertSame(1000000, (int) Team::findOne($foreign->id)->budget);
    }

    /** @dataProvider repairFailureProvider */
    public function testRepairPersistenceFailureRollsBack(bool $stadium, string $stage): void
    {
        $asset = $this->asset($stadium);
        $class = match ($stage) {
            'wallet' => Team::class,
            'ledger' => TeamTransaction::class,
            default => $asset::class,
        };
        $eventName = $stage === 'ledger' ? TeamTransaction::EVENT_BEFORE_INSERT : $class::EVENT_BEFORE_UPDATE;
        $handler = static function (ModelEvent $event): void {
            $event->isValid = false;
        };
        Event::on($class, $eventName, $handler);
        try {
            try {
                $result = $asset->repair(Team::findOne($this->_teamId));
                $this->assertFalse($result);
            } catch (\RuntimeException) {
                // Persistence rejection must not leave a debit or a repaired asset.
            }
        } finally {
            Event::off($class, $eventName, $handler);
        }
        $this->assertSame([1000000, []], $this->wallet());
        $asset->refresh();
        $this->assertSame(1, (int) $asset->failure_active);
        $this->assertSame(20, (int) $asset->condition);
    }

    public static function repairFailureProvider(): array
    {
        return [[false, 'wallet'], [false, 'ledger'], [false, 'asset'], [true, 'wallet'], [true, 'ledger'], [true, 'asset']];
    }

    /** @dataProvider assetProvider */
    public function testCompletionCannotApplyTwiceFromStaleObjects(bool $stadium): void
    {
        $first = $this->completedAsset($stadium);
        $second = $first::findOne($first->id);
        $this->assertTrue($first->checkAndCompleteConstruction());
        $this->assertFalse($second->checkAndCompleteConstruction());
        $this->assertSame(2, (int) $first->level);
        $this->assertFalse($first->isConstructionComplete());
        if ($first instanceof Stadium) {
            $this->assertSame(15000, (int) $first->capacity);
            $this->assertSame(140000, (int) $first->upgrade_cost);
        }
        $this->assertSame([1000000, []], $this->wallet());
    }

    /** @dataProvider assetProvider */
    public function testFutureConstructionCannotCompleteFromStaleTimer(bool $stadium): void
    {
        $asset = $this->completedAsset($stadium);
        $column = $stadium ? 'construction_ends_at' : 'build_ends_at';
        $asset::updateAll([$column => time() + 3600], ['id' => $asset->id]);
        $this->assertFalse($asset->checkAndCompleteConstruction());
        $this->assertSame(1, (int) $asset::findOne($asset->id)->level);
    }

    /** @dataProvider assetProvider */
    public function testCompletionFailureDoesNotClearTimer(bool $stadium): void
    {
        $asset = $this->completedAsset($stadium);
        $before = $asset->attributes;
        $handler = static function (ModelEvent $event): void {
            $event->isValid = false;
        };
        Event::on($asset::class, $asset::EVENT_BEFORE_UPDATE, $handler);
        try {
            try {
                $result = $asset->checkAndCompleteConstruction();
                $this->assertFalse($result);
            } catch (\RuntimeException) {
                // A failed completion is still pending and can be retried.
            }
        } finally {
            Event::off($asset::class, $asset::EVENT_BEFORE_UPDATE, $handler);
        }
        $this->assertSame($before, $asset::findOne($asset->id)->attributes);
    }

    public function testCompletionDoesNotRepeatMissionEffects(): void
    {
        Yii::$app->db->createCommand()->insert('{{%user}}', [
            'username' => 'lifecycle-mission-' . bin2hex(random_bytes(6)), 'password_hash' => 'unused',
            'auth_key' => 'unused', 'role' => 'manager', 'status' => 'active', 'created_at' => time(), 'updated_at' => time(),
        ])->execute();
        $userId = (int) Yii::$app->db->getLastInsertID();
        Team::updateAll(['user_id' => $userId, 'is_cpu' => 0], ['id' => $this->_teamId]);
        $progress = new WeeklyMissionProgress(['user_id' => $userId, 'week_start' => WeeklyMissionService::currentWeekStart()]);
        $progress->setMissions([['code' => 'week_upgrade_1', 'target' => 1, 'current' => 0, 'completed' => false]]);
        $this->assertTrue($progress->save(false));
        $first = $this->completedAsset(false);
        $second = $first::findOne($first->id);
        $this->assertTrue($first->checkAndCompleteConstruction());
        $progress->refresh();
        $this->assertTrue($progress->getMissions()[0]['completed']);
        $after = [$this->wallet(), $progress->attributes, NewsItem::find()->where(['user_id' => $userId])->asArray()->all()];
        $this->assertFalse($second->checkAndCompleteConstruction());
        $progress->refresh();
        $this->assertSame($after, [$this->wallet(), $progress->attributes, NewsItem::find()->where(['user_id' => $userId])->asArray()->all()]);
    }
}
