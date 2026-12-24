<?php

declare(strict_types=1);

namespace app\components;

use app\models\MarketBid;
use app\models\NewsItem;
use app\models\Player;
use app\models\PlayerPool;
use app\models\Team;
use app\models\Transfer;
use app\models\TransferOffer;
use Yii;
use yii\helpers\Html;

final class TransferNotificationService
{
    private const SELLER_MARKET_URL = '/transfer/market?tab=mine';
    private const BUYER_MARKET_URL = '/transfer/market?tab=offers';

    /** SIP-0302: how a bid on a free-agent auction ended. */
    public const AUCTION_WON = 'won';
    public const AUCTION_OUTBID = 'outbid';
    public const AUCTION_NO_BUDGET = 'no_budget';
    public const AUCTION_UNAVAILABLE = 'unavailable';
    public const AUCTION_ERROR = 'error';

    public static function notifySellerInterest(Transfer $transfer): void
    {
        $clubs = max(0, (int) $transfer->interested_clubs);
        if ($clubs === 0) {
            return;
        }

        self::withSeller($transfer, static function (int $userId, Player $player) use ($clubs): void {
            NotificationService::notify(
                $userId,
                NewsItem::CAT_TRANSFER,
                '👀',
                Yii::t('app', 'Interest in {name}', ['name' => $player->name]),
                Yii::t('app', '{count} club(s) are monitoring your listing.', ['count' => $clubs]),
                self::SELLER_MARKET_URL,
                1,
                Yii::t('app', '👀 {count} club(s) are interested in {name}.', [
                    'count' => $clubs,
                    'name' => $player->name,
                ])
            );
        });
    }

    public static function notifySellerOffer(Transfer $transfer, Team $buyer, int $amount, bool $isUpdate = false): void
    {
        self::withSeller($transfer, static function (int $userId, Player $player) use ($transfer, $buyer, $amount, $isUpdate): void {
            $isLoan = $transfer->transfer_type === Transfer::TYPE_LOAN;
            $formatted = number_format(max(0, $amount), 0, ',', '.');
            $expires = date('d/m/Y H:i', (int) $transfer->expires_at);
            $title = match (true) {
                $isLoan && $isUpdate => Yii::t('app', 'Loan offer updated for {name}', ['name' => $player->name]),
                $isLoan => Yii::t('app', 'Loan offer received for {name}', ['name' => $player->name]),
                $isUpdate => Yii::t('app', 'Purchase offer updated for {name}', ['name' => $player->name]),
                default => Yii::t('app', 'Purchase offer received for {name}', ['name' => $player->name]),
            };
            $body = $isLoan
                ? Yii::t('app', '{team} offered a loan fee of €{amount}. Listing expires {date}.', [
                    'team' => $buyer->name,
                    'amount' => $formatted,
                    'date' => $expires,
                ])
                : Yii::t('app', '{team} offered €{amount}. Listing expires {date}.', [
                    'team' => $buyer->name,
                    'amount' => $formatted,
                    'date' => $expires,
                ]);
            NotificationService::notify(
                $userId,
                NewsItem::CAT_TRANSFER,
                '📬',
                $title,
                $body,
                self::SELLER_MARKET_URL,
                1,
                Yii::t('app', 'New market offer: {team} offered €{amount} for {name}. Expires {date}.', [
                    'team' => $buyer->name,
                    'amount' => $formatted,
                    'name' => $player->name,
                    'date' => $expires,
                ])
            );
        });
    }

    public static function notifySellerCompleted(Transfer $transfer): void
    {
        self::withSeller($transfer, static function (int $userId, Player $player) use ($transfer): void {
            $isLoan = $transfer->transfer_type === Transfer::TYPE_LOAN;
            $amount = number_format(max(0, (int) $transfer->fee), 0, ',', '.');
            $buyer = $transfer->toTeam?->name ?? Yii::t('app', 'another club');
            $title = $isLoan
                ? Yii::t('app', 'Loan completed: {name}', ['name' => $player->name])
                : Yii::t('app', 'Player sold: {name}', ['name' => $player->name]);
            $body = $isLoan
                ? Yii::t('app', '{name} joined {team} on loan for €{amount}.', ['name' => $player->name, 'team' => $buyer, 'amount' => $amount])
                : Yii::t('app', '{name} was sold to {team} for €{amount}.', ['name' => $player->name, 'team' => $buyer, 'amount' => $amount]);

            NotificationService::notify(
                $userId,
                NewsItem::CAT_TRANSFER,
                $isLoan ? '↗' : '💸',
                $title,
                $body,
                self::SELLER_MARKET_URL,
                1,
                $body
            );
        });
    }

