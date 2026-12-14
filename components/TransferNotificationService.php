<?php

declare(strict_types=1);

namespace app\components;

use app\models\NewsItem;
use app\models\Player;
use app\models\Team;
use app\models\Transfer;
use app\models\TransferOffer;
use Yii;

final class TransferNotificationService
{
    private const SELLER_MARKET_URL = '/transfer/market?tab=mine';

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
            NotificationService::notify(
                (int) $seller->user_id,
                NewsItem::CAT_TRANSFER,
                '↩',
                Yii::t('app', 'Offer withdrawn for {name}', ['name' => $player->name]),
                Yii::t('app', '{team} no longer has enough budget and withdrew the offer.', [
                    'team' => $buyer?->name ?? Yii::t('app', 'The bidding club'),
                ]),
                self::SELLER_MARKET_URL,
                1
            );
        }

        if ($buyer?->user_id) {
            NotificationService::notify(
                (int) $buyer->user_id,
                NewsItem::CAT_TRANSFER,
                '↩',
                Yii::t('app', 'Offer withdrawn for {name}', ['name' => $player->name]),
                Yii::t('app', 'Your offer was withdrawn because the club budget no longer covers €{amount}.', [
                    'amount' => number_format((int) $offer->offered_fee, 0, ',', '.'),
                ]),
                '/transfer/market?tab=offers',
                1
            );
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

    /** @param callable(int, Player):void $callback */
    private static function withSeller(Transfer $transfer, callable $callback): void
    {
        try {
            $seller = $transfer->fromTeam ?: Team::findOne((int) $transfer->from_team_id);
            $player = $transfer->player ?: Player::findOne((int) $transfer->player_id);
            if (!$seller?->user_id || !$player) {
                return;
            }
            $callback((int) $seller->user_id, $player);
        } catch (\Throwable $e) {
            Yii::warning('Transfer seller notification failed: ' . $e->getMessage(), __METHOD__);
        }
    }
}
