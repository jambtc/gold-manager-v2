<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\commands\EconomyController;
use app\components\AuctionService;
use app\components\CpuAiNoOpException;
use app\components\FreeAgentAuctionService;
use app\components\MultiplayerSyncService;
use app\components\PlayerValuator;
use app\models\MarketBid;
use app\models\NewsItem;
use app\models\Player;
use app\models\PlayerPool;
use app\models\Team;
use Yii;

/**
 * SIP-0302: CPU clubs bid for free agents like managers do, only in their phase of the
 * auction, and managers are told when they are outbid and how each auction ended.
 */
final class FreeAgentAuctionServiceTest extends \Codeception\Test\Unit
{
    private const USER_A = 99771;
    private const USER_B = 99772;
    private const TEAM_A = 99771;
    private const TEAM_B = 99772;
    private const CPU_1 = 99773;
    private const CPU_2 = 99774;
    private const PLAYER_ID = 997711;
    private const POOL_ID = 99771;
    private const HOUR = 3600;
    private const ASK = 2_000_000;

    private \yii\db\Transaction $_tx;
    private int $_now;

    protected function _before(): void
    {
        $this->_tx = Yii::$app->db->beginTransaction();
        $this->_now = time();
        $db = Yii::$app->db;
        PlayerPool::deleteAll();
        MarketBid::deleteAll();

        foreach ([self::USER_A => 'it-IT', self::USER_B => 'en-US'] as $id => $language) {
            $db->createCommand()->insert('{{%user}}', [
                'id' => $id, 'username' => "_test_auction_{$id}_", 'password_hash' => 'x',
                'auth_key' => "test-auction-$id", 'language' => $language, 'telegram_enabled' => 1,
                'telegram_chat_id' => '1', 'telegram_bot_token' => 'test',
                'created_at' => $this->_now, 'updated_at' => $this->_now,
            ])->execute();
        }
        foreach (
            [
                [self::TEAM_A, self::USER_A, 0], [self::TEAM_B, self::USER_B, 0],
                [self::CPU_1, null, 1], [self::CPU_2, null, 1],
            ] as [$id, $userId, $isCpu]
        ) {
            $db->createCommand()->insert('{{%team}}', [
                'id' => $id, 'user_id' => $userId, 'name' => "_test_auction_{$id}_", 'budget' => 50_000_000,
                'is_cpu' => $isCpu, 'is_active' => 1, 'created_at' => $this->_now, 'updated_at' => $this->_now,
            ])->execute();
        }
        $db->createCommand()->insert('{{%player}}', [
            'id' => self::PLAYER_ID, 'team_id' => null, 'name' => 'Test Free Agent', 'number' => null,
            'position' => 'DF', 'age' => 26, 'general_skill' => 55, 'skill_df' => 75, 'skill_cn' => 75,
            'skill_pa' => 65, 'skill_rg' => 60, 'skill_cr' => 50, 'skill_tc' => 65, 'skill_tr' => 50,
            'form' => 100, 'freshness' => 100, 'condition' => 100,
            'created_at' => $this->_now, 'updated_at' => $this->_now,
        ])->execute();
        $this->openAuction(20, 4);
    }

    protected function _after(): void
    {
        $this->_tx->rollBack();
    }

    public function testCpuPhaseIsProportionalToTheAuctionLength(): void
    {
        foreach ([24, 12, 48] as $hours) {
            $length = $hours * self::HOUR;
            $entry = new PlayerPool(['available_since' => 1_000_000, 'expires_at' => 1_000_000 + $length]);
            $opens = 1_000_000 + intdiv($length * 18, 24);
            $closes = 1_000_000 + $length - intdiv($length * 2, 24);

            $this->assertFalse(FreeAgentAuctionService::cpuMayBid($entry, 1_000_000));
            $this->assertFalse(FreeAgentAuctionService::cpuMayBid($entry, $opens - 1));
            $this->assertTrue(FreeAgentAuctionService::cpuMayBid($entry, $opens));
            $this->assertTrue(FreeAgentAuctionService::cpuMayBid($entry, $closes - 1));
            $this->assertFalse(FreeAgentAuctionService::cpuMayBid($entry, $closes));
            $this->assertFalse(FreeAgentAuctionService::cpuMayBid($entry, $closes + $length));
        }
    }

