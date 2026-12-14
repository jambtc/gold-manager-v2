<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\FixtureLiveDataService;
use app\models\Competition;
use app\models\Fixture;
use app\models\Formation;
use app\models\FormationSlot;
use app\models\MatchEvent;
use app\models\MatchState;
use app\models\Player;
use app\models\Team;

/**
 * A sent-off player used to vanish entirely from getFormationsPayload()'s player list — the
 * kickoff/roster view (e.g. a replay's starting frame) would then show 10 from the very start,
 * even though all 11 were really on the pitch at kickoff. Fixed to match how substitutions are
 * already handled: the player stays in the list with a flag (red_carded), the pitch renderer is
 * what decides not to draw them — not the payload.
 */
final class FixtureLiveDataServiceRedCardTest extends \Codeception\Test\Unit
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
            $formationIds = Formation::find()->select('id')->where(['team_id' => $this->teamIds])->column();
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

    public function testSentOffPlayerStaysInTheListFlaggedInsteadOfVanishing(): void
    {
        $competition = new Competition([
            'name' => '_test_redcard_payload_', 'type' => 'league', 'season' => 1,
            'tier' => Competition::TIER_C, 'group_number' => 1, 'country_code' => 'IT',
        ]);
        $this->assertTrue($competition->save(false));
        $this->competitionId = (int) $competition->id;

        $home = $this->createTeam('_test_redcard_home_');
        $away = $this->createTeam('_test_redcard_away_');

        $sentOff = $this->createPlayer($home, '_test_redcard_sentoff_', 'DF');
        $clean = $this->createPlayer($home, '_test_redcard_clean_', 'MF');
        $awayPlayer = $this->createPlayer($away, '_test_redcard_away_player_', 'FW');

        $homeFormation = $this->createFormation($home);
        $this->addSlot($homeFormation, 31, $sentOff);
        $this->addSlot($homeFormation, 61, $clean);
        $awayFormation = $this->createFormation($away);
        $this->addSlot($awayFormation, 82, $awayPlayer);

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
            'phase' => 'FIRST_HALF',
            'current_minute' => 50,
            'home_score' => 0,
            'away_score' => 0,
            'home_formation_id' => $homeFormation->id,
            'away_formation_id' => $awayFormation->id,
        ]);
        $this->assertTrue($state->save(false));

        $red = new MatchEvent([
            'fixture_id' => $fixture->id,
            'minute' => 46,
            'type' => 'red_card',
            'team_side' => 'home',
            'player_id' => $sentOff->id,
            'detail' => '{}',
        ]);
        $this->assertTrue($red->save(false));

        $payload = FixtureLiveDataService::getFormationsPayload((int) $fixture->id);
        $this->assertTrue($payload['success']);

        $homePlayers = $payload['home']['players'];
        $this->assertCount(2, $homePlayers, 'the sent-off player must still be in the list, not removed');

        $byId = [];
        foreach ($homePlayers as $p) {
            $byId[$p['player_id']] = $p;
        }
        $this->assertArrayHasKey((int) $sentOff->id, $byId);
        $this->assertTrue($byId[(int) $sentOff->id]['red_carded']);
        $this->assertFalse($byId[(int) $clean->id]['red_carded']);

        // Untouched sides/players default to false, not missing/null.
        $this->assertFalse($payload['away']['players'][0]['red_carded']);
    }

    public function testSentOffSubstituteIsFlaggedNotOmitted(): void
    {
        $competition = new Competition([
            'name' => '_test_redcard_sub_', 'type' => 'league', 'season' => 1,
            'tier' => Competition::TIER_C, 'group_number' => 1, 'country_code' => 'IT',
        ]);
        $this->assertTrue($competition->save(false));
        $this->competitionId = (int) $competition->id;

        $home = $this->createTeam('_test_redcard_sub_home_');
        $away = $this->createTeam('_test_redcard_sub_away_');

        $startedOut = $this->createPlayer($home, '_test_redcard_sub_out_', 'MF');
        $cameOn = $this->createPlayer($home, '_test_redcard_sub_in_', 'MF');
        $awayPlayer = $this->createPlayer($away, '_test_redcard_sub_away_player_', 'FW');

        $homeFormation = $this->createFormation($home);
        $this->addSlot($homeFormation, 61, $startedOut);
        $awayFormation = $this->createFormation($away);
        $this->addSlot($awayFormation, 82, $awayPlayer);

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
            'phase' => 'SECOND_HALF',
            'current_minute' => 80,
            'home_score' => 0,
            'away_score' => 0,
            'home_formation_id' => $homeFormation->id,
            'away_formation_id' => $awayFormation->id,
        ]);
        $this->assertTrue($state->save(false));

        $sub = new MatchEvent([
            'fixture_id' => $fixture->id,
            'minute' => 60,
            'type' => 'substitution',
            'team_side' => 'home',
            'detail' => json_encode(['out' => (int) $startedOut->id, 'in' => (int) $cameOn->id]),
        ]);
        $this->assertTrue($sub->save(false));

        $red = new MatchEvent([
            'fixture_id' => $fixture->id,
            'minute' => 75,
            'type' => 'red_card',
            'team_side' => 'home',
            'player_id' => $cameOn->id,
            'detail' => '{}',
        ]);
        $this->assertTrue($red->save(false));

        $payload = FixtureLiveDataService::getFormationsPayload((int) $fixture->id);
        $homePlayers = $payload['home']['players'];
        $byId = [];
        foreach ($homePlayers as $p) {
            $byId[$p['player_id']] = $p;
        }

        $this->assertArrayHasKey((int) $cameOn->id, $byId, 'the substitute must still appear even after being sent off');
        $this->assertTrue($byId[(int) $cameOn->id]['red_carded']);
    }

    private function createTeam(string $name): Team
    {
        $team = new Team(['name' => $name, 'is_cpu' => 1, 'budget' => 0, 'academy_budget' => 0, 'country_code' => 'IT']);
        $this->assertTrue($team->save(false));
        $this->teamIds[] = (int) $team->id;
        return $team;
    }

    private function createPlayer(Team $team, string $name, string $position): Player
    {
        $player = new Player([
            'team_id' => $team->id, 'name' => $name, 'position' => $position,
            'is_youth' => 0, 'foot' => 'R', 'age' => 24, 'number' => 1,
            'general_skill' => 50, 'skill_cn' => 50, 'skill_df' => 50, 'skill_rg' => 50,
        ]);
        $this->assertTrue($player->save(false));
        return $player;
    }

    private function createFormation(Team $team): Formation
    {
        $formation = new Formation([
            'team_id' => $team->id, 'name' => '_test_redcard_formation_', 'is_active' => 1,
            'is_youth' => 0, 'is_snapshot' => 0, 'tactic' => 'balanced', 'marking' => 'zone',
            'offside_trap' => 0, 'effort_level' => 50, 'effort' => 3,
        ]);
        $this->assertTrue($formation->save(false));
        return $formation;
    }

    private function addSlot(Formation $formation, int $zone, Player $player): void
    {
        $slot = new FormationSlot(['formation_id' => $formation->id, 'zone' => $zone, 'player_id' => $player->id]);
        $this->assertTrue($slot->save(false));
    }
}
