<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\CpuTransferOfferService;
use app\components\RivalBidService;
use app\models\NewsItem;
use app\models\Player;
use app\models\Team;
use app\models\Transfer;
use app\models\TransferOffer;
use Yii;

final class CpuTransferOfferServiceTest extends \Codeception\Test\Unit
{
    private const SELLER_USER_ID = 99741;
    private const SELLER_TEAM_ID = 99741;
    private const CPU_TEAM_ID = 99742;
    private const PLAYER_ID = 997411;
    private const SECOND_PLAYER_ID = 997412;
    private const TRANSFER_ID = 99741;
    private const SECOND_TRANSFER_ID = 99742;
    private const CPU_ROSTER_START_ID = 997420;

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        $db = Yii::$app->db;

        $db->createCommand()->insert('{{%user}}', [
            'id' => self::SELLER_USER_ID,
            'username' => '_test_cpu_offer_seller_',
            'password_hash' => 'x',
            'auth_key' => 'test-cpu-offer-auth',
            'telegram_enabled' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();

        $db->createCommand()->batchInsert('{{%team}}', [
            'id', 'user_id', 'name', 'budget', 'is_cpu', 'created_at', 'updated_at',
        ], [
            [self::SELLER_TEAM_ID, self::SELLER_USER_ID, '_test_offer_seller_', 1_000_000, 0, $now, $now],
            [self::CPU_TEAM_ID, null, '_test_offer_cpu_', 10_000_000, 1, $now, $now],
        ])->execute();

        foreach (
            [
            [self::PLAYER_ID, '_test_offer_keeper_', 'GK'],
            [self::SECOND_PLAYER_ID, '_test_offer_forward_', 'FW'],
            ] as [$id, $name, $position]
        ) {
            $db->createCommand()->insert('{{%player}}', [
                'id' => $id,
                'team_id' => self::SELLER_TEAM_ID,
                'name' => $name,
                'number' => null,
                'position' => $position,
                'age' => 24,
                'general_skill' => 30,
                'skill_po' => 95,
                'skill_df' => 60,
                'skill_cn' => 60,
                'skill_pa' => 60,
                'skill_rg' => 60,
                'skill_cr' => 60,
                'skill_tc' => 60,
                'skill_tr' => 60,
                'form' => 100,
                'freshness' => 100,
                'condition' => 100,
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();
        }

        foreach (
            [
            [self::TRANSFER_ID, self::PLAYER_ID],
            [self::SECOND_TRANSFER_ID, self::SECOND_PLAYER_ID],
            ] as [$id, $playerId]
        ) {
            $db->createCommand()->insert('{{%transfer}}', [
                'id' => $id,
                'player_id' => $playerId,
                'from_team_id' => self::SELLER_TEAM_ID,
                'fee' => 100_000,
                'asking_fee' => 100_000,
                'interested_clubs' => 1,
                'status' => Transfer::STATUS_LISTED,
                'transfer_type' => Transfer::TYPE_LOAN,
                'listed_at' => $now - 7200,
                'expires_at' => $now + (3 * 86400),
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();
        }
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    public function testCreatesOneRealOfferPerCpuAndCycleAndNotifiesSeller(): void
    {
        $now = time();
        $cpu = Team::findOne(self::CPU_TEAM_ID);
        $this->assertNotNull($cpu);

        $service = new CpuTransferOfferService();
        $result = $service->run(
            $now,
            static fn(int $min, int $max): int => $min,
            [$cpu],
            true
        );

        $this->assertSame(2, $result['evaluated']);
        $this->assertSame(1, $result['created']);

        $offer = TransferOffer::findOne([
            'from_team_id' => self::CPU_TEAM_ID,
            'status' => TransferOffer::STATUS_PENDING,
        ]);
        $this->assertNotNull($offer);
        $this->assertSame(self::SELLER_TEAM_ID, (int) $offer->to_team_id);
        $this->assertSame('cpu', $offer->request_source);
        $this->assertSame(
            (int) Transfer::findOne((int) $offer->transfer_id)?->expires_at,
            (int) $offer->expires_at
        );
        $this->assertSame(
            Transfer::STATUS_BID_MADE,
            (string) Transfer::findOne((int) $offer->transfer_id)?->status
        );

        $this->assertSame(1, (int) NewsItem::find()
            ->where(['user_id' => self::SELLER_USER_ID, 'category' => NewsItem::CAT_TRANSFER])
            ->count());

        $sameCycle = $service->run(
            $now,
            static fn(int $min, int $max): int => $min,
            [$cpu],
            true
        );
        $this->assertSame(1, $sameCycle['created']);
        $this->assertSame(2, (int) TransferOffer::find()->where(['from_team_id' => self::CPU_TEAM_ID])->count());

        $thirdRun = $service->run(
            $now,
            static fn(int $min, int $max): int => $min,
            [$cpu],
            true
        );
        $this->assertSame(0, $thirdRun['created']);
        $this->assertSame(2, (int) TransferOffer::find()->where(['from_team_id' => self::CPU_TEAM_ID])->count());
    }

    public function testInterestUsesNaturalOverallInsteadOfGeneralSkill(): void
    {
        $player = Player::findOne(self::PLAYER_ID);
        $transfer = Transfer::findOne(self::TRANSFER_ID);
        $this->assertNotNull($player);
        $this->assertNotNull($transfer);
        $this->assertGreaterThan(55, $player->getNaturalOverall());
        $this->assertGreaterThanOrEqual(1, RivalBidService::computeInterest($transfer));
    }

    public function testDoesNotCreateOfferAboveCurrentCpuBudget(): void
    {
        Yii::$app->db->createCommand()->update('{{%team}}', [
            'budget' => 80_000,
        ], ['id' => self::CPU_TEAM_ID])->execute();
        $cpu = Team::findOne(self::CPU_TEAM_ID);
        $this->assertNotNull($cpu);

        $result = (new CpuTransferOfferService())->run(
            time(),
            static fn(int $min, int $max): int => $min,
            [$cpu],
            true
        );

        $this->assertSame(0, $result['created']);
        $this->assertSame(0, (int) TransferOffer::find()
            ->where(['from_team_id' => self::CPU_TEAM_ID])
            ->count());
    }

    public function testYouthPlayersDoNotFillCpuSeniorRoster(): void
    {
        $now = time();
        $ids = range(self::CPU_ROSTER_START_ID, self::CPU_ROSTER_START_ID + 25);
        $rows = [];
        foreach ($ids as $id) {
            $rows[] = [$id, self::CPU_TEAM_ID, '_test_cpu_youth_' . $id, null, 'FW', 18, 45, 1, $now, $now];
        }
        Yii::$app->db->createCommand()->batchInsert('{{%player}}', [
            'id', 'team_id', 'name', 'number', 'position', 'age', 'general_skill', 'is_youth', 'created_at', 'updated_at',
        ], $rows)->execute();
        Transfer::updateAll(['transfer_type' => Transfer::TYPE_SALE], ['id' => self::TRANSFER_ID]);

        $cpu = Team::findOne(self::CPU_TEAM_ID);
        $this->assertNotNull($cpu);
        $service = new CpuTransferOfferService();
        $withYouth = $service->run($now, static fn(int $min, int $max): int => $min, [$cpu], true);
        $this->assertSame(1, $withYouth['created']);
        $this->assertNotNull(TransferOffer::findOne([
            'transfer_id' => self::TRANSFER_ID,
            'from_team_id' => self::CPU_TEAM_ID,
        ]));

        TransferOffer::deleteAll(['transfer_id' => self::TRANSFER_ID]);
        Player::updateAll(['is_youth' => 0], ['id' => $ids]);
        $withSeniors = $service->run($now, static fn(int $min, int $max): int => $min, [$cpu], true);
        $this->assertSame(0, $withSeniors['created']);
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%notification_delivery}}', ['user_id' => self::SELLER_USER_ID])->execute();
        $db->createCommand()->delete('{{%news_item}}', ['user_id' => self::SELLER_USER_ID])->execute();
        $db->createCommand()->delete('{{%transfer_offer}}', ['transfer_id' => [self::TRANSFER_ID, self::SECOND_TRANSFER_ID]])->execute();
        $db->createCommand()->delete('{{%transfer}}', ['id' => [self::TRANSFER_ID, self::SECOND_TRANSFER_ID]])->execute();
        $db->createCommand()->delete('{{%player}}', ['id' => range(self::CPU_ROSTER_START_ID, self::CPU_ROSTER_START_ID + 25)])->execute();
        $db->createCommand()->delete('{{%player}}', ['id' => [self::PLAYER_ID, self::SECOND_PLAYER_ID]])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => [self::SELLER_TEAM_ID, self::CPU_TEAM_ID]])->execute();
        $db->createCommand()->delete('{{%user}}', ['id' => self::SELLER_USER_ID])->execute();
    }
}
