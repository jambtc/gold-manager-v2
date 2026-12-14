<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\StandingRebuildService;
use app\models\Fixture;
use app\models\Standing;
use Yii;

final class StandingRebuildServiceTest extends \Codeception\Test\Unit
{
    private const COMP_ID = 995252;
    private const HOME_ID = 995253;
    private const AWAY_ID = 995254;

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        $db = Yii::$app->db;
        foreach ([[self::HOME_ID, '_standing_home_'], [self::AWAY_ID, '_standing_away_']] as [$id, $name]) {
            $db->createCommand()->insert('{{%team}}', [
                'id' => $id, 'name' => $name, 'is_cpu' => 1, 'budget' => 0,
                'created_at' => $now, 'updated_at' => $now,
            ])->execute();
        }
        $db->createCommand()->insert('{{%competition}}', [
            'id' => self::COMP_ID, 'name' => '_standing_rebuild_', 'type' => 'league',
            'season' => 2, 'country_code' => 'IT', 'tier' => 3, 'group_number' => 1,
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        foreach ([self::HOME_ID, self::AWAY_ID] as $teamId) {
            $db->createCommand()->insert('{{%standing}}', [
                'competition_id' => self::COMP_ID, 'team_id' => $teamId,
                'points' => 99, 'played' => 32, 'won' => 30, 'drawn' => 0, 'lost' => 2,
                'goals_for' => 100, 'goals_against' => 10, 'clean_sheets' => 20,
                'created_at' => $now, 'updated_at' => $now,
            ])->execute();
        }
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    public function testRebuildUsesOnlyCurrentSeasonFinishedFixtures(): void
    {
        $this->insertFixture(1, Fixture::STATUS_FINISHED, 9, 0);
        $this->insertFixture(2, Fixture::STATUS_FINISHED, 2, 1);
        $this->insertFixture(2, Fixture::STATUS_SCHEDULED, null, null);

        $result = StandingRebuildService::rebuildCurrentSeason(self::COMP_ID);
        $home = Standing::findOne(['competition_id' => self::COMP_ID, 'team_id' => self::HOME_ID]);
        $away = Standing::findOne(['competition_id' => self::COMP_ID, 'team_id' => self::AWAY_ID]);

        $this->assertSame(1, $result['matches']);
        $this->assertSame(2, $result['teams']);
        $this->assertSame(1, (int) $home->played);
        $this->assertSame(3, (int) $home->points);
        $this->assertSame(2, (int) $home->goals_for);
        $this->assertSame(1, (int) $home->goals_against);
        $this->assertSame(1, (int) $home->biggest_win_home);
        $this->assertSame(1, (int) $away->played);
        $this->assertSame(0, (int) $away->points);
    }

    public function testReadOnlyStatisticsUseFinishedResultsAndPenaltyGoalsNotAwardsOrShootouts(): void
    {
        $id = $this->insertFixture(2, Fixture::STATUS_FINISHED, 2, 0);
        $draw = $this->insertFixture(2, Fixture::STATUS_FINISHED, 0, 0);
        $this->insertFixture(2, Fixture::STATUS_PLAYING, 4, 0);
        $this->insertFixture(2, Fixture::STATUS_FINISHED, null, null);
        foreach ([['goal', 'home', ['origin' => 'penalty']], ['goal', 'home', ['reason' => 'penalty']],
            ['penalty_awarded', 'away', []], ['penalty_scored', 'away', []], ['goal', 'away', []]] as [$type, $side, $detail]) {
            $event = new \app\models\MatchEvent(['fixture_id' => $id, 'minute' => 12, 'type' => $type,
                'team_side' => $side, 'detail' => json_encode($detail)]);
            self::assertTrue($event->save(false));
        }
        $before = Standing::findOne(['competition_id' => self::COMP_ID, 'team_id' => self::HOME_ID])->attributes;
        $fixtures = Fixture::find()->where(['competition_id' => self::COMP_ID, 'season' => 2])->all();
        $metrics = StandingRebuildService::summarizeFixtures($fixtures)[self::COMP_ID];
        self::assertSame(2, $metrics[self::HOME_ID]['penalties_for']);
        self::assertSame(2, $metrics[self::AWAY_ID]['penalties_against']);
        self::assertSame(0, $metrics[self::AWAY_ID]['penalties_for']);
        self::assertSame(2, $metrics[self::HOME_ID]['clean_sheets']);
        self::assertSame(1, $metrics[self::AWAY_ID]['clean_sheets']);
        self::assertSame(2, $metrics[self::HOME_ID]['played']);
        self::assertSame($before, Standing::findOne(['competition_id' => self::COMP_ID, 'team_id' => self::HOME_ID])->attributes);
        self::assertSame([], StandingRebuildService::summarizeFixtures([]));
    }

    private function insertFixture(int $season, int $status, ?int $homeScore, ?int $awayScore): int
    {
        $now = time();
        Yii::$app->db->createCommand()->insert('{{%fixture}}', [
            'competition_id' => self::COMP_ID,
            'home_team_id' => self::HOME_ID,
            'away_team_id' => self::AWAY_ID,
            'match_date' => $now + ($season * 100),
            'home_score' => $homeScore,
            'away_score' => $awayScore,
            'status' => $status,
            'season' => $season,
            'language' => 'it-IT',
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();
        return (int) Yii::$app->db->getLastInsertID();
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $fixtureIds = (new \yii\db\Query())->select('id')->from('{{%fixture}}')->where(['competition_id' => self::COMP_ID]);
        $db->createCommand()->delete('{{%match_event}}', ['fixture_id' => $fixtureIds])->execute();
        $db->createCommand()->delete('{{%fixture}}', ['competition_id' => self::COMP_ID])->execute();
        $db->createCommand()->delete('{{%standing}}', ['competition_id' => self::COMP_ID])->execute();
        $db->createCommand()->delete('{{%competition}}', ['id' => self::COMP_ID])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => [self::HOME_ID, self::AWAY_ID]])->execute();
    }
}
