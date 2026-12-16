<?php

declare(strict_types=1);

namespace app\tests\Functional;

use app\models\MarketBid;
use app\models\Player;
use app\models\PlayerPool;
use app\models\Team;
use app\models\User;
use app\tests\Support\FunctionalTester;
use Yii;

/** SIP-0302: the market shows the highest bid on a free agent and whether the own one is beaten. */
final class TransferMarketAuctionCest
{
    private ?User $_user = null;
    /** @var Team[] */
    private array $_teams = [];
    private int $_playerId = 0;
    private int $_poolId = 0;

    public function _before(FunctionalTester $I): void
    {
        $now = time();
        $suffix = bin2hex(random_bytes(4));
        $this->_user = new User([
            'username' => 'market_auction_' . $suffix,
            'password_hash' => Yii::$app->security->generatePasswordHash(bin2hex(random_bytes(16))),
            'auth_key' => Yii::$app->security->generateRandomString(),
            'role' => User::ROLE_MANAGER,
            'status' => User::STATUS_ACTIVE,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $I->assertTrue($this->_user->save(false));

        foreach ([[(int) $this->_user->id, 0], [null, 1]] as [$userId, $isCpu]) {
            $team = new Team([
                'name' => "Auction $isCpu $suffix",
                'user_id' => $userId,
                'is_cpu' => $isCpu,
                'is_active' => 1,
                'budget' => 10_000_000,
                'country_code' => 'IT',
            ]);
            $I->assertTrue($team->save(false));
            $this->_teams[] = $team;
        }

        $player = new Player(['team_id' => null, 'name' => "Auctioned $suffix", 'position' => 'DF', 'age' => 25]);
        $I->assertTrue($player->save(false));
        $this->_playerId = (int) $player->id;

        $entry = new PlayerPool([
            'player_id' => $this->_playerId,
            'asking_fee' => 1_000_000,
            'salary_ask' => 100_000,
            'available_since' => $now - 3600,
            'expires_at' => $now + 3600,
        ]);
        $I->assertTrue($entry->save(false));
        $this->_poolId = (int) $entry->id;

        $I->amLoggedInAs($this->_user);
    }

    public function _after(): void
    {
        MarketBid::deleteAll(['market_ref_id' => $this->_poolId]);
        PlayerPool::deleteAll(['id' => $this->_poolId]);
        Player::deleteAll(['id' => $this->_playerId]);
        foreach ($this->_teams as $team) {
            $team->delete();
        }
        $this->_teams = [];
        $this->_user?->delete();
    }

    public function highestBidIsShownAndABeatenBidIsHighlighted(FunctionalTester $I): void
    {
        $this->openMarket($I);
        $I->dontSee('Highest bid');

        $this->bid(0, 1_000_000);
        $this->openMarket($I);
        $I->see('Highest bid: €1.000.000');
        $I->see('Yours is the highest bid');
        $I->dontSeeElement('.market-offer-outbid');

        $this->bid(1, 1_200_000);
        $this->openMarket($I);
        $I->see('Highest bid: €1.200.000');
        $I->dontSee('Yours is the highest bid');
        $I->seeElement('.market-offer-outbid');
        $I->seeElement('button', ['data-suggested-bid' => '1212000']);
    }

    public function bidBelowTheAskingFeeIsRefused(FunctionalTester $I): void
    {
        $this->openMarket($I);
        $I->seeElement('button', ['data-min-bid' => '1000000']);

        foreach ([1, 999_999] as $amount) {
            $this->postBid($I, $amount);
            $I->assertSame(0, (int) MarketBid::find()->where(['market_ref_id' => $this->_poolId])->count());
            // The message is a toast: it is in the page script, not in the visible text.
            $this->openMarket($I);
            $I->seeInSource('The minimum bid for');
        }

        $this->postBid($I, 1_000_000);
        $I->assertSame(1_000_000, $this->ownBid());

        // Lowering an existing bid below the minimum leaves it as it was.
        $this->postBid($I, 500_000);
        $I->assertSame(1_000_000, $this->ownBid());
    }

    private function postBid(FunctionalTester $I, int $amount): void
    {
        $I->sendAjaxPostRequest(
            \yii\helpers\Url::to(['/transfer/sign-free-agent', 'id' => $this->_poolId]),
            ['offered_fee' => $amount]
        );
    }

    private function ownBid(): int
    {
        return (int) MarketBid::find()
            ->select('bid_amount')
            ->where(['market_ref_id' => $this->_poolId, 'team_id' => (int) $this->_teams[0]->id])
            ->scalar();
    }

    private function openMarket(FunctionalTester $I): void
    {
        $I->amOnRoute('transfer/market', ['type' => 'free']);
        $I->seeResponseCodeIsSuccessful();
    }

    private function bid(int $teamIndex, int $amount): void
    {
        $now = time();
        Yii::$app->db->createCommand()->insert('{{%market_bid}}', [
            'team_id' => (int) $this->_teams[$teamIndex]->id,
            'market_type' => MarketBid::TYPE_TRANSFER_MARKET,
            'market_ref_id' => $this->_poolId,
            'bid_amount' => $amount,
            'status' => MarketBid::STATUS_PENDING,
            'expires_at' => $now + 3600,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();
    }
}
