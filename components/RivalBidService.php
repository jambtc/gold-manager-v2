<?php

declare(strict_types=1);

namespace app\components;

use app\models\NewsItem;
use app\models\Player;
use app\models\PlayerPool;
use app\models\Team;
use app\models\Transfer;
use yii\db\Expression;
use Yii;

/**
 * SIP-0104: market pressure, rival bidding, and flash opportunities.
 *
 * All public methods are static and silent — they never throw.
 */
final class RivalBidService
{
    /**
     * Call after a player is listed on the transfer market.
     * Sets interested_clubs and an optional initial rival_bid_amount.
     */
    public static function onPlayerListed(Transfer $transfer): void
    {
        try {
            $interested = self::computeInterest($transfer);
            $transfer->interested_clubs = $interested;

            if ($interested > 0 && ($transfer->asking_fee ?: $transfer->fee) > 0) {
                $ask = (int) ($transfer->asking_fee ?: $transfer->fee);
                // Initial rival bid: 60–80% of asking fee (AI is cautious)
                $factor = 0.60 + (mt_rand(0, 20) / 100);
                $transfer->rival_bid_amount = (int) round($ask * $factor);
            }

            $transfer->save(false, ['interested_clubs', 'rival_bid_amount', 'updated_at']);
            TransferNotificationService::notifySellerInterest($transfer);
        } catch (\Throwable) {}
    }

    /**
     * Call after a human places or updates an offer.
     * With probability based on interested_clubs, AI counter-bids above the human offer.
     * If it does, notifies the human buyer that they've been outbid.
     */
    public static function maybeCounterBid(Transfer $transfer, int $humanBid, int $humanUserId): void
    {
        try {
            if ((int) $transfer->interested_clubs <= 0) {
                return;
            }

            // Probability: 20% per interested club, max 70%
            $chance = min(70, (int) $transfer->interested_clubs * 20);
            if (mt_rand(1, 100) > $chance) {
                return;
            }

            // Counter-bid: 3–12% above the human offer, capped at 1.25× asking fee
            $bump = 1.03 + (mt_rand(0, 9) / 100);
            $cap  = (int) (((int) ($transfer->asking_fee ?: $transfer->fee)) * 1.25);
            $rival = min((int) round($humanBid * $bump), $cap);

            if ($rival <= $humanBid) {
                return;
            }

            $transfer->rival_bid_amount = $rival;
            $transfer->save(false, ['rival_bid_amount', 'updated_at']);

            self::notifyOutbid($humanUserId, $transfer, $rival);
        } catch (\Throwable) {}
    }

    /**
     * Notify a user that their offer has been beaten by a rival club.
     */
    public static function notifyOutbid(int $userId, Transfer $transfer, int $rivalAmount): void
    {
        UserLanguage::run($userId, static fn () => self::sendOutbid($userId, $transfer, $rivalAmount));
    }

    private static function sendOutbid(int $userId, Transfer $transfer, int $rivalAmount): void
    {
        try {
            $player = Player::findOne($transfer->player_id);
            $playerName = $player->name ?? Yii::t('app', 'Unknown player');
            $rivalFmt = '€' . number_format($rivalAmount, 0, ',', '.');

            NotificationService::notify(
                $userId,
                NewsItem::CAT_TRANSFER,
                '⚡',
                Yii::t('app', 'Outbid on {player}', ['player' => $playerName]),
                Yii::t('app', 'A rival club has bid {amount}. Raise your offer to stay in the race.', ['amount' => $rivalFmt]),
                Yii::$app->urlManager->createUrl(['/transfer/market', 'tab' => 'offers']),
                2,
                Yii::t('app', '⚡ Outbid! A rival offered {amount} for {player}. Raise your offer to stay in the race.', [
                    'amount' => $rivalFmt,
                    'player' => $playerName,
                ])
            );
        } catch (\Throwable) {}
    }

    /**
     * Generate flash opportunities from the player pool.
     * Keeps 2–3 active flash entries at any time (2–12 h window).
     * Call from economy cron or orchestrator.
     */
    public static function generateFlashOpportunities(): void
    {
        try {
            $now = time();

            // Expire old flash entries
            PlayerPool::updateAll(['is_flash' => 0], ['and', ['is_flash' => 1], ['<', 'expires_at', $now]]);

            // Count active flash entries
            $activeFlash = (int) PlayerPool::find()
                ->where(['is_flash' => 1])
                ->andWhere(['>', 'expires_at', $now])
                ->count();

            $target  = (int) (getenv('GM_FLASH_SLOTS') ?: 2);
            $needed  = max(0, $target - $activeFlash);
            if ($needed === 0) {
                return;
            }

            // Pick non-flash, non-expired pool players with above-average skill as candidates
            $candidates = PlayerPool::find()
                ->alias('pp')
                ->innerJoin(['p' => \app\models\Player::tableName()], 'p.id = pp.player_id')
                ->where(['pp.is_flash' => 0])
                ->andWhere(['>', 'pp.expires_at', $now])
                ->andWhere(['>=', 'p.general_skill', 60])
                ->orderBy(new Expression('RAND()'))
                ->limit($needed)
                ->all();

            foreach ($candidates as $pp) {
                $hours = mt_rand(2, 12);
                $pp->is_flash    = 1;
                $pp->expires_at  = $now + $hours * 3600;
                $pp->save(false, ['is_flash', 'expires_at']);
            }
        } catch (\Throwable) {}
    }

    // -------------------------------------------------------------------------

    /**
     * Compute interested_clubs (0–4) based on player value and quality.
     */
    public static function computeInterest(Transfer $transfer): int
    {
        try {
            $player = Player::findOne($transfer->player_id);
            if (!$player) {
                return 0;
            }

            $overall = (int) $player->getNaturalOverall();

            // Natural-role OVR is the canonical player strength. general_skill
            // undervalues specialists, especially goalkeepers.
            if ($overall >= 80) {
                return mt_rand(3, 4);
            }
            if ($overall >= 68) {
                return mt_rand(2, 3);
            }
            if ($overall >= 55) {
                return mt_rand(1, 2);
            }
            if ($overall >= 45) {
                return mt_rand(0, 1);
            }
            return 0;
        } catch (\Throwable) {
            return 0;
        }
    }
}
