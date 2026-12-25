<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\FormationAvailabilityService;
use app\models\Formation;
use app\models\FormationSlot;
use app\models\ManMarking;
use Yii;

final class FormationAvailabilityServiceTest extends \Codeception\Test\Unit
{
    private const TEAM_ID = 99861;
    private const PLAYER_ID = 998611;
    private const OTHER_PLAYER_ID = 998612;
    private const ACTIVE_FORMATION_ID = 99861;
    private const SNAPSHOT_FORMATION_ID = 99862;

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        $db = Yii::$app->db;

        $db->createCommand()->insert('{{%team}}', [
            'id' => self::TEAM_ID, 'name' => '_test_formation_avail_', 'is_cpu' => 1,
            'budget' => 0, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $db->createCommand()->batchInsert('{{%player}}', [
            'id', 'team_id', 'is_youth', 'name', 'position', 'age', 'general_skill', 'number', 'created_at', 'updated_at',
        ], [
            [self::PLAYER_ID, self::TEAM_ID, 0, '_test_formation_avail_p1_', 'MF', 25, 50, null, $now, $now],
            [self::OTHER_PLAYER_ID, self::TEAM_ID, 0, '_test_formation_avail_p2_', 'MF', 25, 50, null, $now, $now],
        ])->execute();
        $db->createCommand()->insert('{{%formation}}', [
            'id' => self::ACTIVE_FORMATION_ID, 'team_id' => self::TEAM_ID,
            'name' => '_test_formation_avail_active_', 'is_active' => 1, 'is_youth' => 0, 'is_snapshot' => 0,
            'captain_player_id' => self::PLAYER_ID, 'penalty_player_id' => self::PLAYER_ID,
            'freekick_player_id' => self::OTHER_PLAYER_ID, 'corner_player_id' => self::PLAYER_ID,
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $db->createCommand()->batchInsert('{{%formation_slot}}', ['formation_id', 'zone', 'player_id'], [
            [self::ACTIVE_FORMATION_ID, 1011, self::PLAYER_ID],
            [self::ACTIVE_FORMATION_ID, 1012, self::OTHER_PLAYER_ID],
        ])->execute();

        // A played fixture's lineup snapshot is history and must survive.
        $db->createCommand()->insert('{{%formation}}', [
            'id' => self::SNAPSHOT_FORMATION_ID, 'team_id' => self::TEAM_ID,
            'name' => '_test_formation_avail_snapshot_', 'is_active' => 0, 'is_youth' => 0, 'is_snapshot' => 1,
            'captain_player_id' => self::PLAYER_ID,
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $db->createCommand()->insert('{{%formation_slot}}', [
            'formation_id' => self::SNAPSHOT_FORMATION_ID, 'zone' => 1011, 'player_id' => self::PLAYER_ID,
        ])->execute();

        $db->createCommand()->batchInsert('{{%man_marking}}', [
            'fixture_id', 'team_id', 'marker_id', 'marked_id', 'created_at',
        ], [
            [9986101, self::TEAM_ID, self::PLAYER_ID, 9986991, $now],
            [9986102, 9986992, 9986993, self::PLAYER_ID, $now],
        ])->execute();
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%man_marking}}', ['or',
            ['marker_id' => self::PLAYER_ID], ['marked_id' => self::PLAYER_ID],
        ])->execute();
        $db->createCommand()->delete('{{%formation_slot}}', [
            'formation_id' => [self::ACTIVE_FORMATION_ID, self::SNAPSHOT_FORMATION_ID],
        ])->execute();
        $db->createCommand()->delete('{{%formation}}', [
            'id' => [self::ACTIVE_FORMATION_ID, self::SNAPSHOT_FORMATION_ID],
        ])->execute();
        $db->createCommand()->delete('{{%player}}', ['id' => [self::PLAYER_ID, self::OTHER_PLAYER_ID]])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => self::TEAM_ID])->execute();
    }

    public function testRemovesSlotRolesAndMarkingButKeepsSnapshot(): void
    {
        $formationIds = FormationAvailabilityService::removePlayerFromFormations(self::PLAYER_ID);

        $this->assertContains(self::ACTIVE_FORMATION_ID, $formationIds);
        $this->assertNotContains(self::SNAPSHOT_FORMATION_ID, $formationIds);

        $this->assertNull(FormationSlot::findOne([
            'formation_id' => self::ACTIVE_FORMATION_ID, 'player_id' => self::PLAYER_ID,
        ]));
        $this->assertNotNull(FormationSlot::findOne([
            'formation_id' => self::ACTIVE_FORMATION_ID, 'player_id' => self::OTHER_PLAYER_ID,
        ]));
        $this->assertNotNull(FormationSlot::findOne([
            'formation_id' => self::SNAPSHOT_FORMATION_ID, 'player_id' => self::PLAYER_ID,
        ]));

        $active = Formation::findOne(self::ACTIVE_FORMATION_ID);
        $this->assertNull($active->captain_player_id);
        $this->assertNull($active->penalty_player_id);
        $this->assertNull($active->corner_player_id);
        $this->assertSame(self::OTHER_PLAYER_ID, (int) $active->freekick_player_id);

        $snapshot = Formation::findOne(self::SNAPSHOT_FORMATION_ID);
        $this->assertSame(self::PLAYER_ID, (int) $snapshot->captain_player_id);

        $this->assertSame(0, (int) ManMarking::find()->where(['or',
            ['marker_id' => self::PLAYER_ID], ['marked_id' => self::PLAYER_ID],
        ])->count());
    }

    public function testEmptyPlayerIdsListIsANoop(): void
    {
        $this->assertSame([], FormationAvailabilityService::removePlayersFromFormations([]));
        $this->assertNotNull(FormationSlot::findOne([
            'formation_id' => self::ACTIVE_FORMATION_ID, 'player_id' => self::PLAYER_ID,
        ]));
    }
}
