<?php

declare(strict_types=1);

namespace app\tests\Unit\Controllers;

use app\components\PlayerValuator;
use app\components\TransferOfferBudgetService;
use app\controllers\TransferController;
use app\models\Contract;
use app\models\FormationSlot;
use app\models\ManMarking;
use app\models\Player;
use app\models\Team;
use app\models\Transfer;
use app\models\TransferOffer;
use app\models\User;
use Yii;
use yii\web\NotFoundHttpException;

final class TransferListingTest extends \Codeception\Test\Unit
{
    private const SELLER_USER_ID = 99681;
    private const BUYER_USER_ID = 99682;
    private const LOSER_USER_ID = 99683;
    private const SELLER_TEAM_ID = 99681;
    private const BUYER_TEAM_ID = 99682;
    private const LOSER_TEAM_ID = 99683;
    private const PLAYER_ID = 996811;
    private const TRANSFER_ID = 99681;
    private const OFFER_ID = 996811;
    private const LOSING_OFFER_ID = 996812;
    private const FORMATION_ID = 99681;
    private const SNAPSHOT_FORMATION_ID = 99682;

    protected function _before(): void
    {
        $this->cleanup();
        Yii::$app->set('playerValuator', ['class' => PlayerValuator::class]);
        $now = time();
        $db = Yii::$app->db;

        foreach (
            [
            [self::SELLER_USER_ID, '_test_listing_seller_', User::ROLE_ADMIN],
            [self::BUYER_USER_ID, '_test_listing_buyer_', User::ROLE_MANAGER],
            [self::LOSER_USER_ID, '_test_listing_loser_', User::ROLE_MANAGER],
            ] as [$id, $username, $role]
        ) {
            $db->createCommand()->insert('{{%user}}', [
                'id' => $id,
                'username' => $username,
                'role' => $role,
                'status' => User::STATUS_ACTIVE,
                'password_hash' => 'x',
                'auth_key' => 'test-listing-' . $id,
                'telegram_enabled' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();
        }

        foreach (
            [
            [self::SELLER_TEAM_ID, self::SELLER_USER_ID, '_test_listing_seller_', 1_000_000],
            [self::BUYER_TEAM_ID, self::BUYER_USER_ID, '_test_listing_buyer_', 1_000_000],
            [self::LOSER_TEAM_ID, self::LOSER_USER_ID, '_test_listing_loser_', 1_200_000],
            ] as [$id, $userId, $name, $budget]
        ) {
            $db->createCommand()->insert('{{%team}}', [
                'id' => $id,
                'user_id' => $userId,
                'name' => $name,
                'budget' => $budget,
                'is_cpu' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();
        }

        // Give each manager an empty weekly-mission set for the current week, so completing a
        // transfer doesn't randomly hand out a mission reward and make the budget assertions flaky.
        $weekStart = \app\components\WeeklyMissionService::currentWeekStart();
        foreach ([self::SELLER_USER_ID, self::BUYER_USER_ID, self::LOSER_USER_ID] as $uid) {
            $db->createCommand()->insert('{{%weekly_mission_progress}}', [
                'user_id' => $uid,
                'week_start' => $weekStart,
                'missions' => '[]',
                'rewarded' => '[]',
                'bonus_rewarded' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();
        }

        $db->createCommand()->insert('{{%player}}', [
            'id' => self::PLAYER_ID,
            'team_id' => self::SELLER_TEAM_ID,
            'name' => 'Aldo Test Ferri',
            'number' => null,
            'position' => 'FW',
            'age' => 26,
            'general_skill' => 56,
            'skill_po' => 20,
            'skill_df' => 35,
            'skill_cn' => 55,
            'skill_pa' => 55,
            'skill_rg' => 45,
            'skill_cr' => 55,
            'skill_tc' => 60,
            'skill_tr' => 65,
            'form' => 90,
            'freshness' => 90,
            'condition' => 90,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();
        $db->createCommand()->insert('{{%contract}}', [
            'player_id' => self::PLAYER_ID,
            'team_id' => self::SELLER_TEAM_ID,
            'salary' => 25_000,
            'season_start' => 1,
            'season_end' => 3,
            'status' => Contract::STATUS_ACTIVE,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();
        $db->createCommand()->insert('{{%transfer}}', [
            'id' => self::TRANSFER_ID,
            'player_id' => self::PLAYER_ID,
            'from_team_id' => self::SELLER_TEAM_ID,
            'fee' => 280_000,
            'asking_fee' => 280_000,
            'proposed_salary' => 30_000,
            'interested_clubs' => 2,
            'rival_bid_amount' => 330_000,
            'status' => Transfer::STATUS_BID_MADE,
            'transfer_type' => Transfer::TYPE_SALE,
            'listed_at' => $now - 7200,
            'expires_at' => $now + 86400,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();

        foreach (
            [
            [self::OFFER_ID, self::BUYER_TEAM_ID, 300_000],
            [self::LOSING_OFFER_ID, self::LOSER_TEAM_ID, 320_000],
            ] as [$id, $buyerId, $fee]
        ) {
            $db->createCommand()->insert('{{%transfer_offer}}', [
                'id' => $id,
                'transfer_id' => self::TRANSFER_ID,
                'from_team_id' => $buyerId,
                'to_team_id' => self::SELLER_TEAM_ID,
                'player_id' => self::PLAYER_ID,
                'offered_fee' => $fee,
                'status' => TransferOffer::STATUS_PENDING,
                'expires_at' => $now + 86400,
                'request_source' => 'test',
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();
        }
    }

    protected function _after(): void
    {
        Yii::$app->user->logout();
        Yii::$app->request->setBodyParams([]);
        Yii::$app->request->setQueryParams([]);
        $this->cleanup();
    }

    public function testOwnerCanViewConcreteOffersButOtherManagerCannot(): void
    {
        $this->login(self::SELLER_USER_ID);
        $controller = new TransferController('transfer', Yii::$app);
        $controller->layout = false;
        Yii::$app->controller = $controller;

        $html = $controller->actionListing(self::TRANSFER_ID);
        $this->assertStringContainsString('Aldo Test Ferri', $html);
        $this->assertStringContainsString('_test_listing_buyer_', $html);
        $this->assertStringContainsString('_test_listing_loser_', $html);
        $this->assertStringContainsString('Sell now', $html);

        Yii::$app->request->setQueryParams(['tab' => 'mine']);
        $marketHtml = $controller->actionMarket();
        $this->assertIsString($marketHtml);
        $this->assertStringContainsString('class="transfer-listing-row"', $marketHtml);
        $this->assertStringContainsString('transfer%2Flisting', $marketHtml);

        Yii::$app->user->logout();
        $this->login(self::BUYER_USER_ID);
        $this->expectException(NotFoundHttpException::class);
        $controller->actionListing(self::TRANSFER_ID);
    }

    public function testMarketFiltersByMinimumNaturalOverall(): void
    {
        $player = Player::findOne(self::PLAYER_ID);
        $this->assertNotNull($player);
        $overall = $player->getNaturalOverall();

        $this->login(self::BUYER_USER_ID);
        $controller = new TransferController('transfer', Yii::$app);
        $controller->layout = false;
        Yii::$app->controller = $controller;

        Yii::$app->request->setQueryParams(['min_ovr' => $overall]);
        $includedHtml = $controller->actionMarket();
        $this->assertStringContainsString('data-market-player-id="' . self::PLAYER_ID . '"', $includedHtml);

        Yii::$app->request->setQueryParams(['min_ovr' => min(99, $overall + 1)]);
        $excludedHtml = $controller->actionMarket();
        $this->assertStringNotContainsString('data-market-player-id="' . self::PLAYER_ID . '"', $excludedHtml);
    }

    public function testAcceptOfferCompletesSaleAndRejectsOtherOffers(): void
    {
        Yii::$app->db->createCommand()->insert('{{%formation}}', [
            'id' => self::FORMATION_ID,
            'team_id' => self::SELLER_TEAM_ID,
            'name' => '_test_listing_formation_',
            'is_active' => 1,
            'is_youth' => 0,
            'created_at' => time(),
            'updated_at' => time(),
        ])->execute();
        Yii::$app->db->createCommand()->insert('{{%formation_slot}}', [
            'formation_id' => self::FORMATION_ID,
            'zone' => 1011,
            'player_id' => self::PLAYER_ID,
        ])->execute();
        // A played fixture's lineup snapshot is history and must survive the sale.
        Yii::$app->db->createCommand()->insert('{{%formation}}', [
            'id' => self::SNAPSHOT_FORMATION_ID,
            'team_id' => self::SELLER_TEAM_ID,
            'name' => '_test_listing_snapshot_',
            'is_active' => 0,
            'is_youth' => 0,
            'is_snapshot' => 1,
            'created_at' => time(),
            'updated_at' => time(),
        ])->execute();
        Yii::$app->db->createCommand()->insert('{{%formation_slot}}', [
            'formation_id' => self::SNAPSHOT_FORMATION_ID,
            'zone' => 1011,
            'player_id' => self::PLAYER_ID,
        ])->execute();
        Yii::$app->db->createCommand()->batchInsert('{{%man_marking}}', [
            'fixture_id', 'team_id', 'marker_id', 'marked_id', 'created_at',
        ], [
            [9968101, self::SELLER_TEAM_ID, self::PLAYER_ID, 9968991, time()],
            [9968102, self::BUYER_TEAM_ID, 9968992, self::PLAYER_ID, time()],
        ])->execute();

        $this->login(self::SELLER_USER_ID);
        Yii::$app->request->setBodyParams(['request_id' => 'test-listing-accept-' . time()]);
        Yii::$app->request->setPathInfo('transfer/accept-offer');
        $controller = new TransferController('transfer', Yii::$app);
        Yii::$app->controller = $controller;

        $response = $controller->actionAcceptOffer(self::OFFER_ID);

        $this->assertSame(302, $response->statusCode);
        $this->assertSame(Transfer::STATUS_COMPLETED, Transfer::findOne(self::TRANSFER_ID)?->status);
        $this->assertSame(TransferOffer::STATUS_ACCEPTED, TransferOffer::findOne(self::OFFER_ID)?->status);
        $this->assertSame(TransferOffer::STATUS_REJECTED, TransferOffer::findOne(self::LOSING_OFFER_ID)?->status);
        $this->assertSame(self::BUYER_TEAM_ID, (int) Player::findOne(self::PLAYER_ID)?->team_id);
        // SIP-0224: accepting the first sale also unlocks the "market debut" achievement,
        // which now credits its symbolic reward on top of the sale proceeds.
        $this->assertSame(
            1_300_000 + \app\components\LeaguePrizeService::achievementReward(),
            (int) Team::findOne(self::SELLER_TEAM_ID)?->budget
        );
        $this->assertSame(700_000, (int) Team::findOne(self::BUYER_TEAM_ID)?->budget);
        $this->assertSame(self::BUYER_TEAM_ID, (int) Contract::find()
            ->where(['player_id' => self::PLAYER_ID, 'status' => Contract::STATUS_ACTIVE])
            ->select('team_id')
            ->scalar());
        $this->assertSame(0, (int) FormationSlot::find()
            ->where(['player_id' => self::PLAYER_ID, 'formation_id' => self::FORMATION_ID])->count());
        $this->assertSame(1, (int) FormationSlot::find()
            ->where(['player_id' => self::PLAYER_ID, 'formation_id' => self::SNAPSHOT_FORMATION_ID])->count());
        $this->assertSame(0, (int) ManMarking::find()
            ->where(['or', ['marker_id' => self::PLAYER_ID], ['marked_id' => self::PLAYER_ID]])
            ->count());
        $this->assertSame(1, (int) Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM {{%news_item}} WHERE user_id=:uid AND category=:category',
            [':uid' => self::LOSER_USER_ID, ':category' => 'transfer']
        )->queryScalar());
    }

    public function testOutbidOfferIsHighlightedAndMustBeRaisedAboveRival(): void
    {
        $previousAlwaysOpen = getenv('GM_TRANSFER_ALWAYS_OPEN');
        putenv('GM_TRANSFER_ALWAYS_OPEN=1');

        try {
            $this->login(self::BUYER_USER_ID);
            Yii::$app->request->setQueryParams(['tab' => 'offers']);
            $controller = new TransferController('transfer', Yii::$app);
            $controller->layout = false;
            Yii::$app->controller = $controller;

            $marketHtml = $controller->actionMarket();
            $this->assertIsString($marketHtml);
            $this->assertStringContainsString('market-offer-outbid', $marketHtml);
            $this->assertStringContainsString('Rival bid', $marketHtml);
            $this->assertStringContainsString('data-suggested-bid="333000"', $marketHtml);
            $this->assertStringContainsString('Raise', $marketHtml);

            Yii::$app->request->setPathInfo('transfer/make-offer');
            Yii::$app->request->setBodyParams([
                'request_id' => 'test-outbid-too-low-' . time(),
                'offered_fee' => 330_000,
            ]);
            $controller->actionMakeOffer(self::TRANSFER_ID);
            $this->assertSame(300_000, (int) TransferOffer::findOne(self::OFFER_ID)?->offered_fee);

            Yii::$app->request->setBodyParams([
                'request_id' => 'test-outbid-raised-' . time(),
                'offered_fee' => 333_000,
            ]);
            $controller->actionMakeOffer(self::TRANSFER_ID);
            $this->assertSame(333_000, (int) TransferOffer::findOne(self::OFFER_ID)?->offered_fee);
        } finally {
            if ($previousAlwaysOpen === false) {
                putenv('GM_TRANSFER_ALWAYS_OPEN');
            } else {
                putenv('GM_TRANSFER_ALWAYS_OPEN=' . $previousAlwaysOpen);
            }
        }
    }

    public function testCpuOfferIsReducedWhenBuyerBudgetDrops(): void
    {
        Yii::$app->db->createCommand()->update('{{%team}}', [
            'budget' => 250_000,
        ], ['id' => self::BUYER_TEAM_ID])->execute();
        Yii::$app->db->createCommand()->update('{{%transfer_offer}}', [
            'request_source' => 'cpu',
        ], ['id' => self::OFFER_ID])->execute();

        $offer = TransferOffer::findOne(self::OFFER_ID);
        $this->assertNotNull($offer);
        $state = (new TransferOfferBudgetService())->reconcileOffer($offer);

        $this->assertSame(TransferOfferBudgetService::RESULT_REDUCED, $state);
        $this->assertSame(TransferOffer::STATUS_PENDING, $offer->status);
        $this->assertSame(250_000, (int) $offer->offered_fee);
        $this->assertSame('cpu-budget-adjustment', $offer->request_source);
    }

    public function testHumanOfferIsWithdrawnWhenBuyerBudgetDrops(): void
    {
        Yii::$app->db->createCommand()->update('{{%team}}', [
            'budget' => 250_000,
        ], ['id' => self::BUYER_TEAM_ID])->execute();

        $offer = TransferOffer::findOne(self::OFFER_ID);
        $this->assertNotNull($offer);
        $state = (new TransferOfferBudgetService())->reconcileOffer($offer);

        $this->assertSame(TransferOfferBudgetService::RESULT_WITHDRAWN, $state);
        $this->assertSame(TransferOffer::STATUS_WITHDRAWN, $offer->status);
        $this->assertSame('budget-withdrawal', $offer->request_source);
        $this->assertSame(2, (int) Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM {{%news_item}} WHERE user_id IN (:seller,:buyer) AND category=:category',
            [
                ':seller' => self::SELLER_USER_ID,
                ':buyer' => self::BUYER_USER_ID,
                ':category' => 'transfer',
            ]
        )->queryScalar());
    }

    public function testCpuOfferIsWithdrawnWhenBudgetCollapseExceedsTwentyPercent(): void
    {
        Yii::$app->db->createCommand()->update('{{%team}}', [
            'budget' => 25_000,
        ], ['id' => self::BUYER_TEAM_ID])->execute();
        Yii::$app->db->createCommand()->update('{{%transfer_offer}}', [
            'request_source' => 'cpu',
        ], ['id' => self::OFFER_ID])->execute();

        $offer = TransferOffer::findOne(self::OFFER_ID);
        $this->assertNotNull($offer);
        $state = (new TransferOfferBudgetService())->reconcileOffer($offer);

        $this->assertSame(TransferOfferBudgetService::RESULT_WITHDRAWN, $state);
        $this->assertSame(TransferOffer::STATUS_WITHDRAWN, $offer->status);
        $this->assertSame('cpu-budget-withdrawal', $offer->request_source);
    }

    public function testSellerMustConfirmAgainAfterCpuOfferBudgetReduction(): void
    {
        Yii::$app->db->createCommand()->update('{{%team}}', [
            'budget' => 250_000,
        ], ['id' => self::BUYER_TEAM_ID])->execute();
        Yii::$app->db->createCommand()->update('{{%transfer_offer}}', [
            'request_source' => 'cpu',
        ], ['id' => self::OFFER_ID])->execute();

        $this->login(self::SELLER_USER_ID);
        Yii::$app->request->setBodyParams(['request_id' => 'test-budget-reduction-' . time()]);
        Yii::$app->request->setPathInfo('transfer/accept-offer');
        $controller = new TransferController('transfer', Yii::$app);
        Yii::$app->controller = $controller;

        $response = $controller->actionAcceptOffer(self::OFFER_ID);

        $this->assertSame(302, $response->statusCode);
        $offer = TransferOffer::findOne(self::OFFER_ID);
        $this->assertNotNull($offer);
        $this->assertSame(TransferOffer::STATUS_PENDING, $offer->status);
        $this->assertSame(250_000, (int) $offer->offered_fee);
        $this->assertSame(Transfer::STATUS_BID_MADE, Transfer::findOne(self::TRANSFER_ID)?->status);
        $this->assertSame(self::SELLER_TEAM_ID, (int) Player::findOne(self::PLAYER_ID)?->team_id);
    }

    private function login(int $userId): void
    {
        $user = User::findIdentity($userId);
        $this->assertNotNull($user);
        Yii::$app->user->login($user);
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $userIds = [self::SELLER_USER_ID, self::BUYER_USER_ID, self::LOSER_USER_ID];
        $teamIds = [self::SELLER_TEAM_ID, self::BUYER_TEAM_ID, self::LOSER_TEAM_ID];
        $db->createCommand()->delete('{{%notification_delivery}}', ['user_id' => $userIds])->execute();
        $db->createCommand()->delete('{{%news_item}}', ['user_id' => $userIds])->execute();
        $db->createCommand()->delete('{{%manager_achievement}}', ['user_id' => $userIds])->execute();
        $db->createCommand()->delete('{{%daily_objective_progress}}', ['user_id' => $userIds])->execute();
        $db->createCommand()->delete('{{%weekly_mission_progress}}', ['user_id' => $userIds])->execute();
        $db->createCommand()->delete('{{%team_transaction}}', ['team_id' => $teamIds])->execute();
        $db->createCommand()->delete('{{%man_marking}}', [
            'or',
            ['marker_id' => self::PLAYER_ID],
            ['marked_id' => self::PLAYER_ID],
        ])->execute();
        $db->createCommand()->delete('{{%formation_slot}}', ['formation_id' => [self::FORMATION_ID, self::SNAPSHOT_FORMATION_ID]])->execute();
        $db->createCommand()->delete('{{%formation}}', ['id' => [self::FORMATION_ID, self::SNAPSHOT_FORMATION_ID]])->execute();
        $db->createCommand()->delete('{{%transfer_offer}}', ['id' => [self::OFFER_ID, self::LOSING_OFFER_ID]])->execute();
        $db->createCommand()->delete('{{%transfer}}', ['id' => self::TRANSFER_ID])->execute();
        $db->createCommand()->delete('{{%contract}}', ['player_id' => self::PLAYER_ID])->execute();
        $db->createCommand()->delete('{{%player}}', ['id' => self::PLAYER_ID])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => $teamIds])->execute();
        $db->createCommand()->delete('{{%user}}', ['id' => $userIds])->execute();
    }
}
