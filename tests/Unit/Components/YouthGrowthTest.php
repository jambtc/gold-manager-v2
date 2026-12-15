<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\YouthAcademyService;
use app\models\Player;
use Yii;

/**
 * SIP-0229: youth growth is faster and follows an age curve (younger grow quicker).
 */
final class YouthGrowthTest extends \Codeception\Test\Unit
{
    private const TEAM_ID = 99781;
    private const PLAYER_ID = 997811;

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        $db = Yii::$app->db;
        $db->createCommand()->insert('{{%team}}', [
            'id' => self::TEAM_ID, 'user_id' => null, 'is_cpu' => 1, 'name' => '_growth_team',
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $db->createCommand()->insert('{{%player}}', [
            'id' => self::PLAYER_ID, 'team_id' => self::TEAM_ID, 'name' => 'Prospect',
            'number' => null, 'position' => 'MF', 'is_youth' => 1, 'age' => 15, 'general_skill' => 40, 'potential' => 90,
            'growth_rate' => 1.2,
            'skill_tr' => 40, 'skill_tc' => 40, 'skill_cr' => 40, 'skill_pa' => 40,
            'skill_rg' => 40, 'skill_cn' => 40, 'skill_df' => 40, 'skill_po' => 40,
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%player}}', ['team_id' => self::TEAM_ID])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => self::TEAM_ID])->execute();
    }

    public function testAgeCurveFavoursTheYoungest(): void
    {
        verify(YouthAcademyService::youthAgeGrowthFactor(18))->equals(1.0);   // pivot: no bonus
        verify(YouthAcademyService::youthAgeGrowthFactor(15))->equals(1.30);  // +3 years × 0.10
        verify(YouthAcademyService::youthAgeGrowthFactor(16))->equals(1.20);
        verify(YouthAcademyService::youthAgeGrowthFactor(20))->equals(1.0);   // never below 1.0
        // Cap: a hypothetical very young age is clamped.
        verify(YouthAcademyService::youthAgeGrowthFactor(12))->equals(1.40);
    }

    public function testYoungProspectGrowsOverTicks(): void
    {
        $start = (int) Player::findOne(self::PLAYER_ID)->general_skill;
        for ($i = 0; $i < 8; $i++) {
            YouthAcademyService::developPlayers();
        }
        $after = (int) Player::findOne(self::PLAYER_ID)->general_skill;

        verify($after)->greaterThan($start); // a 15-year-old with potential headroom must improve
    }

    /**
     * SIP-0294: growth was sped up (GROWTH_MULT 1.05→1.8, GROWTH_RANDOM_MAX 3→5) now that
     * promotion is no longer OVR-gated, so promoted youth become useful faster. Checked via
     * reflection instead of measuring actual growth: developPlayers() rolls random_int(), so
     * asserting on the tuned constants themselves is the only non-flaky way to pin this down.
     */
    public function testGrowthConstantsWereSpedUpSip0294(): void
    {
        $ref = new \ReflectionClass(YouthAcademyService::class);
        verify((float) $ref->getConstant('GROWTH_MULT'))->equals(1.8);
        verify((int) $ref->getConstant('GROWTH_RANDOM_MAX'))->equals(5);
    }

    /**
     * SIP-0294: PROMOTION_MIN_OVR dropped from 50 to 40 — it is now only a UI warning
     * threshold (promotePlayer() no longer enforces it, see YouthPromotionTest).
     */
    public function testPromotionWarningThresholdWasLoweredSip0294(): void
    {
        verify(YouthAcademyService::PROMOTION_MIN_OVR)->equals(40);
    }
}
