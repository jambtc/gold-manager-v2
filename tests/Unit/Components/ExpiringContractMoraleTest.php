<?php

declare(strict_types=1);

namespace tests\Unit\Components;

use app\components\ExpiringContractMorale;
use app\models\Contract;
use Yii;

/**
 * #104 — weekly morale cost for contracts ending in the current league season.
 */
final class ExpiringContractMoraleTest extends \Codeception\Test\Unit
{
    private const TEAM_ID = 990601;

    protected function _before(): void
    {
        $this->cleanup();
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    public function testPenaltyOnlyForContractsEndingThisSeasonOrEarlier(): void
    {
        $this->assertSame(2, ExpiringContractMorale::penaltyFor($this->contract(3), 3));
        $this->assertSame(2, ExpiringContractMorale::penaltyFor($this->contract(2), 3), 'Already past its end, still active.');
        $this->assertSame(0, ExpiringContractMorale::penaltyFor($this->contract(4), 3), 'Renewed or longer contract.');
        $this->assertSame(0, ExpiringContractMorale::penaltyFor($this->contract(3, 'expired'), 3));
        $this->assertSame(0, ExpiringContractMorale::penaltyFor(null, 3));
    }

    public function testWeekKeyIsIsoYearAndWeek(): void
    {
        $this->assertSame(202653, ExpiringContractMorale::weekKey((int) strtotime('2026-12-31 12:00:00')));
        $this->assertSame(202701, ExpiringContractMorale::weekKey((int) strtotime('2027-01-04 12:00:00')));
        $this->assertSame(
            ExpiringContractMorale::weekKey((int) strtotime('2027-01-04 00:30:00')),
            ExpiringContractMorale::weekKey((int) strtotime('2027-01-10 23:30:00')),
            'Monday to Sunday share one key.'
        );
    }

    public function testAppliedOncePerWeekPerTeam(): void
    {
        $now = (int) strtotime('2027-01-05 06:00:00');
        $key = ExpiringContractMorale::weekKey($now);

        $this->assertFalse(ExpiringContractMorale::alreadyApplied(self::TEAM_ID, $key));

        $db = Yii::$app->db;
        $db->createCommand('SET FOREIGN_KEY_CHECKS=0')->execute();
        try {
            ExpiringContractMorale::markApplied(self::TEAM_ID, $key, 1, $now);
        } finally {
            $db->createCommand('SET FOREIGN_KEY_CHECKS=1')->execute();
        }

        $this->assertTrue(ExpiringContractMorale::alreadyApplied(self::TEAM_ID, $key));
        $this->assertFalse(
            ExpiringContractMorale::alreadyApplied(self::TEAM_ID, ExpiringContractMorale::weekKey($now + 7 * 86400)),
            'The next week is due again.'
        );
    }

    private function contract(int $seasonEnd, string $status = Contract::STATUS_ACTIVE): Contract
    {
        $contract = new Contract();
        $contract->status = $status;
        $contract->season_end = $seasonEnd;

        return $contract;
    }

    private function cleanup(): void
    {
        Yii::$app->db->createCommand()->delete('{{%training_log}}', [
            'team_id' => self::TEAM_ID,
            'stat'    => ExpiringContractMorale::LOG_STAT,
        ])->execute();
    }
}
