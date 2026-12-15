<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\ReputationService;
use app\models\ClubRivalry;
use app\models\Fixture;
use app\models\ManagerReputation;
use app\models\ManagerRivalry;
use Yii;

final class ReputationServiceTest extends \Codeception\Test\Unit
{
    private const USER_A = 99761;
    private const USER_B = 99762;
    private const TEAM_A = 99761;
    private const TEAM_B = 99762;
    private const LEAGUE = 99761;
    private const FRIENDLY = 99762;
    private const YOUTH = 99763;
    private const FIXTURE_IDS = [99761, 99762, 99763, 99764, 99765, 99766];

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        $db = Yii::$app->db;

        foreach ([[self::USER_A, '_test_rivalry_a_'], [self::USER_B, '_test_rivalry_b_']] as [$id, $username]) {
            $db->createCommand()->insert('{{%user}}', [
                'id' => $id,
                'username' => $username,
                'password_hash' => 'x',
                'auth_key' => 'k' . $id,
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();
        }

        foreach ([[self::TEAM_A, self::USER_A, '_test_rivalry_team_a_'], [self::TEAM_B, self::USER_B, '_test_rivalry_team_b_']] as [$id, $userId, $name]) {
            $db->createCommand()->insert('{{%team}}', [
                'id' => $id,
                'user_id' => $userId,
                'is_cpu' => 0,
                'name' => $name,
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();
        }

        foreach ([[self::LEAGUE, 'league'], [self::FRIENDLY, 'friendly'], [self::YOUTH, 'youth']] as [$id, $type]) {
            $db->createCommand()->insert('{{%competition}}', [
                'id' => $id,
                'name' => '_test_' . $type . '_',
                'season' => 1,
                'type' => $type,
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();
        }

        // League: A wins 2-0, then draws 1-1 away. Rivalry score = 24 + 4 goals + 3 draw = 31.
        $this->insertFixture(99761, self::LEAGUE, self::TEAM_A, self::TEAM_B, 2, 0, $now - 600);
        $this->insertFixture(99762, self::LEAGUE, self::TEAM_B, self::TEAM_A, 1, 1, $now - 300);

        // These results must never affect senior club/manager rivalry or reputation.
        $this->insertFixture(99763, self::FRIENDLY, self::TEAM_A, self::TEAM_B, 0, 9, $now - 200);
        $this->insertFixture(99764, self::FRIENDLY, self::TEAM_B, self::TEAM_A, 8, 0, $now - 150);
        $this->insertFixture(99765, self::YOUTH, self::TEAM_A, self::TEAM_B, 0, 7, $now - 100);
        $this->insertFixture(99766, self::YOUTH, self::TEAM_B, self::TEAM_A, 6, 0, $now - 50);
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    public function testLeagueReturnCreatesClubAndManagerRivalryOnlyFromLeague(): void
    {
        $fixture = Fixture::findOne(99762);
        verify(ReputationService::syncAfterFixture($fixture, false))->true();

        $club = ClubRivalry::findBetween(self::TEAM_A, self::TEAM_B);
        verify($club)->notNull();
        verify((int) $club->matches_played)->equals(2);
        verify((int) $club->team_a_wins)->equals(1);
        verify((int) $club->team_b_wins)->equals(0);
        verify((int) $club->draws)->equals(1);
        verify((int) $club->goals_total)->equals(4);
        verify((int) $club->score)->equals(31);

        $manager = ManagerRivalry::findOne(['user_a_id' => self::USER_A, 'user_b_id' => self::USER_B]);
        verify($manager)->notNull();
        verify((int) $manager->matches_played)->equals(2);
        verify((int) $manager->score)->equals(31);
    }

    public function testReputationUsesLeagueFormOnly(): void
    {
        ReputationService::syncAfterFixture(Fixture::findOne(99762), false);

        $reputationA = ManagerReputation::findOne(['user_id' => self::USER_A]);
        verify($reputationA)->notNull();
        verify((int) $reputationA->wins)->equals(1);
        verify((int) $reputationA->draws)->equals(1);
        verify((int) $reputationA->losses)->equals(0);
        verify((int) $reputationA->clean_sheets)->equals(1);

        $reputationB = ManagerReputation::findOne(['user_id' => self::USER_B]);
        verify($reputationB)->notNull();
        verify((int) $reputationB->wins)->equals(0);
        verify((int) $reputationB->draws)->equals(1);
        verify((int) $reputationB->losses)->equals(1);
    }

    public function testNonLeagueFixtureDoesNotRefreshRivalry(): void
    {
        verify(ReputationService::syncAfterFixture(Fixture::findOne(99763), false))->false();
        verify(ClubRivalry::findBetween(self::TEAM_A, self::TEAM_B))->null();
        verify(ManagerReputation::findOne(['user_id' => self::USER_A]))->null();
    }

    private function insertFixture(
        int $id,
        int $competitionId,
        int $homeTeamId,
        int $awayTeamId,
        int $homeScore,
        int $awayScore,
        int $matchDate
    ): void {
        Yii::$app->db->createCommand()->insert('{{%fixture}}', [
            'id' => $id,
            'competition_id' => $competitionId,
            'home_team_id' => $homeTeamId,
            'away_team_id' => $awayTeamId,
            'season' => 1,
            'match_date' => $matchDate,
            'status' => Fixture::STATUS_FINISHED,
            'home_score' => $homeScore,
            'away_score' => $awayScore,
            'created_at' => $matchDate,
            'updated_at' => $matchDate,
        ])->execute();
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%news_item}}', ['user_id' => [self::USER_A, self::USER_B]])->execute();
        $db->createCommand()->delete('{{%manager_reputation}}', ['user_id' => [self::USER_A, self::USER_B]])->execute();
        $db->createCommand()->delete('{{%manager_rivalry}}', [
            'user_a_id' => self::USER_A,
            'user_b_id' => self::USER_B,
        ])->execute();
        $db->createCommand()->delete('{{%club_rivalry}}', [
            'team_a_id' => self::TEAM_A,
            'team_b_id' => self::TEAM_B,
        ])->execute();
        $db->createCommand()->delete('{{%fixture}}', ['id' => self::FIXTURE_IDS])->execute();
        $db->createCommand()->delete('{{%competition}}', ['id' => [self::LEAGUE, self::FRIENDLY, self::YOUTH]])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => [self::TEAM_A, self::TEAM_B]])->execute();
        $db->createCommand()->delete('{{%user}}', ['id' => [self::USER_A, self::USER_B]])->execute();
    }
}
