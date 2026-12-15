<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\FriendlyChallengeService;
use Yii;

/**
 * SIP-0138 — Friendly Match Slot Queue
 *
 * Tests the slot conflict detection and free-slot search logic.
 * Uses real DB records in an isolated test competition (id=99998).
 */
final class FriendlySlotServiceTest extends \Codeception\Test\Unit
{
    private const TEST_COMP_ID  = 99998;
    private const TEAM_A        = 99901;
    private const TEAM_B        = 99902;
    private const TEAM_C        = 99903;
    private const BASE_TS       = 1_800_000_000; // far-future fixed timestamp

    protected function _before(): void
    {
        $db = Yii::$app->db;

        // Clean slate
        $db->createCommand()->delete('{{%fixture}}', ['competition_id' => self::TEST_COMP_ID])->execute();
        $db->createCommand()->delete('{{%competition}}', ['id' => self::TEST_COMP_ID])->execute();
        foreach ([self::TEAM_A, self::TEAM_B, self::TEAM_C] as $teamId) {
            $db->createCommand()->delete('{{%team}}', ['id' => $teamId])->execute();
            $db->createCommand()->insert('{{%team}}', [
                'id'             => $teamId,
                'name'           => '_test_team_' . $teamId,
                'budget'         => 0,
                'academy_budget' => 0,
                'is_cpu'         => 1,
                'country_code'   => 'IT',
                'created_at'     => self::BASE_TS,
                'updated_at'     => self::BASE_TS,
            ])->execute();
        }

        // Minimal friendly competition
        $db->createCommand()->insert('{{%competition}}', [
            'id'           => self::TEST_COMP_ID,
            'name'         => '_test_friendly_',
            'type'         => 'friendly',
            'season'       => 1,
            'tier'         => 'C',
            'group_number' => 0,
            'created_at'   => self::BASE_TS,
            'updated_at'   => self::BASE_TS,
        ])->execute();
    }

