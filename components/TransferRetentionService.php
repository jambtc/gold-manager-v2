<?php

declare(strict_types=1);

namespace app\components;

use app\models\Transfer;
use app\models\TransferOffer;
use Yii;

/**
 * SIP-0311: prunes resolved transfer-market rows past the retention window.
 * Active rows (listed/bid_made transfers, pending offers) are never touched —
 * only terminal states older than the window are removed. transfer_offer rows
 * cascade-delete automatically when their parent transfer is pruned; the
 * separate offer sweep below only catches offers whose transfer is still
 * active (e.g. a rejected bid on a listing someone else still has up).
 */
class TransferRetentionService
{
    public static function retentionDays(): int
    {
        return max(1, (int) (getenv('GM_TRANSFER_RETENTION_DAYS') ?: 90));
    }

    private const TRANSFER_TERMINAL_STATUSES = [
        Transfer::STATUS_ACCEPTED,
        Transfer::STATUS_REJECTED,
        Transfer::STATUS_COMPLETED,
        Transfer::STATUS_CANCELLED,
        Transfer::STATUS_EXPIRED,
    ];

    private const OFFER_TERMINAL_STATUSES = [
        TransferOffer::STATUS_ACCEPTED,
        TransferOffer::STATUS_REJECTED,
        TransferOffer::STATUS_WITHDRAWN,
    ];

    /**
     * @return array{transfersDeleted:int, offersDeleted:int}
     */
    public static function pruneExpired(bool $dryRun = false): array
    {
        $cutoff = time() - self::retentionDays() * 86400;

        $transferQuery = Transfer::find()
            ->alias('t')
            ->where(['t.status' => self::TRANSFER_TERMINAL_STATUSES])
            ->andWhere(['<', 't.resolved_at', $cutoff])
            ->andWhere(['not', ['t.resolved_at' => null]]);
        $transfersDeleted = (int) (clone $transferQuery)->count();

        $offerQuery = TransferOffer::find()
            ->alias('o')
            ->where(['o.status' => self::OFFER_TERMINAL_STATUSES])
            ->andWhere(['<', 'o.updated_at', $cutoff]);
        $offersDeleted = (int) (clone $offerQuery)->count();

        if (!$dryRun) {
            if ($transfersDeleted > 0) {
                Transfer::deleteAll(['and',
                    ['status' => self::TRANSFER_TERMINAL_STATUSES],
                    ['<', 'resolved_at', $cutoff],
                    ['not', ['resolved_at' => null]],
                ]);
            }
            if ($offersDeleted > 0) {
                TransferOffer::deleteAll(['and',
                    ['status' => self::OFFER_TERMINAL_STATUSES],
                    ['<', 'updated_at', $cutoff],
                ]);
            }
        }

        return ['transfersDeleted' => $transfersDeleted, 'offersDeleted' => $offersDeleted];
    }
}
