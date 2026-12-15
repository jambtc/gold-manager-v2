<?php

declare(strict_types=1);

namespace app\tests\Unit\Controllers;

use app\components\FormationAvailabilityService;
use app\components\FormationAutoHelper;
use app\components\PitchZoneHelper;
use app\controllers\FormationController;
use app\models\Formation;
use app\models\FormationSlot;
use app\models\ManMarking;
use app\models\Team;
use app\models\User;
use Yii;

/**
 * Regression test: dropping a player back onto a display cell must not
 * delete an unrelated slot whose raw "current" zone (row*10+lane encoding)
 * numerically matches the target display-cell number but actually renders
 * in a different cell. This caused the central defender to silently vanish
 * when a midfielder was moved away from and back to the center spot.
 */
final class FormationSaveSlotTest extends \Codeception\Test\Unit
{
    private const USER_ID = 99961;
    private const TEAM_ID = 99961;
    private const FORMATION_ID = 99961;
    private const MOVING_PLAYER_ID = 999611; // MF moving back to its original cell
    private const OTHER_PLAYER_ID = 999612;  // DF that must not be deleted
    private const COMPETITION_ID = 99961;
    private const FIXTURE_ID = 99961;

    // MF-center "current" zone (row6,lane2) -> display cell 32.
    private const MOVING_PLAYER_TARGET_DISPLAY_ZONE = 32;

    // DF-center "current" zone: raw value 32, which collides numerically with
    // the display cell above but actually maps to display cell 53.
    private const OTHER_PLAYER_RAW_ZONE = 32;

    // Cell the moving player currently sits in (already saved via drag&drop,
    // stored-display encoding 1001-1063).
    private const MOVING_PLAYER_CURRENT_ZONE = 1046;

