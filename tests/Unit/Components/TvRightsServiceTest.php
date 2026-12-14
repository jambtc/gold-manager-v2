<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\TvRightsService;
use app\models\ClubInfrastructure;
use app\models\Competition;
use app\models\Standing;
use app\models\Team;
use Codeception\Test\Unit;
use Yii;
use yii\db\Transaction;

/**
 * SIP-0289 DEP-09: media_room feeds a capped bonus (+0.10 at level 10) into the
 * existing TvRightsService position multiplier.
 */
final class TvRightsServiceTest extends Unit
{
    private ?Transaction $_transaction = null;
    private int $_teamId;

    protected function _before(): void
    {
        $this->_transaction = Yii::$app->db->beginTransaction();

        $competition = new Competition(['name' => 'TvRightsTest-' . bin2hex(random_bytes(4)), 'type' => 'league',
            'season' => 1, 'tier' => Competition::TIER_C, 'group_number' => 1, 'country_code' => 'IT']);
        $this->assertTrue($competition->save(false));

        $team = new Team(['name' => 'TvRightsTest-' . bin2hex(random_bytes(6)), 'is_cpu' => 1, 'budget' => 0]);
        $this->assertTrue($team->save(false));
        $this->_teamId = (int) $team->id;

        $standing = new Standing(['competition_id' => (int) $competition->id, 'team_id' => $this->_teamId]);
        $this->assertTrue($standing->save(false));
    }

    protected function _after(): void
    {
        $this->_transaction?->rollBack();
    }

    public function testMediaRoomAddsItsCappedBonusToThePositionMultiplier(): void
    {
        // Single team in the competition -> always position 1 -> multiplier 1.60.
        // pool (tier C default 150000) / 1 team / 26 weeks = 5769.23...
        $baseline = TvRightsService::weeklyInstallment($this->_teamId);
        $this->assertSame((int) round(150000 / 1 / 26 * 1.60), $baseline);

        $mediaRoom = new ClubInfrastructure(['team_id' => $this->_teamId, 'type' => ClubInfrastructure::TYPE_MEDIA_ROOM, 'level' => 10]);
        $this->assertTrue($mediaRoom->save(false));

        $withBonus = TvRightsService::weeklyInstallment($this->_teamId);

        $this->assertSame((int) round(150000 / 1 / 26 * 1.70), $withBonus);
        $this->assertGreaterThan($baseline, $withBonus);
    }
}
