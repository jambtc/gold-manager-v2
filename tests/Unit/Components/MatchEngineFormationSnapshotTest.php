<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\MatchEngine;
use app\models\Competition;
use app\models\Fixture;
use app\models\Formation;
use app\models\FormationSlot;
use app\models\MatchEvent;
use app\models\MatchState;
use app\models\Player;
use app\models\Team;
use Yii;

final class MatchEngineFormationSnapshotTest extends \Codeception\Test\Unit
{
    private array $teamIds = [];
    private ?int $competitionId = null;
    private ?int $fixtureId = null;

    protected function _after(): void
    {
        if ($this->fixtureId !== null) {
            MatchEvent::deleteAll(['fixture_id' => $this->fixtureId]);
            MatchState::deleteAll(['fixture_id' => $this->fixtureId]);
        }
        if ($this->teamIds !== []) {
            $formationIds = Formation::find()
                ->select('id')
                ->where(['team_id' => $this->teamIds])
                ->column();
            if ($formationIds !== []) {
                FormationSlot::deleteAll(['formation_id' => $formationIds]);
                Formation::deleteAll(['id' => $formationIds]);
            }
            Player::deleteAll(['team_id' => $this->teamIds]);
        }
        if ($this->fixtureId !== null) {
            Fixture::deleteAll(['id' => $this->fixtureId]);
        }
        if ($this->teamIds !== []) {
            Team::deleteAll(['id' => $this->teamIds]);
        }
        if ($this->competitionId !== null) {
            Competition::deleteAll(['id' => $this->competitionId]);
        }
    }

