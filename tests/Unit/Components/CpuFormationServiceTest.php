<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\CpuFormationService;
use app\components\FormationAutoHelper;
use app\components\PitchZoneHelper;
use app\models\Formation;
use app\models\FormationSlot;
use app\models\Team;
use Codeception\Test\Unit;
use Yii;

final class CpuFormationServiceTest extends Unit
{
    private const TEAM_ID = 99956;
    private const FORMATION_ID = 99956;

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        $db = Yii::$app->db;

        $db->createCommand()->insert('{{%team}}', [
            'id' => self::TEAM_ID,
            'name' => '_test_cpu_smart_formation_',
            'is_cpu' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();
        $db->createCommand()->insert('{{%formation}}', [
            'id' => self::FORMATION_ID,
            'team_id' => self::TEAM_ID,
            'name' => 'Auto 4-4-2',
            'is_active' => 1,
            'is_youth' => 0,
            'tactic' => 'balanced',
            'marking' => 'zone',
            'offside_trap' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();
        $positions = ['GK', 'DF', 'DF', 'DF', 'DF', 'DF', 'MF', 'MF', 'MF', 'MF', 'MF', 'MF', 'MF', 'WG', 'WG', 'FW', 'FW', 'FW'];
        foreach ($positions as $index => $position) {
            $skill = 55 + ($index % 8);
            $db->createCommand()->insert('{{%player}}', [
                'id' => 999560 + $index + 1,
                'team_id' => self::TEAM_ID,
                'name' => sprintf('CPU %s %d', $position, $index),
                'number' => null,
                'position' => $position,
                'is_youth' => 0,
                'general_skill' => $skill,
                'skill_tr' => $skill,
                'skill_tc' => $skill,
                'skill_cr' => $skill,
                'skill_pa' => $skill,
                'skill_rg' => $skill,
                'skill_cn' => $skill,
                'skill_df' => $skill,
                'skill_po' => $skill,
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();
        }
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    public function testCpuSmartRefreshCreatesCompleteCanonicalFormation(): void
    {
        $team = Team::findOne(self::TEAM_ID);
        $this->assertNotNull($team);

        $result = (new CpuFormationService())->ensureTeamReady($team);
        $formation = Formation::findOne(self::FORMATION_ID);
        $slots = FormationSlot::find()->where(['formation_id' => self::FORMATION_ID])->all();

        $this->assertSame(11, $result['assigned']);
        $this->assertContains($result['module'], FormationAutoHelper::moduleOptions());
        $this->assertSame('Auto ' . $result['module'], $formation->name);
        $this->assertCount(11, $slots);
        $this->assertCount(11, array_unique(array_map(
            static fn(FormationSlot $slot): int => (int) $slot->zone,
            $slots
        )));
        $this->assertCount(1, array_filter(
            $slots,
            static fn(FormationSlot $slot): bool => (int) $slot->zone === PitchZoneHelper::DISPLAY_GK_ZONE
        ));
        foreach ($slots as $slot) {
            $zone = (int) $slot->zone;
            $this->assertTrue(
                $zone === PitchZoneHelper::DISPLAY_GK_ZONE || PitchZoneHelper::isStoredDisplayZone($zone),
                'CPU slot must use canonical stored-display encoding'
            );
        }
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%formation_slot}}', ['formation_id' => self::FORMATION_ID])->execute();
        $db->createCommand()->delete('{{%formation}}', ['id' => self::FORMATION_ID])->execute();
        $db->createCommand()->delete('{{%staff}}', ['team_id' => self::TEAM_ID])->execute();
        $db->createCommand()->delete('{{%player}}', ['team_id' => self::TEAM_ID])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => self::TEAM_ID])->execute();
    }
}