    public function testCpuNeverBidsInTheManagersPhaseNorAtTheEnd(): void
    {
        $this->openAuction(17, 7);
        $this->assertSame(0, $this->runCpu());
        $this->openAuction(23, 1);
        $this->assertSame(0, $this->runCpu());
        $this->assertSame(0, (int) MarketBid::find()->count());
    }

    public function testCpuBidsWithoutTakingThePlayer(): void
    {
        $this->assertSame(1, $this->runCpu());

        $bid = FreeAgentAuctionService::leadingBid(self::POOL_ID);
        $this->assertSame(self::CPU_1, (int) $bid->team_id);
        $this->assertSame(self::ASK, (int) $bid->bid_amount);
        $this->assertSame((int) PlayerPool::findOne(self::POOL_ID)->expires_at, (int) $bid->expires_at);
        $this->assertNull(Player::findOne(self::PLAYER_ID)->team_id);
        $this->assertSame(50_000_000, (int) Team::findOne(self::CPU_1)->budget, 'a bid is not a payment');
    }

    public function testCpuRaisesAndManagerIsToldOncePerRaise(): void
    {
        $this->bid(self::TEAM_A, self::ASK);
        $this->assertSame([], $this->news(self::USER_A));

        $this->assertSame(1, $this->runCpu());
        $leader = FreeAgentAuctionService::leadingBid(self::POOL_ID);
        $this->assertSame(self::CPU_1, (int) $leader->team_id);
        $this->assertGreaterThan(self::ASK, (int) $leader->bid_amount);

        $news = $this->news(self::USER_A);
        $this->assertCount(1, $news);
        $this->assertSame('Offerta superata per Test Free Agent', $news[0]->title);
        $this->assertStringContainsString(number_format((int) $leader->bid_amount, 0, ',', '.'), $news[0]->body);
        $this->assertSame('/transfer/market?tab=offers', $news[0]->link_url);
        $this->assertSame(1, $this->telegramCount(self::USER_A));

        // Another CPU club overtakes the first: the manager was already behind.
        $this->assertSame(1, $this->runCpu());
        $this->assertCount(1, $this->news(self::USER_A));
    }

    public function testManagersAreToldAboutEachOtherButNotAboutTheirOwnRaise(): void
    {
        $this->bid(self::TEAM_A, 2_000_000);
        $this->bid(self::TEAM_A, 2_100_000);
        $this->bid(self::TEAM_B, 2_050_000);
        $this->assertSame([], $this->news(self::USER_A));
        $this->assertSame([], $this->news(self::USER_B));

        $this->bid(self::TEAM_B, 2_200_000);
        $this->assertCount(1, $this->news(self::USER_A));
        $this->bid(self::TEAM_A, 2_300_000);
        $this->assertCount(1, $this->news(self::USER_A));
        $this->assertSame('Outbid on Test Free Agent', $this->news(self::USER_B)[0]->title);
    }

    public function testLoweringTheOwnBidWarnsNobody(): void
    {
        $this->bid(self::TEAM_A, 2_300_000);
        $this->bid(self::TEAM_B, 2_100_000);
        $this->bid(self::TEAM_A, 2_000_000);

        $this->assertSame([], $this->news(self::USER_A));
        $this->assertSame([], $this->news(self::USER_B));
    }

    public function testCpuStopsAtTheValueCap(): void
    {
        $cap = $this->valueCap();
        $this->bid(self::TEAM_A, $cap - 1000);
        $this->assertSame(1, $this->runCpu());
        $this->assertSame($cap, (int) FreeAgentAuctionService::leadingBid(self::POOL_ID)->bid_amount);

        $this->bid(self::TEAM_A, $cap + 1000);
        $this->assertSame(0, $this->runCpu());
    }

