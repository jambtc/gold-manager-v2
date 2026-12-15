<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\{FormationAutoHelper, FormationPresetService, PitchZoneHelper};
use app\models\{Formation, FormationPreset, FormationSlot, ManMarking, Player};
use Yii;
use yii\db\Transaction;
use yii\web\{BadRequestHttpException, ConflictHttpException, NotFoundHttpException};

final class FormationPresetServiceTest extends \Codeception\Test\Unit
{
    private const ID = 99785;
    private ?Transaction $_transaction = null;
    private FormationPresetService $_service;
    private array $_settings = ['tactic' => 'offensive', 'marking' => 'man', 'offside_trap' => 0, 'trained_tactic' => 'pressing', 'effort_level' => 75];
    protected function _before(): void
    {
        $db = Yii::$app->db;
        $this->assertSame('gold_manager_test', $db->createCommand('SELECT DATABASE()')->queryScalar());
        $this->_transaction = $db->beginTransaction();
        $this->_service = new FormationPresetService();
        $time = ['created_at' => time(), 'updated_at' => time()];
        $db->createCommand()->insert('team', $time + ['id' => self::ID, 'name' => '_sip285_test'])->execute();
        foreach ([self::ID, self::ID + 1] as $id) {
            $db->createCommand()->insert('formation', $time + ['id' => $id, 'team_id' => self::ID, 'name' => 'Auto 4-4-2',
                'is_active' => $id === self::ID ? 1 : 0, 'is_snapshot' => $id === self::ID ? 0 : 1])->execute();
        }
        $db->createCommand()->insert('player', $time + ['id' => self::ID * 10 + 12, 'team_id' => self::ID,
            'name' => 'Bench', 'number' => null, 'position' => 'MF', 'is_youth' => 0])->execute();
        foreach (FormationAutoHelper::moduleLayout('4-4-2') as $index => $entry) {
            $id = self::ID * 10 + $index + 1;
            $db->createCommand()->insert('player', $time + ['id' => $id, 'team_id' => self::ID, 'name' => 'Player ' . $index,
                'position' => $entry['role'], 'number' => $index + 1, 'is_youth' => 0, 'condition' => 90, 'general_skill' => 50])->execute();
            foreach ([self::ID, self::ID + 1] as $formation) {
                $db->createCommand()->insert('formation_slot', ['formation_id' => $formation, 'player_id' => $id,
                    'zone' => $entry['zone'] === 64 ? 64 : PitchZoneHelper::encodeStoredDisplayZone($entry['zone'])])->execute();
            }
        }
        Formation::updateAll(['captain_player_id' => self::ID * 10 + 1, 'penalty_player_id' => self::ID * 10 + 10], ['id' => [self::ID, self::ID + 1]]);
    }
    protected function _after(): void
    {
        if ($this->_transaction?->isActive) {
            $this->_transaction->rollBack();
        }
    }
    private function state(): array
    {
        return [Formation::findOne(self::ID)->attributes, FormationSlot::find()->where(['formation_id' => self::ID])->orderBy('id')->asArray()->all()];
    }
    public function testThreeSlotsLoadSettingsRolesAndPreserveSnapshots(): void
    {
        $snapshot = Formation::findOne(self::ID + 1)->attributes;
        $snapshotSlots = FormationSlot::find()->where(['formation_id' => self::ID + 1])->asArray()->all();
        for ($slot = 1; $slot <= 3; $slot++) {
            $this->assertTrue($this->_service->mutate(self::ID, $slot, 0, 'save', 'Slot ' . $slot, $this->_settings)['success']);
        }
        $this->assertCount(3, $this->_service->listing(self::ID));
        Formation::updateAll(['tactic' => 'balanced', 'marking' => 'zone', 'effort_level' => 50, 'captain_player_id' => null], ['id' => self::ID]);
        FormationSlot::deleteAll(['formation_id' => self::ID]);
        $this->assertTrue($this->_service->preview(self::ID, 1)['valid']);
        $result = $this->_service->mutate(self::ID, 1, 1, 'load');
        $this->assertTrue($result['success']);
        $formation = Formation::findOne(self::ID);
        $this->assertSame('offensive', $formation->tactic);
        $this->assertSame('man', $formation->marking);
        $this->assertEquals(75, $formation->effort_level);
        $this->assertEquals(self::ID * 10 + 1, $formation->captain_player_id);
        $this->assertCount(11, FormationSlot::find()->where(['formation_id' => self::ID])->all());
        $this->assertNotNull($result['strength']);
        $this->assertSame($snapshot, Formation::findOne(self::ID + 1)->attributes);
        $this->assertSame($snapshotSlots, FormationSlot::find()->where(['formation_id' => self::ID + 1])->asArray()->all());
    }
    public function testClearKeepsVersionAndNeverChangesActiveFormation(): void
    {
        $this->_service->mutate(self::ID, 1, 0, 'save', 'First', $this->_settings);
        $state = $this->state();
        $this->_service->mutate(self::ID, 1, 1, 'rename', 'Renamed');
        $this->_service->mutate(self::ID, 1, 2, 'clear');
        $this->assertSame($state, $this->state());
        $slot = $this->_service->listing(self::ID)[0];
        $this->assertFalse($slot['occupied']);
        $this->assertSame(3, $slot['version']);
        $this->expectException(ConflictHttpException::class);
        $this->_service->mutate(self::ID, 1, 0, 'save', 'Stale', $this->_settings);
    }
    public function testUnavailableAfterPreviewRejectsWholeLoad(): void
    {
        $this->_service->mutate(self::ID, 1, 0, 'save', 'First', $this->_settings);
        $this->assertTrue($this->_service->preview(self::ID, 1)['valid']);
        Player::updateAll(['injury_weeks' => 2], ['id' => self::ID * 10 + 1]);
        $state = $this->state();
        $result = $this->_service->mutate(self::ID, 1, 1, 'load');
        $this->assertFalse($result['success']);
        $this->assertSame($state, $this->state());
        $this->assertCount(1, array_filter($result['preview']['players'], static fn($p) => $p['problem'] !== null));
    }
    public function testMissingTransferredAndYouthPlayersAreNotReplaced(): void
    {
        $this->_service->mutate(self::ID, 1, 0, 'save', 'First', $this->_settings);
        $preset = FormationPreset::findOne(['team_id' => self::ID, 'slot_index' => 1]);
        $data = $preset->data();
        $oldId = $data['slots'][0]['player_id'];
        $data['slots'][0]['player_id'] = 2147483647;
        foreach ($data['roles'] as $key => $id) {
            if ($id === $oldId) {
                $data['roles'][$key] = null;
            }
        }
        $preset->payload = json_encode($data);
        $this->assertTrue($preset->save());
        $state = $this->state();
        $this->assertFalse($this->_service->preview(self::ID, 1)['valid']);
        $this->assertFalse($this->_service->mutate(self::ID, 1, 1, 'load')['success']);
        $this->assertSame($state, $this->state());
        Player::updateAll(['is_youth' => 1], ['id' => self::ID * 10 + 2]);
        $this->assertCount(2, array_filter($this->_service->preview(self::ID, 1)['players'], static fn($p) => $p['problem'] !== null));
    }
    public function testInvalidNameRollsBackSettings(): void
    {
        $state = $this->state();
        try {
            $this->_service->mutate(self::ID, 1, 0, 'save', '<script>', $this->_settings);
            $this->fail('Invalid name accepted');
        } catch (BadRequestHttpException) {
            $this->assertSame($state, $this->state());
            $this->assertCount(0, FormationPreset::find()->where(['team_id' => self::ID])->all());
        }
    }
    public function testRolesCannotReferenceBenchAndBadSettingsRejected(): void
    {
        Formation::updateAll(['penalty_player_id' => self::ID * 10 + 12], ['id' => self::ID]);
        $this->expectException(BadRequestHttpException::class);
        $this->_service->mutate(self::ID, 1, 0, 'save', 'Invalid role', $this->_settings);
    }
    public function testStoredPayloadRejectsDuplicateZonesPlayersAndUnknownSettings(): void
    {
        $this->_service->mutate(self::ID, 1, 0, 'save', 'First', $this->_settings);
        $preset = FormationPreset::findOne(['team_id' => self::ID, 'slot_index' => 1]);
        $data = $preset->data();
        foreach (['zone', 'player_id', 'settings'] as $kind) {
            $bad = $data;
            if ($kind === 'settings') {
                $bad['settings']['effort_level'] = 101;
            } else {
                $bad['slots'][1][$kind] = $bad['slots'][0][$kind];
            }
            $preset->payload = json_encode($bad);
            $this->assertFalse($preset->validate());
        }
    }
    public function testOtherTeamPreviewIsNotFound(): void
    {
        $this->_service->mutate(self::ID, 1, 0, 'save', 'First', $this->_settings);
        $this->expectException(NotFoundHttpException::class);
        $this->_service->preview(self::ID + 1, 1);
    }
    public function testInvalidSlotRejected(): void
    {
        $this->expectException(BadRequestHttpException::class);
        $this->_service->mutate(self::ID, 4, 0, 'save', 'Fourth', $this->_settings);
    }
    public function testScheduledPruningPreservesLiveMarkings(): void
    {
        $db = Yii::$app->db;
        $time = ['created_at' => time(), 'updated_at' => time()];
        $db->createCommand()->insert('competition', $time + ['id' => self::ID, 'name' => 'Preset test', 'season' => 1, 'type' => 'friendly'])->execute();
        foreach ([0, 1] as $status) {
            $db->createCommand()->insert('fixture', $time + ['id' => self::ID + $status, 'competition_id' => self::ID,
                'home_team_id' => self::ID, 'away_team_id' => self::ID, 'season' => 1, 'match_date' => time() + 3600, 'status' => $status])->execute();
            $db->createCommand()->insert('man_marking', ['fixture_id' => self::ID + $status, 'team_id' => self::ID,
                'marker_id' => self::ID * 10 + 1, 'marked_id' => self::ID * 10 + 2, 'created_at' => time()])->execute();
        }
        FormationSlot::deleteAll(['formation_id' => self::ID, 'player_id' => self::ID * 10 + 1]);
        $this->assertSame(1, ManMarking::pruneForFormation(self::ID, self::ID, true));
        $this->assertSame(1, (int) ManMarking::find()->where(['fixture_id' => self::ID + 1])->count());
    }
    public function testInjuryCanBeArchivedButSuspensionBlocksLoading(): void
    {
        Player::updateAll(['injury_weeks' => 1], ['id' => self::ID * 10 + 1]);
        $this->assertTrue($this->_service->mutate(self::ID, 1, 0, 'save', 'Future', $this->_settings)['success']);
        $this->assertFalse($this->_service->preview(self::ID, 1)['valid']);
        Player::updateAll(['injury_weeks' => 0, 'suspended_matches' => 1], ['id' => self::ID * 10 + 1]);
        $state = $this->state();
        $this->assertFalse($this->_service->mutate(self::ID, 1, 1, 'load')['success']);
        $this->assertSame($state, $this->state());
    }
    public function testTransferAndDeletionPreserveReadableIdentityAndRejectLoad(): void
    {
        $this->_service->mutate(self::ID, 1, 0, 'save', 'First', $this->_settings);
        $time = ['created_at' => time(), 'updated_at' => time()];
        Yii::$app->db->createCommand()->insert('team', $time + ['id' => self::ID + 1, 'name' => 'Other team'])->execute();
        Player::updateAll(['team_id' => self::ID + 1], ['id' => self::ID * 10 + 2]);
        Player::deleteAll(['id' => self::ID * 10 + 3]);
        $state = $this->state();
        $preview = $this->_service->preview(self::ID, 1);
        $this->assertFalse($preview['valid']);
        $issues = array_values(array_filter($preview['players'], static fn($p) => $p['problem'] !== null));
        $this->assertCount(2, $issues);
        $this->assertNotEmpty($issues[0]['name']);
        $this->assertNotEmpty($issues[1]['name']);
        $this->assertFalse($this->_service->mutate(self::ID, 1, 1, 'load')['success']);
        $this->assertSame($state, $this->state());
    }
    public function testGeometrySurvivesDeletedCustomModule(): void
    {
        $formation = Formation::findOne(self::ID);
        $layout = \app\models\FormationModule::layoutFromFormation($formation);
        $module = new \app\models\FormationModule(['team_id' => self::ID, 'name' => 'Personal', 'layout' => $layout, 'version' => 1]);
        $this->assertTrue($module->save());
        Formation::updateAll(['custom_module_id' => $module->id], ['id' => self::ID]);
        $this->_service->mutate(self::ID, 1, 0, 'save', 'First', $this->_settings);
        $zones = FormationSlot::find()->select('zone')->where(['formation_id' => self::ID])->orderBy('zone')->column();
        $module->delete();
        FormationSlot::deleteAll(['formation_id' => self::ID]);
        $this->assertTrue($this->_service->mutate(self::ID, 1, 1, 'load')['success']);
        $this->assertSame($zones, FormationSlot::find()->select('zone')->where(['formation_id' => self::ID])->orderBy('zone')->column());
        $this->assertNull(Formation::findOne(self::ID)->custom_module_id);
    }
    public function testSettingsRejectUnknownKeysAndWrongTypes(): void
    {
        foreach (['tactic' => 'invalid', 'marking' => 'invalid', 'offside_trap' => '1', 'effort_level' => 99, 'trained_tactic' => 'invalid'] as $key => $value) {
            $settings = $this->_settings;
            $settings[$key] = $value;
            $state = $this->state();
            try {
                $this->_service->mutate(self::ID, 1, 0, 'save', 'Bad', $settings);
                $this->fail('Invalid settings accepted');
            } catch (BadRequestHttpException) {
                $this->assertSame($state, $this->state());
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        FormationPreset::settings($this->_settings + ['is_active' => 1]);
    }
    public function testDatabaseRejectsFourthSlot(): void
    {
        $this->expectException(\yii\db\IntegrityException::class);
        Yii::$app->db->createCommand()->insert('formation_preset', ['team_id' => self::ID, 'slot_index' => 4,
            'version' => 1, 'created_at' => time(), 'updated_at' => time()])->execute();
    }
}
