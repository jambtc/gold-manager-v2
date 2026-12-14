<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\CupCompetitionService;
use app\models\Competition;
use app\models\CupTie;
use app\models\CupTournament;
use app\models\Fixture;
use app\models\Team;
use Codeception\Test\Unit;
use ReflectionMethod;
use Yii;

final class CupNationalPreliminaryTest extends Unit
{
    private const COUNTRY = 'XP';
    private const SEASON = 997;
    private const COMP_BASE = 997610;
    private const TEAM_BASE = 9976100;

    protected function _after(): void
    {
        $cup = CupTournament::findOne([
            'scope' => CupTournament::SCOPE_NATIONAL,
            'country_code' => self::COUNTRY,
            'season' => self::SEASON,
        ]);
        if ($cup !== null) {
            $competitionId = (int) $cup->competition_id;
            $cup->delete();
            Fixture::deleteAll(['competition_id' => $competitionId]);
            Competition::deleteAll(['id' => $competitionId]);
        }
        Competition::deleteAll(['id' => [self::COMP_BASE + 1, self::COMP_BASE + 2, self::COMP_BASE + 3]]);
        Team::deleteAll(['id' => range(self::TEAM_BASE + 1, self::TEAM_BASE + 6)]);
    }

    public function testSerieBCPlayPreliminaryAndSerieAEnterNextRoundWithoutByes(): void
    {
        $db = Yii::$app->db;
        $now = time();
        $participants = [];
        for ($tier = 1; $tier <= 3; $tier++) {
            $competitionId = self::COMP_BASE + $tier;
            $db->createCommand()->insert('{{%competition}}', [
                'id' => $competitionId,
                'name' => "_national_preliminary_{$tier}",
                'type' => Competition::TYPE_LEAGUE,
                'tier' => $tier,
                'group_number' => 1,
                'season' => self::SEASON,
                'country_code' => self::COUNTRY,
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();
            for ($position = 1; $position <= 2; $position++) {
                $teamId = self::TEAM_BASE + (($tier - 1) * 2) + $position;
                $db->createCommand()->insert('{{%team}}', [
                    'id' => $teamId,
                    'name' => "_national_preliminary_team_{$teamId}",
                    'is_cpu' => 1,
                    'budget' => 0,
                    'academy_budget' => 0,
                    'country_code' => self::COUNTRY,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->execute();
                $participants[] = [
                    'team_id' => $teamId,
                    'source_competition_id' => $competitionId,
                    'qualification_rank' => $position,
                    'tier' => $tier,
                ];
            }
        }

        $create = new ReflectionMethod(CupCompetitionService::class, 'createTournament');
        self::assertTrue($create->invoke(
            null,
            CupTournament::SCOPE_NATIONAL,
            self::COUNTRY,
            self::SEASON,
            $participants
        ));

        $cup = CupTournament::findOne([
            'scope' => CupTournament::SCOPE_NATIONAL,
            'country_code' => self::COUNTRY,
            'season' => self::SEASON,
        ]);
        self::assertNotNull($cup);
        self::assertSame(3, (int) $cup->total_rounds);
        self::assertSame(0, (int) CupTie::find()->where([
            'cup_id' => (int) $cup->id,
            'status' => CupTie::STATUS_BYE,
        ])->count());

        $firstRound = CupTie::find()->with('fixture')->where([
            'cup_id' => (int) $cup->id,
            'round_no' => 1,
        ])->all();
        self::assertCount(2, $firstRound);
        $openingIds = [];
        foreach ($firstRound as $tie) {
            $openingIds[] = (int) $tie->home_team_id;
            $openingIds[] = (int) $tie->away_team_id;
            $tie->fixture->status = Fixture::STATUS_FINISHED;
            $tie->fixture->home_score = 1;
            $tie->fixture->away_score = 0;
            $tie->fixture->save(false, ['status', 'home_score', 'away_score', 'updated_at']);
        }
        sort($openingIds);
        self::assertSame(range(self::TEAM_BASE + 3, self::TEAM_BASE + 6), $openingIds);

        $result = CupCompetitionService::processTournament($cup);
        self::assertSame(2, $result['ties']);
        $cup->refresh();
        self::assertSame(2, (int) $cup->current_round);

        $secondRound = CupTie::find()->where(['cup_id' => (int) $cup->id, 'round_no' => 2])->all();
        self::assertCount(2, $secondRound);
        $secondRoundIds = [];
        foreach ($secondRound as $tie) {
            $secondRoundIds[] = (int) $tie->home_team_id;
            $secondRoundIds[] = (int) $tie->away_team_id;
        }
        self::assertContains(self::TEAM_BASE + 1, $secondRoundIds);
        self::assertContains(self::TEAM_BASE + 2, $secondRoundIds);
    }
}