    public static function notifyBudgetWithdrawal(
        TransferOffer $offer,
        ?Team $buyer,
        Transfer $transfer
    ): void {
        /** @var Player|null $player */
        $player = Player::findOne((int) $offer->player_id);
        /** @var Team|null $seller */
        $seller = Team::findOne((int) $offer->to_team_id);
        if (!$player) {
            return;
        }

        if ($seller?->user_id) {
            UserLanguage::run((int) $seller->user_id, static fn () => NotificationService::notify(
                (int) $seller->user_id,
                NewsItem::CAT_TRANSFER,
                '↩',
                Yii::t('app', 'Offer withdrawn for {name}', ['name' => $player->name]),
                Yii::t('app', '{team} no longer has enough budget and withdrew the offer.', [
                    'team' => $buyer->name ?? Yii::t('app', 'The bidding club'),
                ]),
                self::SELLER_MARKET_URL,
                1
            ));
        }

        if ($buyer?->user_id) {
            UserLanguage::run((int) $buyer->user_id, static fn () => NotificationService::notify(
                (int) $buyer->user_id,
                NewsItem::CAT_TRANSFER,
                '↩',
                Yii::t('app', 'Offer withdrawn for {name}', ['name' => $player->name]),
                Yii::t('app', 'Your offer was withdrawn because the club budget no longer covers €{amount}.', [
                    'amount' => number_format((int) $offer->offered_fee, 0, ',', '.'),
                ]),
                '/transfer/market?tab=offers',
                1
            ));
        }
    }

    public static function notifySellerExpired(Transfer $transfer): void
    {
        self::withSeller($transfer, static function (int $userId, Player $player) use ($transfer): void {
            $isLoan = $transfer->transfer_type === Transfer::TYPE_LOAN;
            $title = $isLoan
                ? Yii::t('app', 'Loan listing expired: {name}', ['name' => $player->name])
                : Yii::t('app', 'Sale listing expired: {name}', ['name' => $player->name]);
            $body = $isLoan
                ? Yii::t('app', 'No loan was completed. {name} remains at your club.', ['name' => $player->name])
                : Yii::t('app', 'No sale was completed. {name} remains at your club.', ['name' => $player->name]);

            NotificationService::notify(
                $userId,
                NewsItem::CAT_TRANSFER,
                '⌛',
                $title,
                $body,
                self::SELLER_MARKET_URL,
                1,
                $body
            );
        });
    }

    /** SIP-0302: the club that led a free-agent auction has just been overtaken. */
    public static function notifyAuctionOutbid(MarketBid $overtaken, MarketBid $leader): void
    {
        try {
            $recipient = self::bidder($overtaken);
            $entry = PlayerPool::findOne((int) $leader->market_ref_id);
            $player = $entry?->player;
            if ($recipient === null || $entry === null || $player === null) {
                return;
            }
            [$userId, $lang] = $recipient;
            $title = Yii::t('app', 'Outbid on {player}', ['player' => $player->name], $lang);
            $body = Yii::t('app', 'New highest bid: €{amount}. Yours: €{own}. The auction ends on {date}: raise your bid to stay in the race.', [
                'amount' => self::money((int) $leader->bid_amount),
                'own' => self::money((int) $overtaken->bid_amount),
                'date' => date('d/m/Y H:i', (int) $entry->expires_at),
            ], $lang);
            NotificationService::notify(
                $userId,
                NewsItem::CAT_TRANSFER,
                '⚡',
                $title,
                $body,
                self::BUYER_MARKET_URL,
                2,
                Html::encode('⚡ ' . $title . "\n" . $body)
            );
        } catch (\Throwable $e) {
            Yii::warning('Auction outbid notification failed: ' . $e->getMessage(), __METHOD__);
        }
    }