    public function testCpuBudgetIncludesItsOtherOpenBids(): void
    {
        AuctionService::placeOrUpdateBid(self::CPU_1, MarketBid::TYPE_STAFF, 1, 49_000_000);
        Team::updateAll(['budget' => 1_000_000], ['id' => self::CPU_2]);

        $this->assertSame(0, $this->runCpu());
    }

    public function testFullRosterDoesNotBid(): void
    {
        for ($i = 0; $i < 26; $i++) {
            foreach ([self::CPU_1, self::CPU_2] as $teamId) {
                $player = new Player(['team_id' => $teamId, 'name' => "_test_auction_{$i}_", 'position' => 'MF', 'age' => 25]);
                $player->number = null;
                $player->save(false);
            }
        }

        $this->assertSame(0, $this->runCpu());
    }

    public function testBusyAuctionIsSkipped(): void
    {
        $scope = 'transfer.market.' . self::POOL_ID;
        $lock = MultiplayerSyncService::acquireLock($scope);
        $this->assertNotNull($lock);
        try {
            $this->assertSame(0, $this->runCpu());
        } finally {
            MultiplayerSyncService::releaseLock($scope, $lock);
        }
        $this->assertSame(1, $this->runCpu());
    }

    public function testAiBidFollowsTheSameRules(): void
    {
        $service = new FreeAgentAuctionService();
        $team = Team::findOne(self::CPU_1);
        $refused = function (int $amount) use ($service, $team): void {
            try {
                $service->bidForTeam($team, self::POOL_ID, $amount, $this->_now);
                $this->fail('the bid had to be refused');
            } catch (CpuAiNoOpException) {
                $this->assertSame(0, (int) MarketBid::find()->where(['team_id' => self::CPU_1])->count());
            }
        };

        $this->openAuction(10, 14);
        $refused(self::ASK);
        $this->openAuction(20, 4);
        $refused($this->valueCap() + 1000);
        $refused(self::ASK - 1);
        $this->bid(self::TEAM_A, self::ASK);
        $refused(self::ASK);

        $window = \app\components\TransferWindowService::isOpen($this->_now, self::CPU_1);
        if (!$window) {
            $refused(self::ASK + 50_000);
            return;
        }
        $service->bidForTeam($team, self::POOL_ID, self::ASK + 50_000, $this->_now);
        $this->assertSame(self::CPU_1, (int) FreeAgentAuctionService::leadingBid(self::POOL_ID)->team_id);
    }

    public function testHighestAmountsByAuction(): void
    {
        $this->bid(self::TEAM_A, 2_000_000);
        $this->bid(self::TEAM_B, 2_400_000);

        $this->assertSame([self::POOL_ID => 2_400_000], FreeAgentAuctionService::highestAmounts([self::POOL_ID, 1]));
        $this->assertSame([], FreeAgentAuctionService::highestAmounts([]));
        $this->assertSame(2_424_000, FreeAgentAuctionService::suggestedRaise(2_400_000));
        $this->assertSame(11_000, FreeAgentAuctionService::suggestedRaise(10_000));
    }

    public function testClosedAuctionTellsWinnerAndLosersWhy(): void
    {
        $this->bid(self::TEAM_A, 2_000_000);
        $this->bid(self::TEAM_B, 2_500_000);
        NewsItem::deleteAll(['user_id' => [self::USER_A, self::USER_B]]);
        $this->expireAuction();

        $result = $this->resolve();

        $this->assertSame(['resolved' => 2, 'won' => 1, 'lost' => 1], $result);
        $this->assertSame(self::TEAM_B, (int) Player::findOne(self::PLAYER_ID)->team_id);
        $this->assertSame(47_500_000, (int) Team::findOne(self::TEAM_B)->budget);
        $this->assertSame('Auction won: Test Free Agent', $this->news(self::USER_B)[0]->title);
        $lost = $this->news(self::USER_A);
        $this->assertCount(1, $lost);
        $this->assertSame('Asta persa: Test Free Agent', $lost[0]->title);
        $this->assertSame('Ha vinto _test_auction_' . self::TEAM_B . '_ con un\'offerta di €2.500.000.', $lost[0]->body);
    }

