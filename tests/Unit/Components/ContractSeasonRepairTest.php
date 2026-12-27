<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\ContractSeasonRepair;
use app\components\seeders\PlayerSeeder;
use app\models\Contract;
use Yii;

/**
 * Issue #100: contracts that start before their creation season are shifted by
 * (creation season - 1); correct ones are left alone; the seeder uses the given season.
 */
final class ContractSeasonRepairTest extends \Codeception\Test\Unit
{
    private const S2 = 1_800_000_000;
    private const S3 = 1_810_000_000;
    private const TEAM = 991001;

    /** @var int[] */
    private array $ids = [];


    protected function _after(): void
    {
        if ($this->ids !== []) {
            Yii::$app->db->createCommand()->delete('{{%contract}}', ['id' => $this->ids])->execute();
        }
    }

    public function testSeasonAtFollowsTheRolloverTimes(): void
    {
        $starts = [2 => self::S2, 3 => self::S3];

        $this->assertSame(1, ContractSeasonRepair::seasonAt(self::S2 - 1, $starts));
        $this->assertSame(2, ContractSeasonRepair::seasonAt(self::S2, $starts));
        $this->assertSame(2, ContractSeasonRepair::seasonAt(self::S3 - 1, $starts));
        $this->assertSame(3, ContractSeasonRepair::seasonAt(self::S3 + 5, $starts));
    }

    public function testFaultyContractsAreShiftedAndCorrectOnesKept(): void
    {
        $starts = [2 => self::S2, 3 => self::S3];
        $seededInS3   = $this->contract(1, 4, self::S3 + 10);                  // seeder at the 2->3 rollover
        $renewedInS3  = $this->contract(2, 4, self::S3 + 100);                 // contracts page renewal (min season 1, +1)
        $seededInS2   = $this->contract(1, 2, self::S2 + 10);                  // seeder at the 1->2 rollover
        $transferS2   = $this->contract(2, 4, self::S2 + 500);                 // correct: started in its season
        $autoRenewS1  = $this->contract(2, 4, self::S2 - 1000);                // correct: signed in season 1 for season 2
        $expired      = $this->contract(1, 2, self::S3 + 20, Contract::STATUS_EXPIRED);

        $changed = ContractSeasonRepair::repair($starts, $this->ids);

        $this->assertSame(3, $changed);
        $this->assertSeasons($seededInS3, 3, 6);
        $this->assertSeasons($renewedInS3, 4, 6);
        $this->assertSeasons($seededInS2, 2, 3);
        $this->assertSeasons($transferS2, 2, 4);
        $this->assertSeasons($autoRenewS1, 2, 4);
        $this->assertSeasons($expired, 1, 2);

        $this->assertSame(0, ContractSeasonRepair::repair($starts, $this->ids), 'running it twice changes nothing');
    }

    public function testSeederStartsContractsInTheGivenSeason(): void
    {
        $built = (new PlayerSeeder())->buildPlayer(self::TEAM, 'MF', 8, 'Test Player', 'ITA', 3);
        $contract = $built['contract'];

        $this->assertSame(3, (int) $contract->season_start);
        $this->assertGreaterThanOrEqual(3, (int) $contract->season_end);
        $this->assertLessThanOrEqual(6, (int) $contract->season_end);
    }

    private function contract(int $start, int $end, int $createdAt, string $status = Contract::STATUS_ACTIVE): int
    {
        $db = Yii::$app->db;
        // Only the season columns matter here: no player/team rows are needed, so the
        // foreign key checks are off for this insert alone (rows removed in _after()).
        $db->createCommand('SET FOREIGN_KEY_CHECKS = 0')->execute();
        try {
            $db->createCommand()->insert('{{%contract}}', [
                'player_id' => 991001, 'team_id' => self::TEAM, 'salary' => 10000,
                'season_start' => $start, 'season_end' => $end, 'status' => $status,
                'created_at' => $createdAt, 'updated_at' => $createdAt,
            ])->execute();
            $id = (int) $db->getLastInsertID();
        } finally {
            $db->createCommand('SET FOREIGN_KEY_CHECKS = 1')->execute();
        }
        $this->ids[] = $id;

        return $id;
    }

    private function assertSeasons(int $id, int $start, int $end): void
    {
        $row = Yii::$app->db->createCommand('SELECT season_start, season_end FROM {{%contract}} WHERE id = :id', [':id' => $id])->queryOne();
        $this->assertIsArray($row);
        $this->assertSame([$start, $end], [(int) $row['season_start'], (int) $row['season_end']]);
    }
}