    protected function _before(): void
    {
        $this->cleanup();

        $now = time();
        $db = Yii::$app->db;

        $db->createCommand()->insert('{{%user}}', [
            'id' => self::USER_ID,
            'username' => '_test_fmt_save_slot_',
            'password_hash' => 'x',
            'auth_key' => 'test-auth-key',
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();

        $db->createCommand()->insert('{{%team}}', [
            'id' => self::TEAM_ID,
            'user_id' => self::USER_ID,
            'name' => '_test_fmt_save_slot_',
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();

        $db->createCommand()->insert('{{%formation}}', [
            'id' => self::FORMATION_ID,
            'team_id' => self::TEAM_ID,
            'name' => '_test_fmt_save_slot_',
            'is_active' => 1,
            'is_youth' => 0,
            'tactic' => 'defensive',
            'marking' => 'man',
            'offside_trap' => 0,
            'trained_tactic' => 'pressing',
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();

        $db->createCommand()->insert('{{%competition}}', [
            'id' => self::COMPETITION_ID,
            'name' => '_test_fmt_save_slot_',
            'season' => 1,
            'type' => 'friendly',
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();
        $db->createCommand()->insert('{{%fixture}}', [
            'id' => self::FIXTURE_ID,
            'competition_id' => self::COMPETITION_ID,
            'home_team_id' => self::TEAM_ID,
            'away_team_id' => self::TEAM_ID,
            'season' => 1,
            'match_date' => $now + 3600,
            'status' => 0,
            'home_score' => 0,
            'away_score' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();

        foreach (
            [
            [self::MOVING_PLAYER_ID, 'MF'],
            [self::OTHER_PLAYER_ID, 'DF'],
            ] as [$id, $pos]
        ) {
            $db->createCommand()->insert('{{%player}}', [
                'id' => $id,
                'team_id' => self::TEAM_ID,
                'name' => "Test Player $id",
                'number' => null,
                'position' => $pos,
                'is_youth' => 0,
                'general_skill' => 50,
                'skill_tr' => 50, 'skill_tc' => 50, 'skill_cr' => 50,
                'skill_pa' => 50, 'skill_rg' => 50, 'skill_cn' => 50,
                'skill_df' => 50, 'skill_po' => 50,
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();
        }

        $db->createCommand()->insert('{{%formation_slot}}', [
            'formation_id' => self::FORMATION_ID,
            'zone' => self::MOVING_PLAYER_CURRENT_ZONE,
            'player_id' => self::MOVING_PLAYER_ID,
        ])->execute();

        $db->createCommand()->insert('{{%formation_slot}}', [
            'formation_id' => self::FORMATION_ID,
            'zone' => self::OTHER_PLAYER_RAW_ZONE,
            'player_id' => self::OTHER_PLAYER_ID,
        ])->execute();
    }

    protected function _after(): void
    {
        Yii::$app->user->logout();
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $this->cleanup();
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $this->assertSame('gold_manager_test', $db->createCommand('SELECT DATABASE()')->queryScalar());
        $db->createCommand()->delete('{{%man_marking}}', [
            'or',
            ['marker_id' => [self::MOVING_PLAYER_ID, self::OTHER_PLAYER_ID]],
            ['marked_id' => [self::MOVING_PLAYER_ID, self::OTHER_PLAYER_ID]],
        ])->execute();
        $db->createCommand()->delete('{{%daily_objective_progress}}', ['user_id' => self::USER_ID])->execute();
        $db->createCommand()->delete('{{%fixture}}', ['id' => self::FIXTURE_ID])->execute();
        $db->createCommand()->delete('{{%formation_slot}}', ['formation_id' => self::FORMATION_ID])->execute();
        $db->createCommand()->delete('{{%formation}}', ['id' => self::FORMATION_ID])->execute();
        $db->createCommand()->delete('{{%competition}}', ['id' => self::COMPETITION_ID])->execute();
        $db->createCommand()->delete('{{%player}}', ['team_id' => self::TEAM_ID])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => self::TEAM_ID])->execute();
        $db->createCommand()->delete('{{%user}}', ['id' => self::USER_ID])->execute();
    }

    public function testMovingPlayerBackDoesNotDeleteUnrelatedSlotWithCollidingRawZone(): void
    {
        // Sanity check: the other player's raw zone numerically equals the
        // target display cell, but resolves to a *different* display cell.
        verify(PitchZoneHelper::toLegacyDisplayZone(self::OTHER_PLAYER_RAW_ZONE))
            ->notEquals(self::MOVING_PLAYER_TARGET_DISPLAY_ZONE);

        $user = User::findIdentity(self::USER_ID);
        verify($user)->notNull();
        Yii::$app->user->login($user);

        Yii::$app->request->setBodyParams([
            'formation_id' => (string) self::FORMATION_ID,
            'zone' => (string) self::MOVING_PLAYER_TARGET_DISPLAY_ZONE,
            'player_id' => (string) self::MOVING_PLAYER_ID,
        ]);

        $controller = new FormationController('formation', Yii::$app);
        $response = $controller->actionSaveSlot();

        verify($response->data['success'] ?? false)->true();

        $otherSlot = FormationSlot::find()
            ->where(['formation_id' => self::FORMATION_ID, 'player_id' => self::OTHER_PLAYER_ID])
            ->one();
        verify($otherSlot)->notNull();
        verify((int) $otherSlot->zone)->equals(self::OTHER_PLAYER_RAW_ZONE);

        $movingSlot = FormationSlot::find()
            ->where(['formation_id' => self::FORMATION_ID, 'player_id' => self::MOVING_PLAYER_ID])
            ->one();
        verify($movingSlot)->notNull();
        verify((int) $movingSlot->zone)
            ->equals(PitchZoneHelper::encodeStoredDisplayZone(self::MOVING_PLAYER_TARGET_DISPLAY_ZONE));
    }

    public function testSaveSettingsPersistsSelectedEffortLevel(): void
    {
        $user = User::findIdentity(self::USER_ID);
        verify($user)->notNull();
        Yii::$app->user->login($user);

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $controller = new FormationController('formation', Yii::$app);
        foreach ([25, 50] as $effortLevel) {
            Yii::$app->request->setBodyParams([
                'formation_id' => (string) self::FORMATION_ID,
                'module' => '4-3-3',
                'tactic' => 'balanced',
                'marking' => 'zone',
                'offside_trap' => '0',
                'trained_tactic' => 'pressing',
                'effort_level' => (string) $effortLevel,
            ]);

            $response = $controller->actionSaveSettings();

            verify($response->data['success'] ?? false)->true();
            $formation = Formation::findOne(self::FORMATION_ID);
            verify($formation)->notNull();
            verify((int) $formation->effort_level)->equals($effortLevel);
        }
    }

    public function testRemovingPlayerFromPitchRemovesStaleMarkings(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->batchInsert('{{%man_marking}}', [
            'fixture_id', 'team_id', 'marker_id', 'marked_id', 'created_at',
        ], [
            [9996101, self::TEAM_ID, self::MOVING_PLAYER_ID, 9996991, time()],
            [9996102, 9996992, 9996993, self::MOVING_PLAYER_ID, time()],
        ])->execute();

        $user = User::findIdentity(self::USER_ID);
        verify($user)->notNull();
        Yii::$app->user->login($user);

        Yii::$app->request->setBodyParams([
            'formation_id' => (string) self::FORMATION_ID,
            'zone' => '46',
            'player_id' => '',
        ]);

        $controller = new FormationController('formation', Yii::$app);
        $response = $controller->actionSaveSlot();

        verify($response->data['success'] ?? false)->true();
        verify(ManMarking::find()
            ->where(['or',
                ['marker_id' => self::MOVING_PLAYER_ID],
                ['marked_id' => self::MOVING_PLAYER_ID],
            ])
            ->count())->equals('0');
    }

    public function testUnavailablePlayerIsRemovedFromFormationRolesAndMarkings(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->update('{{%player}}', [
            'injury_weeks' => 4,
            'injury_type' => 'medio',
        ], ['id' => self::MOVING_PLAYER_ID])->execute();
        $db->createCommand()->update('{{%formation}}', [
            'captain_player_id' => self::MOVING_PLAYER_ID,
        ], ['id' => self::FORMATION_ID])->execute();
        $db->createCommand()->batchInsert('{{%man_marking}}', [
            'fixture_id', 'team_id', 'marker_id', 'marked_id', 'created_at',
        ], [
            [9996101, self::TEAM_ID, self::MOVING_PLAYER_ID, 9996991, time()],
            [9996102, 9996992, 9996993, self::MOVING_PLAYER_ID, time()],
        ])->execute();

        $formation = Formation::findOne(self::FORMATION_ID);
        verify($formation)->notNull();
        $removed = FormationAvailabilityService::pruneUnavailablePlayers($formation);

        $this->assertContains(self::MOVING_PLAYER_ID, $removed);
        verify(FormationSlot::findOne([
            'formation_id' => self::FORMATION_ID,
            'player_id' => self::MOVING_PLAYER_ID,
        ]))->null();
        verify(FormationSlot::findOne([
            'formation_id' => self::FORMATION_ID,
            'player_id' => self::OTHER_PLAYER_ID,
        ]))->notNull();
        verify(ManMarking::find()
            ->where(['or',
                ['marker_id' => self::MOVING_PLAYER_ID],
                ['marked_id' => self::MOVING_PLAYER_ID],
            ])
            ->count())->equals('0');

        $formation->refresh();
        verify($formation->captain_player_id)->null();
    }

    public function testOpponentRecommendationPreservesUserTacticalSettings(): void
    {
        $user = User::findIdentity(self::USER_ID);
        verify($user)->notNull();
        Yii::$app->user->login($user);

        $_SERVER['REQUEST_METHOD'] = 'POST';
        Yii::$app->request->setBodyParams([
            'fixture_id' => (string) self::FIXTURE_ID,
            'module' => '4-3-3',
            'tactic' => 'offensive',
        ]);

        $controller = new FormationController('formation', Yii::$app);
        $response = $controller->actionApplyFromOpponent();

        verify($response->data['success'] ?? false)->true();

        $formation = Formation::findOne(self::FORMATION_ID);
        verify($formation)->notNull();
        verify((int) $formation->offside_trap)->equals(0);
        verify((string) $formation->marking)->equals('man');
        verify((string) $formation->trained_tactic)->equals('pressing');
        verify((string) $formation->tactic)->equals('offensive');
    }

    /**
     * The "save settings" button was removed, so applying an auto/opponent lineup is now
     * the way a manager changes tactic — it must tick the daily "Adjust a tactic"
     * objective, which previously only the manual save did.
     */
    public function testApplyFromOpponentTicksTheDailyTacticObjective(): void
    {
        $user = User::findIdentity(self::USER_ID);
        verify($user)->notNull();
        Yii::$app->user->login($user);

        $_SERVER['REQUEST_METHOD'] = 'POST';
        Yii::$app->request->setBodyParams([
            'fixture_id' => (string) self::FIXTURE_ID,
            'module' => '4-3-3',
            'tactic' => 'offensive',
        ]);

        $controller = new FormationController('formation', Yii::$app);
        $response = $controller->actionApplyFromOpponent();
        verify($response->data['success'] ?? false)->true();

        $progress = \app\models\DailyObjectiveProgress::findOne([
            'user_id' => self::USER_ID,
            'date' => date('Y-m-d'),
        ]);
        verify($progress)->notNull();
        verify(in_array('tactic_set', $progress->getCompleted(), true))->true();
    }

    private function prepareAutoLineupRequest(): void
    {
        $now = time();
        // Together with the existing DF/MF, this supplies a complete senior 4-4-2.
        foreach (['GK', 'DF', 'DF', 'DF', 'MF', 'MF', 'MF', 'FW', 'FW'] as $index => $position) {
            Yii::$app->db->createCommand()->insert('{{%player}}', [
                'id' => 999620 + $index, 'team_id' => self::TEAM_ID,
                'name' => "Auto test $position $index", 'number' => null, 'position' => $position,
                'is_youth' => 0, 'general_skill' => 50,
                'skill_tr' => 50, 'skill_tc' => 50, 'skill_cr' => 50,
                'skill_pa' => 50, 'skill_rg' => 50, 'skill_cn' => 50,
                'skill_df' => 50, 'skill_po' => 50, 'created_at' => $now, 'updated_at' => $now,
            ])->execute();
        }
        $user = User::findIdentity(self::USER_ID);
        $this->assertNotNull($user);
        Yii::$app->user->login($user);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        Yii::$app->request->setBodyParams(['formation_id' => self::FORMATION_ID]);
    }

    public function testAutoBestReturnsAllTopScoringRowsWithoutWritingFormation(): void
    {
        $this->prepareAutoLineupRequest();
        $formation = Formation::findOne(self::FORMATION_ID);
        $team = Team::findOne(self::TEAM_ID);
        $this->assertNotNull($formation);
        $this->assertNotNull($team);
        $before = $formation->getAttributes();
        $slotsBefore = FormationSlot::find()->where(['formation_id' => self::FORMATION_ID])->orderBy('id')->asArray()->all();
        $response = (new FormationController('formation', Yii::$app))->actionAutoBest();
        $this->assertTrue($response->data['success'] ?? false);

        $best = (new FormationAutoHelper())->findBestFormation($team);
        $top = FormationAutoHelper::topDisplayScoreResults($best['ranking']);
        $this->assertNotEmpty($top);
        $this->assertSame((int) round((float) $best['score']), $response->data['score']);
        $this->assertCount(count($top), $response->data['ranking']);
        foreach ($top as $index => $item) {
            $row = $response->data['ranking'][$index];
            $this->assertSame($item['module'], $row['module']);
            $this->assertSame($item['tactic'], $row['tactic']);
            foreach (['GK' => 'goalkeeper', 'DF' => 'defence', 'MF' => 'midfield', 'FW' => 'attack'] as $department => $field) {
                $this->assertSame((int) round((float) ($item['strength']['dept'][$department] ?? 0)), $row[$field]);
            }
        }
        $formation->refresh();
        $this->assertSame($before, $formation->getAttributes());
        $this->assertSame($slotsBefore, FormationSlot::find()->where(['formation_id' => self::FORMATION_ID])->orderBy('id')->asArray()->all());
    }

    public function testAutoAssignPersistsCompleteLineupAndPreservesEffort(): void
    {
        $this->prepareAutoLineupRequest();
        Formation::updateAll(['effort_level' => 25], ['id' => self::FORMATION_ID]);
        Yii::$app->request->setBodyParams([
            'formation_id' => self::FORMATION_ID, 'module' => '4-4-2',
            'tactic' => 'balanced', 'marking' => 'man', 'offside_trap' => 0, 'trained_tactic' => 'pressing',
        ]);
        $response = (new FormationController('formation', Yii::$app))->actionAutoAssign();
        $this->assertTrue($response->data['success'] ?? false);
        $this->assertSame(11, $response->data['assigned']);
        $formation = Formation::findOne(self::FORMATION_ID);
        $this->assertNotNull($formation);
        $this->assertSame(25, (int) $formation->effort_level);
        $this->assertSame('man', $formation->marking);
        $this->assertSame(0, (int) $formation->offside_trap);
        $this->assertSame('pressing', $formation->trained_tactic);
        $this->assertSame('balanced', $formation->tactic);
        $slots = FormationSlot::find()->with('player')->where(['formation_id' => self::FORMATION_ID])->all();
        $this->assertCount(11, $slots);
        $this->assertCount(11, array_unique(array_map(static fn(FormationSlot $slot): int => (int) $slot->player_id, $slots)));
        $zones = [];
        foreach ($slots as $slot) {
            $this->assertNotNull($slot->player);
            $this->assertSame(self::TEAM_ID, (int) $slot->player->team_id);
            $this->assertSame(0, (int) $slot->player->is_youth);
            $zone = PitchZoneHelper::toLegacyDisplayZone((int) $slot->zone);
            $this->assertGreaterThanOrEqual(1, $zone);
            $this->assertLessThanOrEqual(64, $zone);
            $this->assertSame($slot->player->position === 'GK', $zone === 64);
            $zones[] = $zone;
        }
        $this->assertCount(11, array_unique($zones));
    }

    public function testAutoEndpointsRejectAnotherTeamsFormationWithoutWrites(): void
    {
        $this->prepareAutoLineupRequest();
        $transaction = Yii::$app->db->beginTransaction();
        try {
            $timestamps = ['created_at' => time(), 'updated_at' => time()];
            Yii::$app->db->createCommand()->insert('{{%team}}', $timestamps + ['id' => 99962, 'name' => 'Foreign auto test'])->execute();
            Yii::$app->db->createCommand()->insert('{{%formation}}', $timestamps + [
                'id' => 99962, 'team_id' => 99962, 'name' => 'Foreign auto test', 'is_active' => 1, 'is_youth' => 0,
            ])->execute();
            $foreign = Formation::findOne(99962);
            $this->assertNotNull($foreign);
            $before = $foreign->getAttributes();
            Yii::$app->request->setBodyParams(['formation_id' => 99962, 'module' => '4-4-2']);
            $controller = new FormationController('formation', Yii::$app);
            $this->assertFalse($controller->actionAutoBest()->data['success'] ?? true);
            $this->assertFalse($controller->actionAutoAssign()->data['success'] ?? true);
            $foreign->refresh();
            $this->assertSame($before, $foreign->getAttributes());
            $this->assertSame(0, (int) FormationSlot::find()->where(['formation_id' => 99962])->count());
        } finally {
            $transaction->rollBack();
        }
    }
}
