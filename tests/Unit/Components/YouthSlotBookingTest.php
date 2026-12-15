<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\FixtureScheduleHelper;
use app\components\YouthLeagueService;
use app\models\Fixture;
use Yii;

/**
 * SIP-0234 — the anti-double-booking guard: once a team has a youth fixture in a day-slot,
 * slotHasEitherTeam() reports any further booking that includes it, so syncFixtures skips it.
 */
final class YouthSlotBookingTest extends \Codeception\Test\Unit
{
    private const COMP = 990701;
    private const T_A = 990711;
    private const T_B = 990712;
    private const T_C = 990713;
    private const FIX = 990720;

    private int $_dayStart;
    private int $_dayEnd;

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        $db = Yii::$app->db;

        $db->createCommand()->insert('{{%competition}}', [
            'id' => self::COMP, 'name' => '_youth_slot', 'season' => 1, 'type' => 'youth',
            'tier' => 3, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        foreach ([self::T_A, self::T_B, self::T_C] as $t) {
            $db->createCommand()->insert('{{%team}}', [
                'id' => $t, 'name' => '_yt' . $t, 'created_at' => $now, 'updated_at' => $now,
            ])->execute();
        }

        // One youth fixture A vs B at the youth kickoff of some day.
        $kickoff = FixtureScheduleHelper::normalizeKickoff($now, true);
        [$this->_dayStart, $this->_dayEnd] = FixtureScheduleHelper::italianDayBounds($kickoff);
        $db->createCommand()->insert('{{%fixture}}', [
            'id' => self::FIX, 'competition_id' => self::COMP,
            'home_team_id' => self::T_A, 'away_team_id' => self::T_B,
            'season' => 1, 'match_date' => $kickoff, 'status' => Fixture::STATUS_SCHEDULED,
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    public function testBookedTeamIsDetected(): void
    {
        // A is already booked that day → a new A-vs-C booking would double-book A.
        $this->assertTrue(
            YouthLeagueService::slotHasEitherTeam(self::COMP, self::T_A, self::T_C, $this->_dayStart, $this->_dayEnd)
        );
        // Same for B (the away side of the existing fixture).
        $this->assertTrue(
            YouthLeagueService::slotHasEitherTeam(self::COMP, self::T_C, self::T_B, $this->_dayStart, $this->_dayEnd)
        );
    }

    public function testFreeTeamsAreAllowed(): void
    {
        // Two teams with no fixture that day → not booked.
        $this->assertFalse(
            YouthLeagueService::slotHasEitherTeam(self::COMP, 88880001, 88880002, $this->_dayStart, $this->_dayEnd)
        );
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%fixture}}', ['id' => self::FIX])->execute();
        $db->createCommand()->delete('{{%competition}}', ['id' => self::COMP])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => [self::T_A, self::T_B, self::T_C]])->execute();
    }
}
