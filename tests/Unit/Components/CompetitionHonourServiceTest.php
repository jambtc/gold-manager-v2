<?php
declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\CompetitionHonourService as Service;
use app\models\{Competition, CompetitionHonour, CupTie, CupTournament, Fixture, StandingArchive, Team};
use Codeception\Test\Unit;
use Yii;

final class CompetitionHonourServiceTest extends Unit
{
    private function league(): array
    {
        $competition = new Competition(['name' => '_hof_' . bin2hex(random_bytes(4)), 'type' => 'league', 'season' => 8,
            'tier' => 3, 'group_number' => 2, 'country_code' => 'IT']);
        $competition->save(false); $teams = []; $fixtures = [];
        for ($i = 0; $i < 3; $i++) {
            $team = new Team(['name' => '_hof_team_' . $i . '_' . bin2hex(random_bytes(4)), 'is_cpu' => 1, 'country_code' => 'IT']);
            $team->save(false); $teams[] = $team;
        }
        foreach ($teams as $i => $home) {
            foreach ($teams as $j => $away) {
                if ($i === $j) { continue; }
                $fixture = new Fixture(['competition_id' => $competition->id, 'home_team_id' => $home->id, 'away_team_id' => $away->id,
                    'season' => 8, 'match_date' => time() - 1000, 'status' => Fixture::STATUS_FINISHED,
                    'home_score' => $i < $j ? 1 : 0, 'away_score' => $i < $j ? 0 : 1]);
                $fixture->save(false); $fixtures[] = $fixture;
            }
            Yii::$app->db->createCommand()->insert(StandingArchive::tableName(), ['standing_id' => 1, 'competition_id' => $competition->id,
                'team_id' => $home->id, 'season' => 8, 'final_position' => $i + 1, 'points' => (2 - $i) * 6,
                'played' => 4, 'won' => (2 - $i) * 2, 'lost' => $i * 2, 'goals_for' => (2 - $i) * 2,
                'goals_against' => $i * 2, 'archived_at' => time()])->execute();
        }
        return [$competition, $teams, $fixtures];
    }

    public function testLeagueRequiresCompleteCalendarAndVerifiedArchive(): void
    {
        $tx = Yii::$app->db->beginTransaction();
        try {
            [$competition, , $fixtures] = $this->league();
            $title = Service::leagueTitle($competition, 8);
            self::assertSame(12, $title['points']); self::assertSame(2, $title['group_number']);
            self::assertNull(Service::leagueTitle($competition, 9));
            $fixtures[0]->status = Fixture::STATUS_PLAYING; $fixtures[0]->save(false);
            self::assertNull(Service::leagueTitle($competition, 8));
            $fixtures[0]->status = Fixture::STATUS_FINISHED; $fixtures[0]->save(false);
            Yii::$app->db->createCommand()->update(StandingArchive::tableName(), ['points' => 99], ['competition_id' => $competition->id, 'final_position' => 1])->execute();
            self::assertNull(Service::leagueTitle($competition, 8));
            $competition->type = 'youth'; self::assertNull(Service::leagueTitle($competition, 8));
        } finally { $tx->rollBack(); }
    }

    public function testSnapshotSurvivesRenamesDeletionAndRetries(): void
    {
        $tx = Yii::$app->db->beginTransaction();
        try {
            [$competition, $teams] = $this->league(); $title = Service::leagueTitle($competition, 8);
            self::assertTrue(Service::record($title));
            $teams[0]->name = 'Renamed'; $teams[0]->save(false);
            Service::record(Service::leagueTitle($competition, 8));
            $record = CompetitionHonour::findOne(['source_kind' => 'league', 'source_id' => $competition->id, 'season' => 8]);
            self::assertSame($title['winner_name'], $record->winner_name);
            self::assertNull($record->manager_name);
            $teams[0]->delete(); $competition->delete(); $record->refresh();
            self::assertNull($record->winner_team_id); self::assertNull($record->competition_id);
            self::assertSame($title['winner_name'], $record->winner_name);
            self::assertSame($title['winner_identity'], (int) $record->winner_identity);
        } finally { $tx->rollBack(); }
    }

    public function testCupRequiresResolvedFinalAndMatchingWinnerIncludingPenalties(): void
    {
        $tx = Yii::$app->db->beginTransaction();
        try {
            [$competition, $teams, $fixtures] = $this->league();
            $competition->type = 'cup'; $competition->save(false);
            $fixture = $fixtures[0]; $fixture->home_score = $fixture->away_score = 2;
            $fixture->home_penalties = 4; $fixture->away_penalties = 3; $fixture->save(false);
            $cup = new CupTournament(['competition_id' => $competition->id, 'scope' => 'champions', 'country_code' => 'XX', 'season' => 8,
                'status' => 'in_progress', 'current_round' => 1, 'total_rounds' => 1, 'winner_team_id' => $teams[0]->id, 'runner_up_team_id' => $teams[1]->id]);
            $cup->save(false);
            $tie = new CupTie(['cup_id' => $cup->id, 'round_no' => 1, 'tie_order' => 1, 'home_team_id' => $teams[0]->id,
                'away_team_id' => $teams[1]->id, 'fixture_id' => $fixture->id, 'winner_team_id' => $teams[0]->id, 'status' => 'completed']);
            $tie->save(false);
            self::assertNull(Service::cupTitle($cup));
            $cup->status = 'completed'; $cup->save(false);
            self::assertSame('2 - 2 (4 - 3 pen.)', Service::cupTitle($cup)['final_result']);
            $cup->winner_team_id = $teams[1]->id; self::assertNull(Service::cupTitle($cup));
            $cup->winner_team_id = $teams[0]->id;
            $fixture->away_penalties = 4; $fixture->save(false); self::assertNull(Service::cupTitle($cup));
            $tie->status = 'bye'; $tie->save(false); self::assertNull(Service::cupTitle($cup));
        } finally { $tx->rollBack(); }
    }

    public function testDryRunDoesNotWriteAndBackfillIsIdempotent(): void
    {
        $tx = Yii::$app->db->beginTransaction();
        try {
            [$competition] = $this->league();
            $before = CompetitionHonour::find()->count();
            self::assertGreaterThan(0, Service::backfill()['eligible']);
            self::assertSame($before, CompetitionHonour::find()->count());
            Service::backfill(false); Service::backfill(false);
            self::assertSame(1, (int) CompetitionHonour::find()->where(['source_kind' => 'league', 'source_id' => $competition->id])->count());
        } finally { $tx->rollBack(); }
    }
}
