<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\YouthAcademyService;
use app\models\Contract;
use app\models\Player;
use Yii;

/**
 * SIP-0227: youth promotion was originally gated only by OVR (PROMOTION_MIN_OVR), never by age.
 * SIP-0294: the OVR gate was removed — promotion is now always allowed; PROMOTION_MIN_OVR is
 * only a UI "low OVR" warning threshold, no longer enforced server-side.
 */
final class YouthPromotionTest extends \Codeception\Test\Unit
{
    private const TEAM_ID = 99771;
    private const YOUNG_STRONG = 997711; // age 16, OVR >= threshold → promotable
    private const OLD_WEAK = 997712;     // age 30, OVR < threshold → promotable anyway (SIP-0294)

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        $db = Yii::$app->db;
        $db->createCommand()->insert('{{%team}}', [
            'id' => self::TEAM_ID, 'user_id' => null, 'is_cpu' => 1, 'name' => '_promo_team',
            'budget' => 1000000, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();

        $mk = function (int $id, int $age, int $ovr) use ($db, $now) {
            $db->createCommand()->insert('{{%player}}', [
                'id' => $id, 'team_id' => self::TEAM_ID, 'name' => "Youth $id",
                'number' => null, 'position' => 'MF', 'is_youth' => 1, 'age' => $age, 'general_skill' => $ovr,
                'skill_tr' => $ovr, 'skill_tc' => $ovr, 'skill_cr' => $ovr, 'skill_pa' => $ovr,
                'skill_rg' => $ovr, 'skill_cn' => $ovr, 'skill_df' => $ovr, 'skill_po' => $ovr,
                'created_at' => $now, 'updated_at' => $now,
            ])->execute();
        };
        $mk(self::YOUNG_STRONG, 16, YouthAcademyService::PROMOTION_MIN_OVR + 5);
        $mk(self::OLD_WEAK, 30, YouthAcademyService::PROMOTION_MIN_OVR - 10);
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%contract}}', ['team_id' => self::TEAM_ID])->execute();
        $db->createCommand()->delete('{{%player}}', ['team_id' => self::TEAM_ID])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => self::TEAM_ID])->execute();
    }

    public function testUnderageButStrongIsPromoted(): void
    {
        verify(YouthAcademyService::promotePlayer(self::YOUNG_STRONG, self::TEAM_ID))->true();
        verify((int) Player::findOne(self::YOUNG_STRONG)->is_youth)->equals(0); // moved to first team
    }

    public function testLowOvrIsPromotedAnywaySip0294(): void
    {
        verify(YouthAcademyService::promotePlayer(self::OLD_WEAK, self::TEAM_ID))->true();
        verify((int) Player::findOne(self::OLD_WEAK)->is_youth)->equals(0); // moved to first team despite low OVR
    }
}