    public function testPhpEngineCreatesAndReusesImmutableKickoffSnapshots(): void
    {
        $competition = new Competition([
            'name' => '_test_snapshot_youth_',
            'type' => 'youth',
            'season' => 1,
            'tier' => Competition::TIER_C,
            'group_number' => 1,
            'country_code' => 'IT',
        ]);
        $this->assertTrue($competition->save(false));
        $this->competitionId = (int) $competition->id;

        $home = $this->createTeam('_test_snapshot_home_');
        $away = $this->createTeam('_test_snapshot_away_');
        $homeFormation = $this->createFormationWithPlayer($home, true, 1032, 25);
        $this->addInjuredPlayerToFormation($home, $homeFormation, 1031);
        $awayFormation = $this->createFormationWithPlayer($away, true, 1033, 75);

        $fixture = new Fixture([
            'competition_id' => $competition->id,
            'home_team_id' => $home->id,
            'away_team_id' => $away->id,
            'match_date' => time(),
            'status' => Fixture::STATUS_PLAYING,
            'language' => 'en-US',
        ]);
        $this->assertTrue($fixture->save(false));
        $this->fixtureId = (int) $fixture->id;

        $state = new MatchState([
            'fixture_id' => $fixture->id,
            'phase' => MatchState::PHASE_NOT_STARTED,
            'current_minute' => 0,
            'home_score' => 0,
            'away_score' => 0,
            'home_formation_id' => $homeFormation->id,
            'away_formation_id' => $awayFormation->id,
        ]);
        $this->assertTrue($state->save(false));

        $method = new \ReflectionMethod(MatchEngine::class, 'snapshotKickoffFormations');
        $method->setAccessible(true);
        $engine = new MatchEngine();
        $method->invoke($engine, $state);
        $state->refresh();

        $this->assertNotSame((int) $homeFormation->id, (int) $state->home_formation_id);
        $this->assertNotSame((int) $awayFormation->id, (int) $state->away_formation_id);
        $this->assertSame(2, Formation::find()->where([
            'snapshot_fixture_id' => $fixture->id,
            'is_snapshot' => 1,
        ])->count());
        $this->assertSame(1, FormationSlot::find()->where(['formation_id' => $state->home_formation_id])->count());
        $this->assertSame(1, FormationSlot::find()->where(['formation_id' => $state->away_formation_id])->count());
        $this->assertSame(2, FormationSlot::find()->where(['formation_id' => $homeFormation->id])->count());
        $this->assertSame(25, (int) Formation::findOne($state->home_formation_id)->effort_level);
        $this->assertSame(75, (int) Formation::findOne($state->away_formation_id)->effort_level);

        if (MatchState::getTableSchema()->getColumn('home_strength_profile') !== null) {
            $profileMethod = new \ReflectionMethod(MatchEngine::class, 'persistKickoffStrengthProfiles');
            $profileMethod->setAccessible(true);
            $profileMethod->invoke($engine, $state);
            $homeProfile = json_decode((string) $state->home_strength_profile, true, 512, JSON_THROW_ON_ERROR);
            $awayProfile = json_decode((string) $state->away_strength_profile, true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame('2.3.0', $homeProfile['version']);
            $this->assertSame('2.3.0', $awayProfile['version']);
            $this->assertSame(1, $homeProfile['starters']);
            $this->assertSame(1, $awayProfile['starters']);
        }

        $method->invoke($engine, $state);
        $this->assertSame(2, Formation::find()->where([
            'snapshot_fixture_id' => $fixture->id,
            'is_snapshot' => 1,
        ])->count(), 'repeated kickoff snapshot must be idempotent');

        $state->refresh();
        $totalsMethod = new \ReflectionMethod(MatchEngine::class, 'computeTeamTotals');
        $before = $totalsMethod->invoke($engine, $home, $state->homeFormation, $state, 'home');
        $this->assertGreaterThan(0, $before['rg']);
        $this->assertSame(0.9, $before['depth']['cn_mid']);
        $this->assertSame(1.0, $before['depth']['cn_def']);
        $this->assertSame(1.0, $before['depth']['df_def']);
        $playerId = (int) $state->homeFormation->slots[0]->player_id;
        $red = new MatchEvent([
            'fixture_id' => $fixture->id,
            'minute' => 20,
            'type' => 'red_card',
            'team_side' => 'home',
            'player_id' => $playerId,
            'detail' => '{}',
        ]);
        $this->assertTrue($red->save(false));

        $after = $totalsMethod->invoke($engine, $home, $state->homeFormation, $state, 'home');
        $this->assertSame(0, $after['rg']);
        $activeMethod = new \ReflectionMethod(MatchEngine::class, 'getActivePlayer');
        $this->assertNull($activeMethod->invoke($engine, $fixture, $state, 'home', 'MF'));

        $red->type = 'injury';
        $this->assertTrue($red->save(false, ['type']));
        $afterInjury = $totalsMethod->invoke($engine, $home, $state->homeFormation, $state, 'home');
        $this->assertSame(0, $afterInjury['rg']);

        $awayTotals = $totalsMethod->invoke($engine, $away, $state->awayFormation, $state, 'away');
        $resolve = new \ReflectionMethod(MatchEngine::class, 'resolveTick');
        $resolve->invoke($engine, $fixture, $state, $afterInjury, $awayTotals, 21, [], [], $state->homeFormation, $state->awayFormation);
        $phase = MatchEvent::find()->where(['fixture_id' => $fixture->id, 'type' => 'phase_result'])->one();
        $this->assertNotNull($phase);
        $stats = $phase->getDetailArray()['match_stats'];
        $this->assertSame(1, $stats['version']);
        $this->assertContains($stats['midfield_winner'], ['home', 'away']);
        $facts = \app\components\PostMatchAnalysisService::phaseFacts(MatchEvent::find()
            ->where(['fixture_id' => $fixture->id, 'minute' => 21])->asArray()->all());
        $this->assertSame(1, array_sum($facts['midfield']));
        $this->assertSame(1, array_sum($facts['attacks']));
    }

    private function createTeam(string $name): Team
    {
        $team = new Team([
            'name' => $name,
            'is_cpu' => 1,
            'budget' => 0,
            'academy_budget' => 0,
            'country_code' => 'IT',
        ]);
        $this->assertTrue($team->save(false));
        $this->teamIds[] = (int) $team->id;
        return $team;
    }

    private function createFormationWithPlayer(Team $team, bool $youth, int $zone, int $effortLevel): Formation
    {
        $player = new Player([
            'team_id' => $team->id,
            'name' => '_test_snapshot_player_',
            'position' => 'MF',
            'is_youth' => $youth ? 1 : 0,
            'foot' => 'R',
            'age' => 18,
            'general_skill' => 50,
            'skill_cn' => 50,
            'skill_df' => 50,
            'skill_rg' => 50,
        ]);
        $this->assertTrue($player->save(false));

        $formation = new Formation([
            'team_id' => $team->id,
            'name' => '_test_snapshot_formation_',
            'is_active' => 0,
            'is_youth' => $youth ? 1 : 0,
            'is_snapshot' => 0,
            'tactic' => 'balanced',
            'marking' => 'zone',
            'offside_trap' => 0,
            'effort_level' => $effortLevel,
            'trained_tactic' => 'possesso',
            'effort' => 3,
        ]);
        $this->assertTrue($formation->save(false));

        $slot = new FormationSlot([
            'formation_id' => $formation->id,
            'zone' => $zone,
            'player_id' => $player->id,
        ]);
        $this->assertTrue($slot->save(false));
        return $formation;
    }

    private function addInjuredPlayerToFormation(Team $team, Formation $formation, int $zone): void
    {
        $player = new Player([
            'team_id' => $team->id,
            'name' => '_test_snapshot_injured_',
            'position' => 'DF',
            'is_youth' => (int) $formation->is_youth,
            'foot' => 'R',
            'age' => 19,
            'general_skill' => 50,
            'injury_weeks' => 4,
            'injury_type' => 'medio',
        ]);
        $this->assertTrue($player->save(false));

        $slot = new FormationSlot([
            'formation_id' => $formation->id,
            'zone' => $zone,
            'player_id' => $player->id,
        ]);
        $this->assertTrue($slot->save(false));
    }
}