    protected function _after(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%fixture}}', ['competition_id' => self::TEST_COMP_ID])->execute();
        $db->createCommand()->delete('{{%competition}}', ['id' => self::TEST_COMP_ID])->execute();
        foreach ([self::TEAM_A, self::TEAM_B, self::TEAM_C] as $teamId) {
            $db->createCommand()->delete('{{%team}}', ['id' => $teamId])->execute();
        }
    }

    // ── Env helpers ────────────────────────────────────────────────────────────

    public function testFriendlySlotSearchLimitDefault(): void
    {
        putenv('GM_FRIENDLY_SLOT_SEARCH_LIMIT');
        verify(FriendlyChallengeService::friendlySlotSearchLimit())->equals(20);
    }

    public function testFriendlySlotSearchLimitCustom(): void
    {
        putenv('GM_FRIENDLY_SLOT_SEARCH_LIMIT=5');
        verify(FriendlyChallengeService::friendlySlotSearchLimit())->equals(5);
        putenv('GM_FRIENDLY_SLOT_SEARCH_LIMIT');
    }

    public function testFriendlySlotSearchLimitFloorAt1(): void
    {
        putenv('GM_FRIENDLY_SLOT_SEARCH_LIMIT=0');
        verify(FriendlyChallengeService::friendlySlotSearchLimit())->equals(1);
        putenv('GM_FRIENDLY_SLOT_SEARCH_LIMIT');
    }

    public function testFriendlySlotSearchLimitCapAt100(): void
    {
        putenv('GM_FRIENDLY_SLOT_SEARCH_LIMIT=999');
        verify(FriendlyChallengeService::friendlySlotSearchLimit())->equals(100);
        putenv('GM_FRIENDLY_SLOT_SEARCH_LIMIT');
    }

    // ── hasFriendlySlotConflict ────────────────────────────────────────────────

    public function testNoConflictWhenSlotEmpty(): void
    {
        verify(FriendlyChallengeService::hasFriendlySlotConflict(self::TEAM_A, self::BASE_TS))->false();
    }

    public function testConflictDetectedWhenFixtureInSlot(): void
    {
        $this->insertFixture(self::TEAM_A, self::TEAM_B, self::BASE_TS, 0);

        verify(FriendlyChallengeService::hasFriendlySlotConflict(self::TEAM_A, self::BASE_TS))->true();
        verify(FriendlyChallengeService::hasFriendlySlotConflict(self::TEAM_B, self::BASE_TS))->true();
        // Team C is not involved
        verify(FriendlyChallengeService::hasFriendlySlotConflict(self::TEAM_C, self::BASE_TS))->false();
    }

    public function testConflictIgnoresFinishedFixtures(): void
    {
        $this->insertFixture(self::TEAM_A, self::TEAM_B, self::BASE_TS, 2); // STATUS_FINISHED

        verify(FriendlyChallengeService::hasFriendlySlotConflict(self::TEAM_A, self::BASE_TS))->false();
    }

    public function testConflictDetectedOnSameDayNotNextDay(): void
    {
        // Fixture at BASE_TS — any timestamp on the same calendar day conflicts
        $this->insertFixture(self::TEAM_A, self::TEAM_B, self::BASE_TS, 0);

        // Same timestamp — conflict
        verify(FriendlyChallengeService::hasFriendlySlotConflict(self::TEAM_A, self::BASE_TS))->true();
        // Different hour but same day — still conflict
        verify(FriendlyChallengeService::hasFriendlySlotConflict(self::TEAM_A, self::BASE_TS + 3600))->true();
        // Next calendar day — no conflict
        verify(FriendlyChallengeService::hasFriendlySlotConflict(self::TEAM_A, self::BASE_TS + 86400))->false();
    }

    public function testExcludeFixtureIdWorks(): void
    {
        $fixtureId = $this->insertFixture(self::TEAM_A, self::TEAM_B, self::BASE_TS, 0);

        // Without exclusion: conflict
        verify(FriendlyChallengeService::hasFriendlySlotConflict(self::TEAM_A, self::BASE_TS))->true();
        // With exclusion: no conflict
        verify(FriendlyChallengeService::hasFriendlySlotConflict(self::TEAM_A, self::BASE_TS, $fixtureId))->false();
    }

    // ── findFreeSlot ───────────────────────────────────────────────────────────

    public function testFindFreeSlotReturnsStartWhenNothingBooked(): void
    {
        $result = FriendlyChallengeService::findFreeSlot(self::TEAM_A, self::TEAM_B, self::BASE_TS);
        verify($result)->equals(self::BASE_TS);
    }

    public function testFindFreeSlotAdvancesToNextDay(): void
    {
        // Team A already booked on the day of BASE_TS
        $this->insertFixture(self::TEAM_A, self::TEAM_C, self::BASE_TS, 0);

        $result = FriendlyChallengeService::findFreeSlot(self::TEAM_A, self::TEAM_B, self::BASE_TS);
        verify($result)->equals(self::BASE_TS + 86400);
    }

    public function testFindFreeSlotSkipsMultipleDays(): void
    {
        // Fill 3 consecutive days for Team A
        $this->insertFixture(self::TEAM_A, self::TEAM_C, self::BASE_TS, 0);
        $this->insertFixture(self::TEAM_A, self::TEAM_C, self::BASE_TS + 86400, 0);
        $this->insertFixture(self::TEAM_A, self::TEAM_C, self::BASE_TS + 2 * 86400, 0);

        $result = FriendlyChallengeService::findFreeSlot(self::TEAM_A, self::TEAM_B, self::BASE_TS);
        verify($result)->equals(self::BASE_TS + 3 * 86400);
    }

    public function testFindFreeSlotConsidersBothTeams(): void
    {
        // Team A free on BASE_TS day, but Team B is booked that day
        $this->insertFixture(self::TEAM_B, self::TEAM_C, self::BASE_TS, 0);

        $result = FriendlyChallengeService::findFreeSlot(self::TEAM_A, self::TEAM_B, self::BASE_TS);
        verify($result)->equals(self::BASE_TS + 86400);
    }

    public function testFindFreeSlotReturnsNullWhenLimitReached(): void
    {
        putenv('GM_FRIENDLY_SLOT_SEARCH_LIMIT=3');

        // Fill 3 consecutive days for Team A (= search limit)
        $this->insertFixture(self::TEAM_A, self::TEAM_C, self::BASE_TS, 0);
        $this->insertFixture(self::TEAM_A, self::TEAM_C, self::BASE_TS + 86400, 0);
        $this->insertFixture(self::TEAM_A, self::TEAM_C, self::BASE_TS + 2 * 86400, 0);

        $result = FriendlyChallengeService::findFreeSlot(self::TEAM_A, self::TEAM_B, self::BASE_TS);
        verify($result)->null();

        putenv('GM_FRIENDLY_SLOT_SEARCH_LIMIT');
    }

    // ── helpers ────────────────────────────────────────────────────────────────

    private function insertFixture(int $home, int $away, int $matchDate, int $status): int
    {
        Yii::$app->db->createCommand()->insert('{{%fixture}}', [
            'competition_id' => self::TEST_COMP_ID,
            'home_team_id'   => $home,
            'away_team_id'   => $away,
            'season'         => 1,
            'match_date'     => $matchDate,
            'status'         => $status,
            'home_score'     => 0,
            'away_score'     => 0,
            'created_at'     => $matchDate,
            'updated_at'     => $matchDate,
        ])->execute();

        return (int) Yii::$app->db->getLastInsertID();
    }
}
