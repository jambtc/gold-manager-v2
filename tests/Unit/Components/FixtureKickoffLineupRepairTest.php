<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\FixtureLiveDataService;
use app\components\FixtureViewHelper;
use app\components\PitchZoneHelper;
use app\models\Competition;
use app\models\Fixture;
use app\models\Formation;
use app\models\FormationSlot;
use app\models\MatchEvent;
use app\models\MatchState;
use app\models\Player;
use app\models\Team;
use Yii;

/**
 * #138: old finished fixtures whose saved lineup lost starters showed a replay with 4 players.
 * The kickoff XI is completed from player_stat (who played and did not come on), display only.
 */
final class FixtureKickoffLineupRepairTest extends \Codeception\Test\Unit
{
    private array $teamIds = [];
    private ?int $competitionId = null;
    private ?int $fixtureId = null;

    protected function _after(): void
    {
        if ($this->fixtureId !== null) {
            Yii::$app->db->createCommand()->delete('{{%player_stat}}', ['fixture_id' => $this->fixtureId])->execute();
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

    public function testShortSnapshotIsCompletedWithTheStartersWhoPlayed(): void
    {
        $s = $this->scenario();

        $payload = FixtureLiveDataService::getFormationsPayload($this->fixtureId);
        $home = $payload['home']['players'];
        $ids = array_column($home, 'player_id');
        sort($ids);
        $expected = [$s['df1'], $s['mf'], $s['gk'], $s['df2'], $s['fw']];
        sort($expected);
        $this->assertSame($expected, $ids, 'the five who started, not the substitute');
        $zones = array_column($home, 'zone', 'player_id');
        $this->assertSame(PitchZoneHelper::DISPLAY_GK_ZONE, $zones[$s['gk']], 'the keeper goes in goal');
        $this->assertCount(count($home), array_unique(array_column($home, 'zone')), 'one player per zone');
        $byId = array_column($home, null, 'player_id');
        $this->assertTrue($byId[$s['mf']]['subbed_off']);

        $slots = FixtureViewHelper::loadFormationSlots($s['team'], $s['formation'], $this->fixtureId, 'home');
        $slotIds = array_column($slots, 'player_id');
        sort($slotIds);
        $this->assertSame($expected, $slotIds);
        $this->assertSame($s['gk'], $slots[PitchZoneHelper::DISPLAY_GK_ZONE]['player_id']);
    }

    public function testFullSnapshotIsLeftAsItIs(): void
    {
        $s = $this->scenario();
        $this->assertSame([], FixtureViewHelper::missingKickoffStarters(
            $this->fixtureId, $s['team'], 'home', Formation::findOne($s['formation']),
            range(1, 11), []
        ));
    }

    /** @return array{team:int, formation:int, gk:int, df1:int, df2:int, mf:int, sub:int, fw:int} */
    private function scenario(): array
    {
        $competition = new Competition([
            'name' => '_test_kickoff_repair_', 'type' => 'league', 'season' => 1,
            'tier' => Competition::TIER_C, 'group_number' => 1, 'country_code' => 'IT',
        ]);
        $this->assertTrue($competition->save(false));
        $this->competitionId = (int) $competition->id;
        $home = $this->createTeam('_test_kickoff_repair_home_');
        $away = $this->createTeam('_test_kickoff_repair_away_');

        $gk = $this->createPlayer($home, 'GK');
        $df1 = $this->createPlayer($home, 'DF');
        $df2 = $this->createPlayer($home, 'DF');
        $mf = $this->createPlayer($home, 'MF');
        $sub = $this->createPlayer($home, 'MF');
        $fw = $this->createPlayer($home, 'FW');

        // what is left of the saved lineup: one defender, and the substitute in the midfielder's slot
        $formation = new Formation([
            'team_id' => $home->id, 'name' => 'Auto 4-3-3', 'is_active' => 0, 'is_youth' => 0, 'is_snapshot' => 1,
            'tactic' => 'balanced', 'marking' => 'zone', 'offside_trap' => 0, 'effort_level' => 50, 'effort' => 3,
        ]);
        $this->assertTrue($formation->save(false));
        $this->addSlot($formation, 1052, $df1);
        $this->addSlot($formation, 1034, $sub);

        $fixture = new Fixture([
            'competition_id' => $competition->id, 'home_team_id' => $home->id, 'away_team_id' => $away->id,
            'match_date' => time() - 7200, 'status' => Fixture::STATUS_FINISHED, 'language' => 'en-US',
        ]);
        $this->assertTrue($fixture->save(false));
        $this->fixtureId = (int) $fixture->id;
        $state = new MatchState([
            'fixture_id' => $fixture->id, 'phase' => 'FINISHED', 'current_minute' => 90,
            'home_score' => 0, 'away_score' => 0, 'home_formation_id' => $formation->id,
        ]);
        $this->assertTrue($state->save(false));
        $event = new MatchEvent([
            'fixture_id' => $fixture->id, 'minute' => 60, 'type' => 'substitution', 'team_side' => 'home',
            'detail' => json_encode(['out' => (int) $mf->id, 'in' => (int) $sub->id]),
        ]);
        $this->assertTrue($event->save(false));
        foreach ([[$gk, 90], [$df1, 90], [$df2, 90], [$fw, 90], [$mf, 60], [$sub, 30]] as [$player, $minutes]) {
            Yii::$app->db->createCommand()->insert('{{%player_stat}}', [
                'fixture_id' => $fixture->id, 'player_id' => $player->id, 'team_id' => $home->id,
                'minutes_played' => $minutes, 'created_at' => time(),
            ])->execute();
        }
        return [
            'team' => (int) $home->id, 'formation' => (int) $formation->id, 'gk' => (int) $gk->id, 'df1' => (int) $df1->id,
            'df2' => (int) $df2->id, 'mf' => (int) $mf->id, 'sub' => (int) $sub->id, 'fw' => (int) $fw->id,
        ];
    }

    private function createTeam(string $name): Team
    {
        $team = new Team(['name' => $name, 'is_cpu' => 1, 'budget' => 0, 'academy_budget' => 0, 'country_code' => 'IT']);
        $this->assertTrue($team->save(false));
        $this->teamIds[] = (int) $team->id;
        return $team;
    }

    private function createPlayer(Team $team, string $position): Player
    {
        $player = new Player([
            'team_id' => $team->id, 'name' => '_test_kickoff_repair_' . $position, 'position' => $position,
            'is_youth' => 0, 'foot' => 'R', 'age' => 24, 'number' => 1,
            'general_skill' => 50, 'skill_cn' => 50, 'skill_df' => 50, 'skill_rg' => 50,
        ]);
        $this->assertTrue($player->save(false));
        return $player;
    }

    private function addSlot(Formation $formation, int $zone, Player $player): void
    {
        $slot = new FormationSlot(['formation_id' => $formation->id, 'zone' => $zone, 'player_id' => $player->id]);
        $this->assertTrue($slot->save(false));
    }
}
