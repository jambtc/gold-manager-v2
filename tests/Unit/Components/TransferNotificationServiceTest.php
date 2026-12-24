<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\TransferNotificationService;
use app\models\NewsItem;
use app\models\Team;
use app\models\Transfer;
use Yii;

final class TransferNotificationServiceTest extends \Codeception\Test\Unit
{
    private const SELLER_USER_ID = 99831;
    private const SELLER_TEAM_ID = 99831;
    private const BUYER_USER_ID = 99832;
    private const BUYER_TEAM_ID = 99832;
    private const PLAYER_ID = 998311;
    private const TRANSFER_ID = 99831;

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        $db = Yii::$app->db;

        foreach (
            [
            [self::SELLER_USER_ID, '_test_transfer_seller_'],
            [self::BUYER_USER_ID, '_test_transfer_buyer_'],
            ] as [$id, $username]
        ) {
            $db->createCommand()->insert('{{%user}}', [
                'id' => $id,
                'username' => $username,
                'password_hash' => 'x',
                'auth_key' => 'test-auth-key-' . $id,
                // The texts are built in the recipient's language: these managers read English.
                'language' => 'en-US',
                'telegram_enabled' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();
        }

        foreach (
            [
            [self::SELLER_TEAM_ID, self::SELLER_USER_ID, '_test_transfer_seller_'],
            [self::BUYER_TEAM_ID, self::BUYER_USER_ID, '_test_transfer_buyer_'],
            ] as [$id, $userId, $name]
        ) {
            $db->createCommand()->insert('{{%team}}', [
                'id' => $id,
                'user_id' => $userId,
                'name' => $name,
                'budget' => 1_000_000,
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();
        }

        $db->createCommand()->insert('{{%player}}', [
            'id' => self::PLAYER_ID,
            'team_id' => self::SELLER_TEAM_ID,
            'name' => 'Test Transfer Player',
            'number' => null,
            'position' => 'MF',
            'age' => 24,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();

        $db->createCommand()->insert('{{%transfer}}', [
            'id' => self::TRANSFER_ID,
            'player_id' => self::PLAYER_ID,
            'from_team_id' => self::SELLER_TEAM_ID,
            'to_team_id' => self::BUYER_TEAM_ID,
            'fee' => 250_000,
            'interested_clubs' => 3,
            'status' => Transfer::STATUS_LISTED,
            'transfer_type' => Transfer::TYPE_SALE,
            'listed_at' => $now,
            'expires_at' => $now + 3600,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%notification_delivery}}', ['user_id' => self::SELLER_USER_ID])->execute();
        $db->createCommand()->delete('{{%news_item}}', ['user_id' => self::SELLER_USER_ID])->execute();
        $db->createCommand()->delete('{{%transfer}}', ['id' => self::TRANSFER_ID])->execute();
        $db->createCommand()->delete('{{%player}}', ['id' => self::PLAYER_ID])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => [self::SELLER_TEAM_ID, self::BUYER_TEAM_ID]])->execute();
        $db->createCommand()->delete('{{%user}}', ['id' => [self::SELLER_USER_ID, self::BUYER_USER_ID]])->execute();
    }

    public function testSellerReceivesInterestOfferAndResolutionNotifications(): void
    {
        $transfer = Transfer::findOne(self::TRANSFER_ID);
        $buyer = Team::findOne(self::BUYER_TEAM_ID);
        $this->assertNotNull($transfer);
        $this->assertNotNull($buyer);

        TransferNotificationService::notifySellerInterest($transfer);
        TransferNotificationService::notifySellerOffer($transfer, $buyer, 275_000);
        TransferNotificationService::notifySellerOffer($transfer, $buyer, 300_000, true);
        TransferNotificationService::notifySellerCompleted($transfer);
        TransferNotificationService::notifySellerExpired($transfer);

        $transfer->transfer_type = Transfer::TYPE_LOAN;
        TransferNotificationService::notifySellerOffer($transfer, $buyer, 25_000);
        TransferNotificationService::notifySellerOffer($transfer, $buyer, 30_000, true);
        TransferNotificationService::notifySellerCompleted($transfer);
        TransferNotificationService::notifySellerExpired($transfer);

        $items = NewsItem::find()
            ->where(['user_id' => self::SELLER_USER_ID])
            ->orderBy(['id' => SORT_ASC])
            ->all();

        $this->assertCount(9, $items);
        foreach ($items as $item) {
            $this->assertSame(NewsItem::CAT_TRANSFER, $item->category);
            $this->assertSame('/transfer/market?tab=mine', $item->link_url);
        }
        $this->assertStringContainsString('Interest', $items[0]->title);
        $this->assertStringContainsString('Purchase offer received', $items[1]->title);
        $this->assertStringContainsString('Purchase offer updated', $items[2]->title);
        $this->assertStringContainsString('Player sold', $items[3]->title);
        $this->assertStringContainsString('Sale listing expired', $items[4]->title);
        $this->assertStringContainsString('Loan offer received', $items[5]->title);
        $this->assertStringContainsString('Loan offer updated', $items[6]->title);
        $this->assertStringContainsString('Loan completed', $items[7]->title);
        $this->assertStringContainsString('Loan listing expired', $items[8]->title);
    }
}
