<?php

declare(strict_types=1);

namespace app\commands;

use yii\console\Controller;

/**
 * SIP-0139: Market commands — auction resolution.
 */
class MarketController extends Controller
{
    /**
     * Resolve all expired market auctions (transfer-market, staff, sponsor).
     * Idempotent: safe to re-run; already-resolved bids are skipped.
     *
     * Usage: ./yii market/resolve-expired-auctions
     */
    public function actionResolveExpiredAuctions(): int
    {
        return \Yii::$app->runAction('economy/resolve-market-auctions', []);
    }
}