    /** SIP-0302: free-agent auction closed, won or lost, always with the reason. */
    public static function notifyAuctionClosed(MarketBid $bid, ?Player $player, string $result, ?MarketBid $winner): void
    {
        try {
            $recipient = self::bidder($bid);
            if ($recipient === null) {
                return;
            }
            [$userId, $lang] = $recipient;
            $won = $result === self::AUCTION_WON;
            $name = self::auctionPlayerName($bid, $player, $lang);
            $title = $won
                ? Yii::t('app', 'Auction won: {name}', ['name' => $name], $lang)
                : Yii::t('app', 'Auction lost: {name}', ['name' => $name], $lang);
            $body = $won
                ? Yii::t('app', 'Signed for €{amount}.', ['amount' => self::money((int) $bid->bid_amount)], $lang)
                : self::auctionLostReason($result, $winner, $lang);
            NotificationService::notify(
                $userId,
                NewsItem::CAT_TRANSFER,
                $won ? '🏁' : '❌',
                $title,
                $body,
                self::BUYER_MARKET_URL,
                1,
                Html::encode(($won ? '✅ ' : '❌ ') . $title . "\n" . $body)
            );
        } catch (\Throwable $e) {
            Yii::warning('Auction result notification failed: ' . $e->getMessage(), __METHOD__);
        }
    }

    /** Text stored on the bid and shown in the manager's auction history. */
    public static function auctionNote(MarketBid $bid, ?Player $player, string $result, ?MarketBid $winner): string
    {
        $lang = self::bidder($bid)[1] ?? null;
        $name = self::auctionPlayerName($bid, $player, $lang);

        return $result === self::AUCTION_WON
            ? $name
            : $name . ' - ' . self::auctionLostReason($result, $winner, $lang);
    }

    private static function auctionLostReason(string $result, ?MarketBid $winner, ?string $lang): string
    {
        return match ($result) {
            self::AUCTION_OUTBID => Yii::t('app', '{team} won with a bid of €{amount}.', [
                'team' => $winner->team->name ?? Yii::t('app', 'another club', [], $lang),
                'amount' => self::money((int) ($winner->bid_amount ?? 0)),
            ], $lang),
            self::AUCTION_NO_BUDGET => Yii::t('app', 'When the auction closed, your budget no longer covered the bid.', [], $lang),
            self::AUCTION_UNAVAILABLE => Yii::t('app', 'Player no longer available.', [], $lang),
            default => Yii::t('app', 'The signing could not be completed because of a system error.', [], $lang),
        };
    }

    private static function auctionPlayerName(MarketBid $bid, ?Player $player, ?string $lang): string
    {
        return $player !== null
            ? (string) $player->name
            : Yii::t('app', 'Auction #{id}', ['id' => (string) (int) $bid->market_ref_id], $lang);
    }

    /** @return array{int,string}|null user id and language of the manager behind a bid */
    private static function bidder(MarketBid $bid): ?array
    {
        $userId = (int) ($bid->team->user_id ?? 0);
        if ($userId <= 0) {
            return null;
        }
        return [$userId, UserLanguage::of($userId)];
    }

    private static function money(int $amount): string
    {
        return number_format(max(0, $amount), 0, ',', '.');
    }

    /** @param callable(int, Player):void $callback */
    private static function withSeller(Transfer $transfer, callable $callback): void
    {
        try {
            $seller = $transfer->fromTeam ?: Team::findOne((int) $transfer->from_team_id);
            $player = $transfer->player ?: Player::findOne((int) $transfer->player_id);
            if (!$seller?->user_id || !$player) {
                return;
            }
            $userId = (int) $seller->user_id;
            UserLanguage::run($userId, static fn () => $callback($userId, $player));
        } catch (\Throwable $e) {
            Yii::warning('Transfer seller notification failed: ' . $e->getMessage(), __METHOD__);
        }
    }
}
