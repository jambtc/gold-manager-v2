<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\YouthAcademyService;
use app\models\Player;
use Yii;

/**
 * SIP-0233 — ensureRosterFloor() guarantees a fieldable youth squad: >= YOUTH_ROSTER_FLOOR
 * players with at least one per role (GK, DF, MF, WG, FW), generating only what's missing.
 */
final class YouthRosterFloorTest extends \Codeception\Test\Unit
{
    private const TEAM = 990801;

    protected function _before(): void
    {
        $this->cleanup();
        Yii::$app->db->createCommand()->insert('{{%team}}', [
            'id' => self::TEAM, 'name' => '_yfloor', 'created_at' => time(), 'updated_at' => time(),
        ])->execute();
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    /** @return array<string,int> role => count */
    private function roleCounts(): array
    {
        $have = ['GK' => 0, 'DF' => 0, 'MF' => 0, 'WG' => 0, 'FW' => 0];
        foreach (Player::find()->where(['team_id' => self::TEAM, 'is_youth' => 1])->all() as $p) {
            $pos = strtoupper((string) $p->position);
            if (isset($have[$pos])) {
                $have[$pos]++;
            }
        }
        return $have;
    }

    public function testEmptySquadGetsFloorWithEveryRole(): void
    {
        $created = YouthAcademyService::ensureRosterFloor(self::TEAM);
        $this->assertGreaterThanOrEqual(YouthAcademyService::YOUTH_ROSTER_FLOOR, $created);

        $counts = $this->roleCounts();
        $this->assertGreaterThanOrEqual(YouthAcademyService::YOUTH_ROSTER_FLOOR, array_sum($counts));
        foreach (['GK', 'DF', 'MF', 'WG', 'FW'] as $role) {
            $this->assertGreaterThanOrEqual(1, $counts[$role], "role $role must be covered");
        }
        $this->assertGreaterThanOrEqual(1, $counts['GK'], 'at least one goalkeeper');
    }

    public function testGoalkeeperGapIsRepairedEvenWhenCountMet(): void
    {
        // 11 outfield youths, zero GK.
        $now = time();
        for ($i = 0; $i < 11; $i++) {
            Yii::$app->db->createCommand()->insert('{{%player}}', [
                'team_id' => self::TEAM, 'is_youth' => 1, 'name' => '_of' . $i, 'number' => null, 'position' => 'DF',
                'created_at' => $now, 'updated_at' => $now,
            ])->execute();
        }
        $this->assertSame(0, $this->roleCounts()['GK']);

        $created = YouthAcademyService::ensureRosterFloor(self::TEAM);
        $this->assertGreaterThanOrEqual(1, $created);
        $this->assertGreaterThanOrEqual(1, $this->roleCounts()['GK'], 'GK gap repaired');
    }

    public function testIdempotentOnceFloorAndCoverageMet(): void
    {
        YouthAcademyService::ensureRosterFloor(self::TEAM);
        $this->assertSame(0, YouthAcademyService::ensureRosterFloor(self::TEAM), 'no re-generation once satisfied');
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%player}}', ['team_id' => self::TEAM])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => self::TEAM])->execute();
    }
}
