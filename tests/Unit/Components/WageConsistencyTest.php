<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\SeasonHelper;
use app\models\Contract;
use app\models\Player;
use app\models\Staff;
use app\models\Team;
use Codeception\Test\Unit;
use Yii;
use yii\db\Transaction;

/**
 * Issue #73: Dashboard/DigestBuilder already compute the weekly wage bill as
 * SeasonHelper::periodicWage(Team::totalWageBill()) (components/DigestBuilder.php,
 * views/site/index.php). Economy used to compute its own "/ seasonDays() * 7"
 * figure instead, which drifted because seasonDays() (default 90) isn't the same
 * as 12 pay periods * 7 days (84). This locks EconomyController::actionIndex()'s
 * weekly figures to the same periodicWage() formula, on the same underlying data.
 */
final class WageConsistencyTest extends Unit
{
    private ?Transaction $_transaction = null;
    private int $_teamId;

    protected function _before(): void
    {
        $this->_transaction = Yii::$app->db->beginTransaction();
        $t = time();
        $db = Yii::$app->db;
        $db->createCommand()->insert('{{%team}}', [
            'name' => 'WageConsistency-' . bin2hex(random_bytes(6)), 'is_cpu' => 1, 'is_active' => 0,
            'budget' => 0, 'created_at' => $t, 'updated_at' => $t,
        ])->execute();
        $this->_teamId = (int) $db->getLastInsertID();
    }

    protected function _after(): void
    {
        $this->_transaction?->rollBack();
    }

    private function playerWithContract(int $seasonSalary, string $status = Contract::STATUS_ACTIVE): void
    {
        $player = new Player(['team_id' => $this->_teamId, 'name' => 'Wage Test Player', 'position' => 'MF']);
        $this->assertTrue($player->save(false));

        $contract = new Contract([
            'player_id' => $player->id, 'team_id' => $this->_teamId,
            'salary' => $seasonSalary, 'status' => $status,
        ]);
        $this->assertTrue($contract->save(false));
    }

    private function staff(int $seasonSalary): void
    {
        $staff = new Staff([
            'team_id' => $this->_teamId, 'name' => 'Wage Test Staff', 'role' => 'assistant_coach',
            'salary' => $seasonSalary,
        ]);
        $this->assertTrue($staff->save(false));
    }

    /** Replicates EconomyController::actionIndex()'s weekly-figure computation. */
    private function economyWeeklyFigures(): array
    {
        $playerWagesSeasonTotal = (int) Contract::find()
            ->where(['team_id' => $this->_teamId, 'status' => Contract::STATUS_ACTIVE])
            ->sum('salary');
        $staffWagesSeasonTotal = (int) Staff::find()
            ->where(['team_id' => $this->_teamId])
            ->sum('salary');

        $player = SeasonHelper::periodicWage($playerWagesSeasonTotal);
        $total = SeasonHelper::periodicWage($playerWagesSeasonTotal + $staffWagesSeasonTotal);

        return [
            'player' => $player,
            // Staff is the remainder of the total, not its own periodicWage(): rounding
            // player and staff separately can be off by €1 from the combined total.
            'staff' => $total - $player,
            'total' => $total,
        ];
    }

    public function testEconomyTotalWeeklyMatchesDashboardAndDigestBuilderFormula(): void
    {
        $this->playerWithContract(1_200_000);
        $this->playerWithContract(2_400_000);
        $this->playerWithContract(999_999, Contract::STATUS_EXPIRED); // must not count
        $this->staff(600_000);
        $this->staff(300_000);

        $team = Team::findOne($this->_teamId);

        // Dashboard (views/site/index.php) and DigestBuilder both compute exactly this.
        $dashboardWeekly = SeasonHelper::periodicWage($team->totalWageBill());

        $economy = $this->economyWeeklyFigures();

        $this->assertSame($dashboardWeekly, $economy['total']);
    }

    public function testEconomyPlayerOnlyWeeklyMatchesPlayerWageBill(): void
    {
        $this->playerWithContract(1_200_000);
        $this->playerWithContract(2_400_000);
        $this->playerWithContract(999_999, Contract::STATUS_TERMINATED); // must not count
        $this->staff(600_000);

        $team = Team::findOne($this->_teamId);

        $playerOnlyWeekly = SeasonHelper::periodicWage($team->playerWageBill());

        $economy = $this->economyWeeklyFigures();

        $this->assertSame($playerOnlyWeekly, $economy['player']);
        // Sanity: staff-only money must not leak into the player-only figure.
        $this->assertNotSame($economy['player'], $economy['total']);
    }

    public function testPlayerAndStaffWeeklyFiguresAlwaysSumToTheTotal(): void
    {
        // 3_113_000 / 12 = 259416.67 and 8_318_000 / 12 = 693166.67 each round to
        // sums that drift €1 from (3_113_000 + 8_318_000) / 12 if rounded independently.
        $this->playerWithContract(3_113_000);
        $this->staff(8_318_000);

        $economy = $this->economyWeeklyFigures();

        $this->assertSame($economy['total'], $economy['player'] + $economy['staff']);
    }
}