    public function testHighestBidderWithoutBudgetLearnsTheReason(): void
    {
        $this->bid(self::TEAM_A, 2_000_000);
        $this->bid(self::TEAM_B, 2_500_000);
        Team::updateAll(['budget' => 10], ['id' => self::TEAM_B]);
        NewsItem::deleteAll(['user_id' => [self::USER_A, self::USER_B]]);
        $this->expireAuction();

        $this->resolve();

        $this->assertSame(self::TEAM_A, (int) Player::findOne(self::PLAYER_ID)->team_id);
        $news = $this->news(self::USER_B);
        $this->assertCount(1, $news);
        $this->assertStringContainsString('budget no longer covered', $news[0]->body);
    }

    public function testAuctionWhosePlayerIsGoneStillNotifies(): void
    {
        $this->bid(self::TEAM_A, 2_000_000);
        PlayerPool::deleteAll(['id' => self::POOL_ID]);

        $this->assertSame(['resolved' => 1, 'won' => 0, 'lost' => 1], $this->resolve());

        $news = $this->news(self::USER_A);
        $this->assertCount(1, $news);
        $this->assertSame('Asta persa: Asta #' . self::POOL_ID, $news[0]->title);
        $this->assertSame('Giocatore non più disponibile.', $news[0]->body);
    }

    private function openAuction(int $elapsedHours, int $remainingHours): void
    {
        PlayerPool::deleteAll(['id' => self::POOL_ID]);
        Yii::$app->db->createCommand()->insert('{{%player_pool}}', [
            'id' => self::POOL_ID, 'player_id' => self::PLAYER_ID, 'asking_fee' => self::ASK, 'salary_ask' => 100_000,
            'available_since' => $this->_now - $elapsedHours * self::HOUR,
            'expires_at' => $this->_now + $remainingHours * self::HOUR,
        ])->execute();
    }

    private function expireAuction(): void
    {
        PlayerPool::updateAll(['expires_at' => $this->_now - 1], ['id' => self::POOL_ID]);
    }

    private function runCpu(): int
    {
        return (new FreeAgentAuctionService())->run(
            Team::find()->where(['id' => [self::CPU_1, self::CPU_2]])->orderBy(['id' => SORT_ASC])->all(),
            $this->_now,
            static fn(int $min, int $max): int => $min
        );
    }

    private function bid(int $teamId, int $amount): void
    {
        $expiresAt = (int) PlayerPool::findOne(self::POOL_ID)->expires_at;
        AuctionService::placeOrUpdateBid($teamId, MarketBid::TYPE_TRANSFER_MARKET, self::POOL_ID, $amount, $expiresAt);
    }

    /** @return array{resolved:int,won:int,lost:int} */
    private function resolve(): array
    {
        $controller = new EconomyController('economy', Yii::$app);

        return (new \ReflectionMethod($controller, 'resolveExpiredMarketBids'))->invoke($controller);
    }

    private function valueCap(): int
    {
        return (int) round((new PlayerValuator())->marketValue(Player::findOne(self::PLAYER_ID)) * 1.10, -3);
    }

    /** @return NewsItem[] */
    private function news(int $userId): array
    {
        return NewsItem::find()->where(['user_id' => $userId])->orderBy(['id' => SORT_ASC])->all();
    }

    private function telegramCount(int $userId): int
    {
        return (int) (new \yii\db\Query())->from('{{%notification_delivery}}')->where(['user_id' => $userId])->count();
    }
}
