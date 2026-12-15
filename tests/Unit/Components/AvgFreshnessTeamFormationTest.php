<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\FixtureLiveDataService;
use Yii;

/**
 * SIP-0217 Fase C (§8) — FixtureLiveDataService::avgFreshnessForTeamFormation() resolves the
 * team's active formation and averages the freshness of the ON-PITCH players only (bench
 * excluded), using the same query extracted from avgFreshnessForSide().
 */
final class AvgFreshnessTeamFormationTest extends \Codeception\Test\Unit
{
    private const TEAM = 990601;
    private const FORM = 990602;
    private const P1 = 990611; // on-pitch, freshness 60
    private const P2 = 990612; // on-pitch, freshness 80
    private const P3 = 990613; // bench, freshness 10 (must be excluded)

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        $db = Yii::$app->db;

        $db->createCommand()->insert('{{%team}}', [
            'id' => self::TEAM, 'name' => '_fresh_team', 'created_at' => $now, 'updated_at' => $now,
        ])->execute();

        $db->createCommand()->insert('{{%formation}}', [
            'id' => self::FORM, 'team_id' => self::TEAM, 'is_active' => 1, 'is_youth' => 0,
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();

        foreach ([[self::P1, 60], [self::P2, 80], [self::P3, 10]] as [$pid, $fresh]) {
            $db->createCommand()->insert('{{%player}}', [
                'id' => $pid, 'team_id' => self::TEAM, 'name' => '_fresh_' . $pid, 'number' => null, 'position' => 'MF',
                'freshness' => $fresh, 'general_skill' => 60, 'age' => 25,
                'created_at' => $now, 'updated_at' => $now,
            ])->execute();
        }

        // zones 21 & 31 are on-pitch; zone 100 is bench (off-pitch).
        foreach ([[21, self::P1], [31, self::P2], [100, self::P3]] as [$zone, $pid]) {
            $db->createCommand()->insert('{{%formation_slot}}', [
                'formation_id' => self::FORM, 'zone' => $zone, 'player_id' => $pid,
            ])->execute();
        }
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    public function testAveragesOnPitchOnly(): void
    {
        // (60 + 80) / 2 = 70; the bench player (10) is excluded.
        $this->assertSame(70, FixtureLiveDataService::avgFreshnessForTeamFormation(self::TEAM));
    }

    public function testNullWhenNoActiveFormation(): void
    {
        $this->assertNull(FixtureLiveDataService::avgFreshnessForTeamFormation(88888888));
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%formation_slot}}', ['formation_id' => self::FORM])->execute();
        $db->createCommand()->delete('{{%formation}}', ['id' => self::FORM])->execute();
        $db->createCommand()->delete('{{%player}}', ['id' => [self::P1, self::P2, self::P3]])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => self::TEAM])->execute();
    }
}
