<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Team|null $team */
/** @var array<int,array<string,mixed>> $marketRows */
/** @var app\models\TransferOffer[] $myOffersSent */
/** @var app\models\TransferOffer[] $myOfferHistory */
/** @var int $offerHistoryTotal */
/** @var int $offerHistoryPage */
/** @var int $offerHistoryPages */
/** @var app\models\TransferOffer[] $incomingOffers */
/** @var array<int,int> $incomingOfferCountByTransfer */
/** @var array<int, app\models\MarketBid> $marketBidMap */
/** @var array<int,int> $auctionHighestBids highest pending bid by pool entry id */
/** @var app\models\MarketBid[] $myAuctionBids */
/** @var app\models\MarketBid[] $resolvedAuctionBids */
/** @var int $auctionHistoryTotal */
/** @var int $auctionHistoryPage */
/** @var int $auctionHistoryPages */
/** @var array<int, app\models\TransferOffer> $myTransferOfferMap */
/** @var int $scoutMinDays */
/** @var app\components\PlayerValuator $valuator */
/** @var string $q */
/** @var string $pos */
/** @var int $minOverall */
/** @var string $listingType */
/** @var app\models\Transfer[] $myListings */
/** @var app\models\Transfer[] $myListingsHistory */
/** @var int $historyTotal */
/** @var int $historyPage */
/** @var int $historyPages */
/** @var bool $windowOpen */
/** @var int $nextOpenAt */
/** @var array{type:string, isOpen:bool, open_at:int, close_at:int}|null $windowBounds */
/** @var int $pendingCount */
/** @var string $activeTab */
/** @var int $perPage */
/** @var int $marketTotal */
/** @var int $marketPage */
/** @var int $marketPages */

use app\models\Transfer;
use app\models\TransferOffer;
use app\assets\TransferMarketAsset;
use app\components\FixtureViewHelper;
use app\components\FreeAgentAuctionService;
use app\components\PlayerAttributeHelper;
use app\components\UiIconHelper;
use yii\helpers\Html;
use yii\helpers\Url;

$this->title = Yii::t('app', 'Transfer Market');
$this->params['breadcrumbs'][] = $this->title;
TransferMarketAsset::register($this);

$backUrl = Url::to([
    '/transfer/market',
    'q' => $q,
    'pos' => $pos,
    'min_ovr' => $minOverall,
    'type' => $listingType,
    'tab' => $activeTab,
]);
$footLbl = static fn(string $f): string => match ($f) {
    'R' => Yii::t('app', 'Right foot'),
    'L' => Yii::t('app', 'Left foot'),
    'LR' => Yii::t('app', 'Amb.'),
    default => $f,
};
$pagerUrl = static function (array $extra = []) use ($q, $pos, $minOverall, $listingType, $activeTab): string {
    return Url::to(array_merge([
        '/transfer/market',
        'q' => $q,
        'pos' => $pos,
        'min_ovr' => $minOverall,
        'type' => $listingType,
        'tab' => $activeTab,
    ], $extra));
};

$marketNow = time();
$marketOfferUrgencyWindow = 6 * 3600;
$marketMoney = static fn(int $amount): string => '€' . number_format($amount, 0, ',', '.');

// Offerte inviate ancora aperte su cui un club rivale ha rilanciato.
$marketOutbidOffers = array_values(array_filter($myOffersSent, static function (TransferOffer $offer) use ($marketNow): bool {
    $rival = (int) ($offer->transfer?->rival_bid_amount ?? 0);
    return $offer->status === TransferOffer::STATUS_PENDING
        && $offer->player !== null
        && $offer->transfer !== null
        && $rival > (int) $offer->offered_fee
        && (!$offer->expires_at || (int) $offer->expires_at > $marketNow);
}));

// Aste svincolati ancora aperte in cui la nostra offerta non e' piu' la piu' alta.
$marketOutbidAuctions = [];
foreach ($myAuctionBids as $urgentBid) {
    $urgentRefId = (int) $urgentBid->market_ref_id;
    if ((int) $urgentBid->bid_amount >= (int) ($auctionHighestBids[$urgentRefId] ?? 0)) {
        continue;
    }
    $urgentPool = \app\models\PlayerPool::findOne($urgentRefId);
    if (!$urgentPool || (int) $urgentPool->expires_at <= $marketNow) {
        continue;
    }
    $marketOutbidAuctions[] = ['bid' => $urgentBid, 'pool' => $urgentPool];
}

// Inserzioni proprie con offerte concrete che scadono entro la finestra di urgenza.
$marketExpiringListings = array_values(array_filter($myListings, static function (Transfer $listing) use ($incomingOfferCountByTransfer, $marketNow, $marketOfferUrgencyWindow): bool {
    $remaining = (int) $listing->expires_at - $marketNow;
    return $listing->player !== null
        && ($incomingOfferCountByTransfer[(int) $listing->id] ?? 0) > 0
        && $remaining > 0
        && $remaining <= $marketOfferUrgencyWindow;
}));

$hasMarketUrgent = $marketOutbidOffers !== [] || $marketOutbidAuctions !== [] || $marketExpiringListings !== [];
?>

<div class="transfer-market">
    <div class="d-flex align-items-center justify-content-between mb-4 flex-wrap gap-3">
        <div>
            <h1 class="h3 fw-black mb-0"><?= Yii::t('app', 'Transfer Market') ?></h1>
            <p class="text-muted-gm mb-0">
                <?= (int) $marketTotal ?> <?= Yii::t('app', 'players in single list') ?>
            </p>
        </div>
        <div class="d-flex align-items-center gap-2">
            <?php if ($team): ?>
                <div class="gm-card py-2 px-3 text-end" style="min-width:170px">
                    <div class="text-gold fw-black fs-5">€<?= number_format((int) $team->budget, 0, ',', '.') ?></div>
                    <div class="text-muted-gm" style="font-size:.7rem"><?= Yii::t('app', 'Available budget') ?></div>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($hasMarketUrgent): ?>
    <section class="gm-card market-urgent mb-4" aria-labelledby="market-urgent-title">
        <h2 class="market-urgent-title" id="market-urgent-title">
            <i class="bi bi-lightning-fill" aria-hidden="true"></i> <?= Yii::t('app', 'You have been outbid or an offer is about to expire') ?>
        </h2>

        <?php foreach ($marketOutbidOffers as $outbidOffer):
            $ooPlayer = $outbidOffer->player;
            $ooTransfer = $outbidOffer->transfer;
            $ooTeam = $outbidOffer->toTeam;
            $ooIsLoan = $ooTransfer->transfer_type === Transfer::TYPE_LOAN;
            $ooRivalAmount = (int) ($ooTransfer->rival_bid_amount ?? 0);
            $ooRaiseIncrement = max(1000, (int) round($ooRivalAmount * 0.01, -3));
            $ooSuggestedRaise = $ooRivalAmount + $ooRaiseIncrement;
        ?>
        <div class="market-urgent-row">
            <div class="market-urgent-who">
                <?= UiIconHelper::renderPositionBadge((string) $ooPlayer->position, true, 10, 'font-size:.72rem;padding:.1rem .36rem') ?>
                <div>
                    <div class="market-urgent-name"><?= Html::encode($ooPlayer->name) ?></div>
                    <div class="market-urgent-meta">
                        <?= $ooIsLoan ? Yii::t('app', 'Loan') : Yii::t('app', 'Sale') ?>
                        · <?= $ooTeam ? Html::encode($ooTeam->name) : Yii::t('app', 'Unknown club') ?>
                        <?php if ($outbidOffer->expires_at): ?>
                            · <span class="auction-countdown market-urgent-countdown" data-expires="<?= (int) $outbidOffer->expires_at ?>" data-prefix="<?= Html::encode(Yii::t('app', 'expires in')) ?> ">--</span>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <div class="market-urgent-bid">
                <div class="market-urgent-mine"><?= Yii::t('app', 'Your bid') ?>: <?= $marketMoney((int) $outbidOffer->offered_fee) ?></div>
                <div class="market-urgent-rival"><i class="bi bi-lightning-fill" aria-hidden="true"></i> <?= Yii::t('app', 'Rival bid') ?>: <?= $marketMoney($ooRivalAmount) ?></div>
            </div>
            <button type="button" class="btn btn-gold btn-sm js-bid-open"
                    data-player="<?= Html::encode($ooPlayer->name) ?>"
                    data-action="<?= Html::encode(Url::to(['/transfer/make-offer', 'id' => (int) $ooTransfer->id])) ?>"
                    data-ask="<?= (int) ($ooTransfer->asking_fee ?: $ooTransfer->fee) ?>"
                    data-type="<?= Html::encode($ooIsLoan ? Yii::t('app', 'Loan') : Yii::t('app', 'Sale')) ?>"
                    data-current-bid="<?= (int) $outbidOffer->offered_fee ?>"
                    data-suggested-bid="<?= $ooSuggestedRaise ?>">
                <i class="bi bi-arrow-up-circle" aria-hidden="true"></i> <?= Yii::t('app', 'Raise') ?>
            </button>
        </div>
        <?php endforeach; ?>

        <?php foreach ($marketOutbidAuctions as $outbidAuction):
            $outbidBid = $outbidAuction['bid'];
            $obPool = $outbidAuction['pool'];
            $obPlayer = $obPool->player;
            $obPlayerName = $obPlayer?->name ?: Yii::t('app', 'Auction #{id}', ['id' => (int) $outbidBid->market_ref_id]);
            $obPosition = $obPlayer?->position ?: 'MF';
            $obHighestBid = (int) ($auctionHighestBids[(int) $outbidBid->market_ref_id] ?? 0);
            $obSuggestedRaise = max((int) ($obPool->asking_fee ?? 0), FreeAgentAuctionService::suggestedRaise($obHighestBid));
        ?>
        <div class="market-urgent-row">
            <div class="market-urgent-who">
                <?= UiIconHelper::renderPositionBadge((string) $obPosition, true, 10, 'font-size:.72rem;padding:.1rem .36rem') ?>
                <div>
                    <div class="market-urgent-name"><?= Html::encode($obPlayerName) ?></div>
                    <div class="market-urgent-meta">
                        <?= Yii::t('app', 'Free agent auction') ?>
                        · <span class="auction-countdown market-urgent-countdown" data-expires="<?= (int) $obPool->expires_at ?>" data-prefix="<?= Html::encode(Yii::t('app', 'expires in')) ?> ">--</span>
                    </div>
                </div>
            </div>
            <div class="market-urgent-bid">
                <div class="market-urgent-mine"><?= Yii::t('app', 'Your bid') ?>: <?= $marketMoney((int) $outbidBid->bid_amount) ?></div>
                <div class="market-urgent-rival"><i class="bi bi-lightning-fill" aria-hidden="true"></i> <?= Yii::t('app', 'Highest bid') ?>: <?= $marketMoney($obHighestBid) ?></div>
            </div>
            <button type="button" class="btn btn-gold btn-sm js-bid-open"
                    data-player="<?= Html::encode($obPlayerName) ?>"
                    data-action="<?= Html::encode(Url::to(['/transfer/sign-free-agent', 'id' => (int) $outbidBid->market_ref_id])) ?>"
                    data-ask="<?= (int) ($obPool->asking_fee ?? 0) ?>"
                    data-min-bid="<?= $obPool->minimumBid() ?>"
                    data-type="<?= Html::encode(Yii::t('app', 'Free agent auction')) ?>"
                    data-current-bid="<?= (int) $outbidBid->bid_amount ?>"
                    data-suggested-bid="<?= $obSuggestedRaise ?>">
                <i class="bi bi-arrow-up-circle" aria-hidden="true"></i> <?= Yii::t('app', 'Raise') ?>
            </button>
        </div>
        <?php endforeach; ?>

        <?php foreach ($marketExpiringListings as $expiringListing):
            $elPlayer = $expiringListing->player;
            $elConcreteOffers = (int) ($incomingOfferCountByTransfer[(int) $expiringListing->id] ?? 0);
        ?>
        <div class="market-urgent-row">
            <div class="market-urgent-who">
                <?= UiIconHelper::renderPositionBadge((string) $elPlayer->position, true, 10, 'font-size:.72rem;padding:.1rem .36rem') ?>
                <div>
                    <div class="market-urgent-name"><?= Html::encode($elPlayer->name) ?></div>
                    <div class="market-urgent-meta">
                        <?= Yii::t('app', 'Concrete offers') ?>: <?= $elConcreteOffers ?>
                        · <span class="auction-countdown market-urgent-countdown" data-expires="<?= (int) $expiringListing->expires_at ?>" data-prefix="<?= Html::encode(Yii::t('app', 'expires in')) ?> ">--</span>
                    </div>
                </div>
            </div>
            <div class="market-urgent-bid">
                <div class="market-urgent-mine"><?= Yii::t('app', 'Request') ?>: <?= $marketMoney((int) ($expiringListing->asking_fee ?: $expiringListing->fee)) ?></div>
            </div>
            <?= Html::a(
                '<i class="bi bi-envelope" aria-hidden="true"></i> ' . Yii::t('app', 'View offers'),
                ['/transfer/listing', 'id' => (int) $expiringListing->id],
                ['class' => 'btn btn-outline-secondary btn-sm', 'encode' => false]
            ) ?>
        </div>
        <?php endforeach; ?>
    </section>
    <?php endif; ?>

    <form method="get" action="<?= Html::encode(Url::to(['/transfer/market'])) ?>" class="gm-card py-3 px-4 mb-4 d-flex align-items-center gap-3 flex-wrap">
        <input type="hidden" name="tab" id="filter-tab" value="<?= Html::encode($activeTab) ?>">
        <div class="d-flex align-items-center gap-2 flex-grow-1" style="min-width:220px;background:rgba(255,255,255,.04);border:1px solid var(--border);border-radius:.6rem;padding:.5rem 1rem">
            <i class="bi bi-search text-muted-gm"></i>
            <input type="text" name="q" value="<?= Html::encode($q) ?>"
                   placeholder="<?= Yii::t('app', 'Search by name…') ?>"
                   class="bg-transparent border-0 text-white w-100"
                   style="outline:none;font-size:.9rem">
        </div>
        <?php $selStyle = 'background:#0f172a;border:1px solid var(--border);color:#fff;border-radius:.6rem;padding:.5rem .75rem;font-size:.85rem'; ?>
        <select name="pos" style="<?= $selStyle ?>">
            <option value="" <?= $pos === '' ? 'selected' : '' ?> style="background:#0f172a"><?= Yii::t('app', 'Role') ?></option>
            <option value="GK" <?= $pos === 'GK' ? 'selected' : '' ?> style="background:#0f172a">GK</option>
            <option value="DF" <?= $pos === 'DF' ? 'selected' : '' ?> style="background:#0f172a">DF</option>
            <option value="MF" <?= $pos === 'MF' ? 'selected' : '' ?> style="background:#0f172a">MF</option>
            <option value="WG" <?= $pos === 'WG' ? 'selected' : '' ?> style="background:#0f172a">WG</option>
            <option value="FW" <?= $pos === 'FW' ? 'selected' : '' ?> style="background:#0f172a">FW</option>
        </select>
        <input type="number" name="min_ovr" value="<?= $minOverall > 0 ? (int) $minOverall : '' ?>"
               min="0" max="99" inputmode="numeric"
               aria-label="<?= Html::encode(Yii::t('app', 'Minimum OVR')) ?>"
               title="<?= Html::encode(Yii::t('app', 'Minimum OVR')) ?>"
               placeholder="<?= Html::encode(Yii::t('app', 'Minimum OVR')) ?>"
               style="<?= $selStyle ?>;width:7.5rem">
        <select name="type" style="<?= $selStyle ?>">
            <option value="all"  <?= $listingType === 'all'  ? 'selected' : '' ?> style="background:#0f172a"><?= Yii::t('app', 'All') ?></option>
            <option value="free" <?= $listingType === 'free' ? 'selected' : '' ?> style="background:#0f172a"><?= Yii::t('app', 'Free agents') ?></option>
            <option value="sale" <?= $listingType === 'sale' ? 'selected' : '' ?> style="background:#0f172a"><?= Yii::t('app', 'For sale') ?></option>
            <option value="loan" <?= $listingType === 'loan' ? 'selected' : '' ?> style="background:#0f172a"><?= Yii::t('app', 'On loan') ?></option>
        </select>
        <button type="submit" class="btn btn-gold btn-sm px-4"><?= Yii::t('app', 'Filter') ?></button>
        <a href="<?= Html::encode(Url::to(['/transfer/market', 'tab' => $activeTab])) ?>" class="btn btn-outline-secondary btn-sm"><?= Yii::t('app', 'Reset') ?></a>
    </form>

    <?php
    $tabs = [
        'listed' => Yii::t('app', 'Transfer list'),
        'mine'   => Yii::t('app', 'My listings'),
        'offers' => Yii::t('app', 'My bids'),
    ];
    ?>
    <ul class="nav nav-tabs mb-4" role="tablist">
        <?php foreach ($tabs as $tabId => $tabLabel): ?>
        <li class="nav-item" role="presentation">
            <button class="nav-link <?= $activeTab === $tabId ? 'active' : '' ?>"
                    data-bs-toggle="tab"
                    data-bs-target="#<?= $tabId ?>"
                    data-tab-id="<?= $tabId ?>"
                    type="button"
                    onclick="document.getElementById('filter-tab').value='<?= $tabId ?>'">
                <?= Html::encode($tabLabel) ?>
                <?php
                $offersBadge = $pendingCount + count($myAuctionBids) + count($myOffersSent);
                $mineBadge   = count($myListings);
                if ($tabId === 'mine' && $mineBadge > 0):
                ?>
                <span style="display:inline-flex;align-items:center;justify-content:center;background:var(--gold);color:#000;border-radius:50%;font-size:.64rem;font-weight:900;width:18px;height:18px;margin-left:.3rem"><?= $mineBadge ?></span>
                <?php
                endif;
                if ($tabId === 'offers' && $offersBadge > 0):
                ?>
                <span style="display:inline-flex;align-items:center;justify-content:center;background:var(--accent-red);color:#fff;border-radius:50%;font-size:.64rem;font-weight:900;width:18px;height:18px;margin-left:.3rem"><?= $offersBadge ?></span>
                <?php endif; ?>
            </button>
        </li>
        <?php endforeach; ?>
    </ul>

    <div class="tab-content">
        <div class="tab-pane fade <?= $activeTab === 'listed' ? 'show active' : '' ?>" id="listed" role="tabpanel">
            <?php if (empty($marketRows)): ?>
                <div class="gm-card p-5 text-center">
                    <i class="bi bi-shop-window d-block mb-3 text-muted-gm" style="font-size:3rem;opacity:.4"></i>
                    <h3 class="text-white mb-2"><?= Yii::t('app', 'No players on the list') ?></h3>
                    <p class="text-muted-gm mb-0"><?= Yii::t('app', 'No items available on the market at the moment.') ?></p>
                </div>
            <?php else: ?>
                <div class="gm-card p-0 overflow-hidden">
                    <div class="table-responsive">
                        <table class="table-gm w-100 mb-0">
                            <thead>
                                <tr>
                                    <th><?= Yii::t('app', 'Pos') ?></th>
                                    <th><?= Yii::t('app', 'Player') ?></th>
                                    <th class="text-center">OVR</th>
                                    <th class="text-center"><?= Yii::t('app', 'Form') ?></th>
                                    <th class="text-center"><?= Yii::t('app', 'Fr.') ?></th>
                                    <th class="text-center"><?= Yii::t('app', 'Cond.') ?></th>
                                    <th><?= Yii::t('app', 'Team') ?></th>
                                    <th><?= Yii::t('app', 'Talents') ?></th>
                                    <th><?= Yii::t('app', 'Type') ?></th>
                                    <th><?= Yii::t('app', 'Expiry') ?></th>
                                    <th class="text-end"><?= Yii::t('app', 'Actions') ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($marketRows as $row): ?>
                                    <?php
                                    /** @var app\models\Player|null $p */
                                    $p = $row['player'] ?? null;
                                    if (!$p) { continue; }
                                    /** @var app\models\Transfer|null $transfer */
                                    $transfer = $row['transfer'] ?? null;
                                    /** @var app\models\PlayerPool|null $marketEntry */
                                    $marketEntry = $row['marketEntry'] ?? null;
                                    /** @var app\models\Team|null $sourceTeam */
                                    $sourceTeam = $row['team'] ?? null;
                                    $kind = (string) ($row['kind'] ?? 'listed');
                                    $isOwn = (bool) ($row['isOwn'] ?? false);
                                    $ask = (int) ($row['askingFee'] ?? 0);
                                    $salaryAsk = (int) ($row['salaryAsk'] ?? 0);
                                    $expiresAt = (int) ($row['expiresAt'] ?? 0);
                                    $interestedClubs = (int) ($row['interestedClubs'] ?? 0);
                                    $rivalBidAmount = $row['rivalBidAmount'] ?? null;
                                    $isFlash = (bool) ($row['isFlash'] ?? false);
                                    $myMarketBid = $marketEntry ? ($marketBidMap[(int) $marketEntry->id] ?? null) : null;
                                    $highestBid = $marketEntry ? (int) ($auctionHighestBids[(int) $marketEntry->id] ?? 0) : 0;
                                    $isAuctionOutbid = $myMarketBid && (int) $myMarketBid->bid_amount < $highestBid;
                                    $myTransferOffer = $transfer ? ($myTransferOfferMap[(int) $transfer->id] ?? null) : null;
                                    // Scout timing: disable if auction expires before report would be ready
                                    $scoutBlocked = $expiresAt > 0 && (time() + ($scoutMinDays ?? 7) * 86400) > $expiresAt;
                                    $talents = PlayerAttributeHelper::talents($p, 2);
                                    ?>
                                    <tr data-market-player-id="<?= (int) $p->id ?>"<?= $expiresAt > 0 ? ' data-expire-lock="order"' : '' ?><?= $isFlash ? ' style="background:rgba(251,191,36,.04);border-left:2px solid rgba(251,191,36,.4)"' : '' ?>>
                                        <td><?= UiIconHelper::renderPositionBadge((string) $p->position, true, 10, 'font-size:.72rem;padding:.1rem .36rem') ?></td>
                                        <td>
                                            <div class="fw-semibold text-white" style="font-size:.85rem"><?= Html::encode($p->name) ?></div>
                                            <div class="text-muted-gm" style="font-size:.7rem">
                                                <?= (int) $p->age ?>a · <span style="display:inline-flex;align-items:center;gap:.2rem"><?= UiIconHelper::renderFootIcon((string) $p->foot, 11) ?><?= Html::encode($footLbl((string) $p->foot)) ?></span>
                                            </div>
                                        </td>
                                        <td class="text-center text-gold fw-bold"><?= (int) $p->getNaturalOverall() ?></td>
                                        <td class="text-center"><?= (int) $p->form ?>%</td>
                                        <td class="text-center"><?= (int) $p->freshness ?>%</td>
                                        <td class="text-center"><?= (int) $p->condition ?>%</td>
                                        <td>
                                            <?php if ($sourceTeam): ?>
                                                <?php
                                                $tl = (string) ($sourceTeam->color_left ?: '#f59e0b');
                                                $tr = (string) ($sourceTeam->color_right ?: '#dc2626');
                                                $letter = strtoupper(substr((string) $sourceTeam->name, 0, 1));
                                                ?>
                                                <div class="d-inline-flex align-items-center gap-1">
                                                    <?= FixtureViewHelper::renderShieldSvg($tl, $tr, $letter, 18, 20, 'marketTeam') ?>
                                                    <span><?= Html::encode($sourceTeam->name) ?></span>
                                                </div>
                                            <?php else: ?>
                                                <span class="text-muted-gm"><?= Yii::t('app', 'Free agent') ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($talents): ?>
                                                <div class="d-flex flex-wrap gap-1 align-items-center">
                                                    <?php foreach ($talents as $tal): ?>
                                                        <?= UiIconHelper::renderTalentIcon((string) ($tal['code'] ?? ''), (string) ($tal['label'] ?? ''), (int) ($tal['level'] ?? 1), 12) ?>
                                                    <?php endforeach; ?>
                                                </div>
                                            <?php else: ?>
                                                <span class="text-muted-gm">—</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($isFlash): ?>
                                                <span class="badge" style="background:rgba(251,191,36,.2);color:#fbbf24;font-size:.74rem;border:1px solid rgba(251,191,36,.4)">⚡ Flash</span>
                                            <?php elseif ($kind === 'market'): ?>
                                                <span class="badge bg-secondary" style="font-size:.74rem"><?= Yii::t('app', 'Free agent') ?></span>
                                            <?php elseif ($transfer && $transfer->transfer_type === \app\models\Transfer::TYPE_LOAN): ?>
                                                <span class="badge" style="background:rgba(59,130,246,.25);color:#93c5fd;font-size:.74rem"><?= Yii::t('app', 'Loan') ?></span>
                                                <?php if ($transfer->loan_ends_at): ?>
                                                <div style="font-size:.74rem;color:var(--text-secondary);margin-top:.15rem">
                                                    <?= Yii::t('app', 'until') ?> <?= date('d/m/Y', $transfer->loan_ends_at) ?>
                                                </div>
                                                <?php endif; ?>
                                            <?php else: ?>
                                                <span class="badge bg-secondary" style="font-size:.74rem"><?= Yii::t('app', 'Sale') ?></span>
                                            <?php endif; ?>
                                            <?php if ($interestedClubs > 0): ?>
                                                <div style="font-size:.74rem;color:#f87171;margin-top:.2rem">
                                                    🔥 <?= $interestedClubs ?> <?= Yii::t('app', $interestedClubs === 1 ? 'club interested' : 'clubs interested') ?>
                                                </div>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($expiresAt > 0): ?>
                                                <div class="text-muted-gm" style="font-size:.7rem"><?= Yii::t('app', 'expires') ?> <?= date('d/m/Y H:i', $expiresAt) ?></div>
                                                <div class="auction-countdown text-warning" style="font-size:.72rem" data-expires="<?= $expiresAt ?>" data-prefix="tra " data-expire-lock="order">--</div>
                                            <?php else: ?>
                                                <span class="text-muted-gm">—</span>
                                            <?php endif; ?>
                                            <?php if ($rivalBidAmount !== null && !$isOwn): ?>
                                                <div style="font-size:.74rem;color:#f87171;margin-top:.2rem" title="<?= Yii::t('app', 'A rival club has placed a higher bid') ?>">
                                                    ⚡ €<?= number_format((int) $rivalBidAmount, 0, ',', '.') ?>
                                                </div>
                                            <?php endif; ?>
                                            <?php if ($highestBid > 0): ?>
                                                <div class="market-highest-bid <?= $isAuctionOutbid ? 'text-danger fw-bold' : ($myMarketBid ? 'text-success' : 'text-muted-gm') ?>">
                                                    <?= Yii::t('app', 'Highest bid') ?>: €<?= number_format($highestBid, 0, ',', '.') ?>
                                                    <?php if ($isAuctionOutbid): ?>
                                                        <br><?= Yii::t('app', 'Your bid') ?>: €<?= number_format((int) $myMarketBid->bid_amount, 0, ',', '.') ?>
                                                    <?php endif; ?>
                                                </div>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-end">
                                            <div class="d-inline-flex gap-1 align-items-center flex-wrap justify-content-end">
                                                <?= Html::a('<i class="bi bi-person"></i>', ['/player/view', 'id' => $p->id, 'back' => $backUrl], ['class' => 'btn btn-outline-secondary btn-sm', 'encode' => false, 'title' => Yii::t('app', 'Card')]) ?>
                                                <?php if ($team && !$isOwn && \app\components\ScoutingService::canScout((int)$team->id)): ?>
                                                    <?php if ($scoutBlocked): ?>
                                                        <span class="btn btn-outline-secondary btn-sm disabled" style="opacity:.45"
                                                              title="<?= Yii::t('app', 'Auction expires before the report would be ready') ?>">🔍</span>
                                                    <?php else: ?>
                                                        <?= Html::beginForm(['/scouting/scout'], 'post', ['class' => 'd-inline']) ?>
                                                        <input type="hidden" name="player_id" value="<?= $p->id ?>">
                                                        <button type="submit" class="btn btn-outline-secondary btn-sm" title="<?= Yii::t('app', 'Scout') ?>">🔍</button>
                                                        <?= Html::endForm() ?>
                                                    <?php endif; ?>
                                                <?php endif; ?>
                                                <?php if ($isOwn): ?>
                                                    <?= Html::beginForm(['/transfer/delist', 'id' => (int) $transfer?->id], 'post', ['class' => 'd-inline']) ?>
                                                    <button class="btn btn-outline-danger btn-sm" type="submit"><?= Yii::t('app', 'Withdraw') ?></button>
                                                    <?= Html::endForm() ?>
                                                <?php elseif ($kind === 'market' && $marketEntry): ?>
                                                    <button type="button" class="btn btn-gold btn-sm js-bid-open"
                                                            data-player="<?= Html::encode($p->name) ?>"
                                                            data-action="<?= Html::encode(\yii\helpers\Url::to(['/transfer/sign-free-agent', 'id' => (int) $marketEntry->id])) ?>"
                                                            data-ask="<?= $ask ?>"
                                                            data-min-bid="<?= $marketEntry->minimumBid() ?>"
                                                            data-type="<?= Yii::t('app', 'Free agent auction') ?>"
                                                            data-current-bid="<?= $myMarketBid ? (int) $myMarketBid->bid_amount : 0 ?>"
                                                            <?php if ($highestBid > 0 && (!$myMarketBid || $isAuctionOutbid)): ?>data-suggested-bid="<?= max($ask, FreeAgentAuctionService::suggestedRaise($highestBid)) ?>"<?php endif; ?>>
                                                        <?= $isAuctionOutbid ? Yii::t('app', 'Raise') : ($myMarketBid ? Yii::t('app', 'Edit offer') : Yii::t('app', 'Bid')) ?>
                                                    </button>
                                                <?php elseif ($myTransferOffer): ?>
                                                    <?php /* Manager already has a pending offer on this transfer */ ?>
                                                    <span class="badge" style="background:rgba(245,158,11,.15);color:var(--gold);font-size:.74rem;border:1px solid rgba(245,158,11,.3);white-space:nowrap">
                                                        ✓ €<?= number_format((int) $myTransferOffer->offered_fee, 0, ',', '.') ?>
                                                    </span>
                                                    <button type="button" class="btn btn-outline-warning btn-sm js-bid-open"
                                                            data-player="<?= Html::encode($p->name) ?>"
                                                            data-action="<?= Html::encode(\yii\helpers\Url::to(['/transfer/make-offer', 'id' => (int) $transfer->id])) ?>"
                                                            data-ask="<?= $ask ?>"
                                                            data-type="<?= $transfer->transfer_type === Transfer::TYPE_LOAN ? Yii::t('app', 'Loan') : Yii::t('app', 'Sale') ?>"
                                                            data-current-bid="<?= (int) $myTransferOffer->offered_fee ?>">
                                                        <?= Yii::t('app', 'Edit') ?>
                                                    </button>
                                                <?php else: ?>
                                                    <button type="button" class="btn btn-gold btn-sm js-bid-open"
                                                            data-player="<?= Html::encode($p->name) ?>"
                                                            data-action="<?= Html::encode(\yii\helpers\Url::to(['/transfer/make-offer', 'id' => (int) $transfer?->id])) ?>"
                                                            data-ask="<?= $ask ?>"
                                                            data-type="<?= $transfer && $transfer->transfer_type === Transfer::TYPE_LOAN ? Yii::t('app', 'Loan') : Yii::t('app', 'Sale') ?>"
                                                            data-current-bid="0">
                                                        <?= Yii::t('app', 'Bid') ?>
                                                    </button>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
                <?php if (($marketPages ?? 1) > 1): ?>
                    <div class="d-flex justify-content-between align-items-center mt-2 px-2 pb-2">
                        <span class="text-muted-gm" style="font-size:.72rem"><?= Yii::t('app', 'Total') ?> <?= (int) $marketTotal ?> · <?= Yii::t('app', 'page') ?> <?= (int) $marketPage ?>/<?= (int) $marketPages ?></span>
                        <div class="btn-group btn-group-sm">
                            <?= Html::a('<', $pagerUrl(['page' => max(1, (int) $marketPage - 1)]), ['class' => 'btn btn-outline-secondary' . ((int)$marketPage <= 1 ? ' disabled' : '')]) ?>
                            <?= Html::a('>', $pagerUrl(['page' => min((int) $marketPages, (int) $marketPage + 1)]), ['class' => 'btn btn-outline-secondary' . ((int)$marketPage >= (int)$marketPages ? ' disabled' : '')]) ?>
                        </div>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>

        <div class="tab-pane fade <?= $activeTab === 'mine' ? 'show active' : '' ?>" id="mine" role="tabpanel">
            <div class="d-flex align-items-center justify-content-between mb-2 px-1">
                <h3 class="h6 text-white mb-0"><i class="bi bi-tags me-1 text-gold"></i><?= Yii::t('app', 'Active listings') ?></h3>
                <span class="badge bg-secondary" style="font-size:.74rem"><?= count($myListings) ?></span>
            </div>
            <?php if (empty($myListings)): ?>
                <div class="gm-card p-5 text-center">
                    <i class="bi bi-tag d-block mb-3 text-muted-gm" style="font-size:3rem;opacity:.4"></i>
                    <p class="text-muted-gm mb-0"><?= Yii::t('app', 'No players currently listed.') ?></p>
                </div>
            <?php else: ?>
                <div class="gm-card p-0 overflow-hidden">
                    <div class="table-responsive">
                        <table class="table-gm w-100 mb-0" style="font-size:.82rem">
                            <thead>
                                <tr>
                                    <th><?= Yii::t('app', 'Pos') ?></th>
                                    <th><?= Yii::t('app', 'Player') ?></th>
                                    <th class="text-center">OVR</th>
                                    <th><?= Yii::t('app', 'Type') ?></th>
                                    <th class="text-center"><?= Yii::t('app', 'Asking fee') ?></th>
                                    <th><?= Yii::t('app', 'Expiry') ?></th>
                                    <th class="text-center"><?= Yii::t('app', 'Interest') ?></th>
                                    <th class="text-center"><?= Yii::t('app', 'Status') ?></th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($myListings as $ml):
                                    $mlp = $ml->player;
                                    if (!$mlp) continue;
                                    $isLoan   = $ml->transfer_type === Transfer::TYPE_LOAN;
                                    $isBidMade = $ml->status === Transfer::STATUS_BID_MADE;
                                    $listingUrl = Url::to(['/transfer/listing', 'id' => (int) $ml->id]);
                                    $concreteOffers = (int) ($incomingOfferCountByTransfer[(int) $ml->id] ?? 0);
                                ?>
                                <tr class="transfer-listing-row"
                                    data-listing-url="<?= Html::encode($listingUrl) ?>"
                                    tabindex="0"
                                    role="link"
                                    aria-label="<?= Html::encode(Yii::t('app', 'View offers for {name}', ['name' => $mlp->name])) ?>">
                                    <td><?= UiIconHelper::renderPositionBadge((string) $mlp->position, true, 10, 'font-size:.72rem;padding:.1rem .36rem') ?></td>
                                    <td>
                                        <div class="fw-semibold text-white"><?= Html::encode($mlp->name) ?></div>
                                        <div class="text-muted-gm" style="font-size:.7rem"><?= (int) $mlp->age ?>a</div>
                                    </td>
                                    <td class="text-center text-gold fw-bold"><?= (int) $mlp->getNaturalOverall() ?></td>
                                    <td>
                                        <?php if ($isLoan): ?>
                                            <span class="badge" style="background:rgba(59,130,246,.25);color:#93c5fd;font-size:.74rem"><?= Yii::t('app', 'Loan') ?></span>
                                        <?php else: ?>
                                            <span class="badge bg-secondary" style="font-size:.74rem"><?= Yii::t('app', 'Sale') ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center text-gold fw-bold">€<?= number_format((int) ($ml->asking_fee ?: $ml->fee), 0, ',', '.') ?></td>
                                    <td>
                                        <?php if ($ml->expires_at): ?>
                                            <div class="text-muted-gm" style="font-size:.7rem"><?= date('d/m/Y H:i', (int) $ml->expires_at) ?></div>
                                            <div class="auction-countdown text-warning" style="font-size:.72rem" data-expires="<?= (int) $ml->expires_at ?>" data-prefix="tra ">--</div>
                                        <?php else: ?>
                                            <span class="text-muted-gm">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                        <?php $clubs = (int) $ml->interested_clubs; ?>
                                        <?php if ($clubs > 0): ?>
                                            <span style="font-size:.75rem">🔥 <?= $clubs ?></span>
                                        <?php else: ?>
                                            <span class="text-muted-gm">—</span>
                                        <?php endif; ?>
                                        <?php if ($concreteOffers > 0): ?>
                                            <span class="badge ms-1" style="background:rgba(52,211,153,.15);color:#34d399;font-size:.74rem">
                                                <i class="bi bi-envelope-fill"></i> <?= $concreteOffers ?>
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                        <?php if ($isBidMade): ?>
                                            <span class="badge" style="background:rgba(245,158,11,.15);color:#f59e0b;border:1px solid rgba(245,158,11,.3);font-size:.74rem"><?= Yii::t('app', 'Bid received') ?></span>
                                        <?php else: ?>
                                            <span class="badge" style="background:rgba(100,116,139,.15);color:#94a3b8;font-size:.74rem"><?= Yii::t('app', 'Listed') ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end">
                                        <?= Html::a(
                                            '<i class="bi bi-chevron-right listing-open-icon"></i>',
                                            ['/transfer/listing', 'id' => (int) $ml->id],
                                            [
                                                'class' => 'btn btn-outline-secondary btn-sm me-1',
                                                'title' => Yii::t('app', 'View offers'),
                                                'aria-label' => Yii::t('app', 'View offers'),
                                                'encode' => false,
                                            ]
                                        ) ?>
                                        <?= Html::beginForm(
                                            ['/transfer/delist', 'id' => (int) $ml->id],
                                            'post',
                                            [
                                                'class' => 'd-inline',
                                                'data-market-confirm-form' => '1',
                                                'data-confirm-message' => Yii::t('app', 'Withdraw this listing? Pending offers will be cancelled.'),
                                            ]
                                        ) ?>
                                        <button class="btn btn-outline-danger btn-sm" type="submit"><?= Yii::t('app', 'Withdraw') ?></button>
                                        <?= Html::endForm() ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endif; ?>

            <div class="gm-card mt-4">
                <h3 class="h6 text-white mb-3"><i class="bi bi-clock-history me-1 text-muted-gm"></i><?= Yii::t('app', 'Listing history') ?> <span class="badge bg-secondary ms-1" style="font-size:.74rem"><?= (int) $historyTotal ?></span></h3>
                <?php if (empty($myListingsHistory)): ?>
                    <div class="text-center py-4">
                        <i class="bi bi-clock-history d-block mb-2 text-muted-gm" style="font-size:2rem;opacity:.4"></i>
                        <p class="text-muted-gm mb-0"><?= Yii::t('app', 'No closed listings yet.') ?></p>
                    </div>
                <?php else: ?>
                <div class="table-responsive">
                    <table class="table-gm w-100 mb-0" style="font-size:.80rem">
                        <thead>
                            <tr>
                                <th><?= Yii::t('app', 'Pos') ?></th>
                                <th><?= Yii::t('app', 'Player') ?></th>
                                <th class="text-center">OVR</th>
                                <th><?= Yii::t('app', 'Type') ?></th>
                                <th class="text-center"><?= Yii::t('app', 'Asking fee') ?></th>
                                <th><?= Yii::t('app', 'Listed') ?></th>
                                <th><?= Yii::t('app', 'Closed') ?></th>
                                <th class="text-center"><?= Yii::t('app', 'Result') ?></th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($myListingsHistory as $hl):
                            $hlp = $hl->player;
                            if (!$hlp) continue;
                            $isLoan = $hl->transfer_type === Transfer::TYPE_LOAN;
                            if ($hl->status === Transfer::STATUS_COMPLETED) {
                                $resultBadge = '<span class="badge" style="background:rgba(52,211,153,.15);color:#34d399;font-size:.74rem">'
                                    . ($isLoan ? Yii::t('app', 'Loaned out') : Yii::t('app', 'Sold')) . '</span>';
                            } elseif ($hl->status === Transfer::STATUS_EXPIRED) {
                                $resultBadge = '<span class="badge" style="background:rgba(100,116,139,.15);color:#94a3b8;font-size:.74rem">'
                                    . ($isLoan ? Yii::t('app', 'Not loaned') : Yii::t('app', 'Not sold')) . '</span>';
                            } else {
                                $resultBadge = '<span class="badge" style="background:rgba(248,113,113,.15);color:#f87171;font-size:.74rem">' . Yii::t('app', 'Cancelled') . '</span>';
                            }
                        ?>
                        <tr>
                            <td><?= UiIconHelper::renderPositionBadge((string) $hlp->position, true, 10, 'font-size:.72rem;padding:.1rem .36rem') ?></td>
                            <td>
                                <div class="fw-semibold text-white"><?= Html::encode($hlp->name) ?></div>
                                <div class="text-muted-gm" style="font-size:.7rem"><?= (int) $hlp->age ?>a</div>
                            </td>
                            <td class="text-center text-gold fw-bold"><?= (int) $hlp->getNaturalOverall() ?></td>
                            <td>
                                <?php if ($isLoan): ?>
                                    <span class="badge" style="background:rgba(59,130,246,.25);color:#93c5fd;font-size:.74rem"><?= Yii::t('app', 'Loan') ?></span>
                                <?php else: ?>
                                    <span class="badge bg-secondary" style="font-size:.74rem"><?= Yii::t('app', 'Sale') ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="text-center text-gold">€<?= number_format((int) ($hl->asking_fee ?: $hl->fee), 0, ',', '.') ?></td>
                            <td class="text-muted-gm" style="font-size:.72rem"><?= $hl->listed_at ? date('d/m/y H:i', (int) $hl->listed_at) : '—' ?></td>
                            <td class="text-muted-gm" style="font-size:.72rem"><?= $hl->resolved_at ? date('d/m/y H:i', (int) $hl->resolved_at) : '—' ?></td>
                            <td class="text-center"><?= $resultBadge ?></td>
                        </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($historyPages > 1): ?>
                    <div class="d-flex justify-content-between align-items-center mt-3">
                        <span class="text-muted-gm" style="font-size:.72rem"><?= Yii::t('app', 'page') ?> <?= (int) $historyPage ?>/<?= (int) $historyPages ?></span>
                        <div class="btn-group btn-group-sm">
                            <?= Html::a('<', $pagerUrl(['tab' => 'mine', 'history-page' => max(1, $historyPage - 1)]), ['class' => 'btn btn-outline-secondary' . ($historyPage <= 1 ? ' disabled' : '')]) ?>
                            <?= Html::a('>', $pagerUrl(['tab' => 'mine', 'history-page' => min($historyPages, $historyPage + 1)]), ['class' => 'btn btn-outline-secondary' . ($historyPage >= $historyPages ? ' disabled' : '')]) ?>
                        </div>
                    </div>
                <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>

        <div class="tab-pane fade <?= $activeTab === 'offers' ? 'show active' : '' ?>" id="offers" role="tabpanel">

            <div class="gm-card mb-4">
                <h3 class="h6 text-white mb-3"><i class="bi bi-send"></i> <?= Yii::t('app', 'Active offers for club players') ?> <span class="text-muted-gm">(<?= count($myOffersSent) ?>)</span></h3>
                <?php if (empty($myOffersSent)): ?>
                    <div class="text-muted-gm small py-2"><?= Yii::t('app', 'No active offers sent.') ?></div>
                <?php else: ?>
                <?php foreach ($myOffersSent as $to):
                    $toPlayer = $to->player;
                    $toTransfer = $to->transfer;
                    $toTeam = $to->toTeam;
                    if (!$toPlayer) { continue; }
                    $statusColors = [
                        TransferOffer::STATUS_PENDING  => ['bg' => 'rgba(245,158,11,.15)', 'color' => '#f59e0b', 'label' => Yii::t('app', 'Pending')],
                        TransferOffer::STATUS_ACCEPTED => ['bg' => 'rgba(52,211,153,.15)', 'color' => '#34d399', 'label' => Yii::t('app', 'Accepted')],
                        TransferOffer::STATUS_REJECTED => ['bg' => 'rgba(248,113,113,.15)', 'color' => '#f87171', 'label' => Yii::t('app', 'Rejected')],
                        TransferOffer::STATUS_WITHDRAWN=> ['bg' => 'rgba(100,116,139,.15)', 'color' => '#64748b', 'label' => Yii::t('app', 'Withdrawn')],
                    ];
                    $sc = $statusColors[$to->status] ?? $statusColors[TransferOffer::STATUS_PENDING];
                    $rivalAmount = max(0, (int) ($toTransfer?->rival_bid_amount ?? 0));
                    $isOutbid = $to->status === TransferOffer::STATUS_PENDING
                        && $rivalAmount > (int) $to->offered_fee;
                    $raiseIncrement = max(1000, (int) round($rivalAmount * 0.01, -3));
                    $suggestedRaise = $rivalAmount + $raiseIncrement;
                    if ($isOutbid) {
                        $sc = [
                            'bg' => 'rgba(248,113,113,.15)',
                            'color' => '#f87171',
                            'label' => Yii::t('app', 'Outbid'),
                        ];
                    }
                ?>
                <div class="d-flex justify-content-between align-items-center py-2 px-2 border-bottom <?= $isOutbid ? 'market-offer-outbid' : '' ?>" style="border-color:var(--border)!important">
                    <div class="d-flex align-items-center gap-2">
                        <?= \app\components\UiIconHelper::renderPositionBadge((string) $toPlayer->position, true, 9, 'font-size:.72rem;padding:.1rem .36rem') ?>
                        <div>
                            <div class="text-white small fw-bold"><?= Html::encode($toPlayer->name) ?></div>
                            <div class="text-muted-gm" style="font-size:.72rem">
                                <?= $toTeam ? Html::encode($toTeam->name) : Yii::t('app', 'Unknown') ?>
                                · <?= Yii::t('app', 'Offer') ?>: <span class="text-warning fw-bold">€<?= number_format((int) $to->offered_fee, 0, ',', '.') ?></span>
                                <?php if ($toTransfer && $toTransfer->asking_fee): ?>
                                · <?= Yii::t('app', 'Request') ?>: €<?= number_format((int) $toTransfer->asking_fee, 0, ',', '.') ?>
                                <?php endif; ?>
                                <?php if ($isOutbid): ?>
                                <br>
                                <span class="text-danger fw-bold">
                                    <i class="bi bi-lightning-fill"></i>
                                    <?= Yii::t('app', 'Rival bid') ?>:
                                    €<?= number_format($rivalAmount, 0, ',', '.') ?>
                                </span>
                                <span class="text-muted-gm">
                                    · <?= Yii::t('app', 'Suggested raise') ?>:
                                    €<?= number_format($suggestedRaise, 0, ',', '.') ?>
                                </span>
                                <?php endif; ?>
                                <?php if ($to->status === TransferOffer::STATUS_PENDING && $to->expires_at): ?>
                                <br><span class="auction-countdown text-muted-gm" data-expires="<?= (int) $to->expires_at ?>" data-prefix="<?= Yii::t('app', 'expires in') ?> ">--</span>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                    <div class="d-flex gap-1 align-items-center">
                        <span class="badge" style="background:<?= $sc['bg'] ?>;color:<?= $sc['color'] ?>;border:1px solid <?= $sc['color'] ?>44;font-size:.74rem"><?= $sc['label'] ?></span>
                        <?php if ($isOutbid && $toTransfer): ?>
                            <button type="button"
                                    class="btn btn-outline-danger btn-sm js-bid-open"
                                    data-action="<?= Html::encode(Url::to(['/transfer/make-offer', 'id' => (int) $toTransfer->id])) ?>"
                                    data-player="<?= Html::encode($toPlayer->name) ?>"
                                    data-type="<?= Html::encode($toTransfer->transfer_type === Transfer::TYPE_LOAN ? Yii::t('app', 'Loan') : Yii::t('app', 'Sale')) ?>"
                                    data-ask="<?= (int) ($toTransfer->asking_fee ?: $toTransfer->fee) ?>"
                                    data-current-bid="<?= (int) $to->offered_fee ?>"
                                    data-suggested-bid="<?= $suggestedRaise ?>">
                                <i class="bi bi-arrow-up-circle"></i> <?= Yii::t('app', 'Raise') ?>
                            </button>
                        <?php endif; ?>
                        <?= Html::a('<i class="bi bi-person"></i>', ['/player/view', 'id' => $toPlayer->id, 'back' => $backUrl], ['class' => 'btn btn-outline-secondary btn-sm', 'encode' => false]) ?>
                    </div>
                </div>
                <?php endforeach; ?>
                <?php endif; ?>
            </div>

            <div class="gm-card mb-4">
                <h3 class="h6 text-white mb-3"><i class="bi bi-hammer"></i> <?= Yii::t('app', 'Active free-agent auctions') ?> <span class="text-muted-gm">(<?= count($myAuctionBids) ?>)</span></h3>
                <?php if (empty($myAuctionBids)): ?>
                    <div class="text-muted-gm small py-2"><?= Yii::t('app', 'No active auction bids.') ?></div>
                <?php else: ?>
                <?php foreach ($myAuctionBids as $bid):
                    $bidPool = \app\models\PlayerPool::findOne($bid->market_ref_id);
                    $bidPlayer = $bidPool?->player;
                    $bidPlayerName = $bidPlayer?->name ?: Yii::t('app', 'Auction #{id}', ['id' => (int) $bid->market_ref_id]);
                    $bidPosition = $bidPlayer?->position ?: 'MF';
                    $bidPoolExpired = !$bidPool || (int) $bidPool->expires_at <= time();
                    $highestBid = (int) ($auctionHighestBids[(int) $bid->market_ref_id] ?? 0);
                    $isAuctionOutbid = (int) $bid->bid_amount < $highestBid;
                    $suggestedRaise = max((int) ($bidPool->asking_fee ?? 0), FreeAgentAuctionService::suggestedRaise($highestBid));
                ?>
                <div class="d-flex justify-content-between align-items-center py-2 px-2 border-bottom <?= $isAuctionOutbid ? 'market-offer-outbid' : '' ?>" style="border-color:var(--border)!important">
                    <div>
                        <div class="d-flex align-items-center gap-2">
                            <?= \app\components\UiIconHelper::renderPositionBadge((string) $bidPosition, true, 9, 'font-size:.72rem;padding:.1rem .36rem') ?>
                            <span class="text-white small fw-bold"><?= Html::encode($bidPlayerName) ?></span>
                        </div>
                        <div class="text-muted-gm" style="font-size:.72rem">
                            <?= Yii::t('app', 'Your bid') ?>: <span class="text-warning fw-bold">€<?= number_format((int) $bid->bid_amount, 0, ',', '.') ?></span>
                            <?php if ($bidPool): ?>
                                · <?= Yii::t('app', 'Request') ?>: €<?= number_format((int) ($bidPool->asking_fee ?? 0), 0, ',', '.') ?>
                                <br>
                                <?php if ($isAuctionOutbid): ?>
                                <span class="text-danger fw-bold"><i class="bi bi-lightning-fill"></i> <?= Yii::t('app', 'Highest bid') ?>: €<?= number_format($highestBid, 0, ',', '.') ?></span>
                                · <?= Yii::t('app', 'Suggested raise') ?>: €<?= number_format($suggestedRaise, 0, ',', '.') ?>
                                <?php else: ?>
                                <span class="text-success"><?= Yii::t('app', 'Yours is the highest bid') ?></span>
                                <?php endif; ?>
                                <br>
                                <span class="text-muted-gm"><?= Yii::t('app', 'auction ends') ?> <?= date('d/m/Y H:i', (int) $bidPool->expires_at) ?></span>
                                <span class="auction-countdown text-warning ms-1" data-expires="<?= (int) $bidPool->expires_at ?>" data-prefix="tra ">--</span>
                            <?php else: ?>
                                <br>
                                <span class="text-warning"><?= Yii::t('app', 'Auction source no longer visible. Result pending resolution.') ?></span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="d-flex gap-1">
                        <?php if ($bidPool && !$bidPoolExpired): ?>
                        <button type="button" class="btn btn-outline-warning btn-sm js-bid-open"
                                data-player="<?= Html::encode($bidPlayerName) ?>"
                                data-action="<?= Html::encode(\yii\helpers\Url::to(['/transfer/sign-free-agent', 'id' => (int) $bid->market_ref_id])) ?>"
                                data-ask="<?= (int) ($bidPool->asking_fee ?? 0) ?>"
                                data-min-bid="<?= $bidPool->minimumBid() ?>"
                                data-type="<?= Yii::t('app', 'Free agent auction') ?>"
                                data-current-bid="<?= (int) $bid->bid_amount ?>"
                                <?php if ($isAuctionOutbid): ?>data-suggested-bid="<?= $suggestedRaise ?>"<?php endif; ?>>
                            <?= $isAuctionOutbid ? Yii::t('app', 'Raise') : Yii::t('app', 'Edit') ?>
                        </button>
                        <?= Html::beginForm(['/transfer/withdraw-bid', 'id' => (int) $bid->id], 'post', ['class' => 'd-inline']) ?>
                        <button type="button" class="btn btn-outline-danger btn-sm"
                                onclick="window.gmConfirm('<?= Yii::t('app', 'Withdraw offer for') ?> <?= Html::encode($bidPlayerName) ?>?').then(function(ok){if(ok)this.closest('form').submit();}.bind(this))">
                            <?= Yii::t('app', 'Withdraw') ?>
                        </button>
                        <?= Html::endForm() ?>
                        <?php else: ?>
                        <span class="badge" style="background:rgba(251,191,36,.15);color:#fbbf24"><?= Yii::t('app', 'Auction expired, result pending') ?></span>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
                <?php endif; ?>
            </div>

            <div class="gm-card mb-4">
                <h3 class="h6 text-white mb-3"><i class="bi bi-clock-history me-1 text-gold"></i><?= Yii::t('app', 'Offer history for club players') ?> <span class="text-muted-gm">(<?= (int) $offerHistoryTotal ?>)</span></h3>
                <?php if (empty($myOfferHistory)): ?>
                    <div class="text-muted-gm small py-2"><?= Yii::t('app', 'No completed offers for club players.') ?></div>
                <?php else: ?>
                    <?php foreach ($myOfferHistory as $offer):
                        $historyPlayer = $offer->player;
                        $historyTeam = $offer->toTeam;
                        $historyTransfer = $offer->transfer;
                        $historyStatus = match ($offer->status) {
                            TransferOffer::STATUS_ACCEPTED => [Yii::t('app', 'Accepted'), '#34d399', 'rgba(52,211,153,.15)'],
                            TransferOffer::STATUS_REJECTED => [Yii::t('app', 'Rejected'), '#f87171', 'rgba(248,113,113,.15)'],
                            default => [Yii::t('app', 'Expired / withdrawn'), '#94a3b8', 'rgba(148,163,184,.15)'],
                        };
                    ?>
                    <div class="d-flex justify-content-between align-items-center py-2 border-bottom gap-3" style="border-color:var(--border)!important">
                        <div class="small min-w-0">
                            <span class="text-white fw-bold"><?= Html::encode($historyPlayer?->name ?? Yii::t('app', 'Unknown player')) ?></span>
                            <span class="text-muted-gm ms-2"><?= Html::encode($historyTeam?->name ?? Yii::t('app', 'Unknown club')) ?></span>
                            <?php if ($historyTransfer?->transfer_type === Transfer::TYPE_LOAN): ?>
                                <span class="badge text-bg-secondary ms-1"><?= Yii::t('app', 'Loan') ?></span>
                            <?php else: ?>
                                <span class="badge text-bg-secondary ms-1"><?= Yii::t('app', 'Sale') ?></span>
                            <?php endif; ?>
                            <div class="text-muted-gm" style="font-size:.72rem">
                                <?= Yii::t('app', 'Offer') ?>: <span class="text-warning">€<?= number_format((int) $offer->offered_fee, 0, ',', '.') ?></span>
                                · <?= date('d/m/Y H:i', (int) $offer->updated_at) ?>
                            </div>
                        </div>
                        <span class="badge flex-shrink-0" style="background:<?= $historyStatus[2] ?>;color:<?= $historyStatus[1] ?>"><?= $historyStatus[0] ?></span>
                    </div>
                    <?php endforeach; ?>
                    <?php if ($offerHistoryPages > 1): ?>
                    <div class="d-flex justify-content-between align-items-center mt-3">
                        <span class="text-muted-gm small"><?= Yii::t('app', 'page') ?> <?= (int) $offerHistoryPage ?>/<?= (int) $offerHistoryPages ?></span>
                        <div class="btn-group btn-group-sm">
                            <?= Html::a('<', $pagerUrl(['tab' => 'offers', 'offer-history-page' => max(1, $offerHistoryPage - 1)]), ['class' => 'btn btn-outline-secondary' . ($offerHistoryPage <= 1 ? ' disabled' : '')]) ?>
                            <?= Html::a('>', $pagerUrl(['tab' => 'offers', 'offer-history-page' => min($offerHistoryPages, $offerHistoryPage + 1)]), ['class' => 'btn btn-outline-secondary' . ($offerHistoryPage >= $offerHistoryPages ? ' disabled' : '')]) ?>
                        </div>
                    </div>
                    <?php endif; ?>
                <?php endif; ?>
            </div>

            <div class="gm-card mb-4">
                <h3 class="h6 text-white mb-3"><i class="bi bi-clock-history me-1 text-gold"></i><?= Yii::t('app', 'Free-agent auction history') ?> <span class="text-muted-gm">(<?= (int) $auctionHistoryTotal ?>)</span></h3>
                <?php if (empty($resolvedAuctionBids)): ?>
                    <div class="text-muted-gm small py-2"><?= Yii::t('app', 'No completed free-agent auctions.') ?></div>
                <?php else: ?>
                <?php foreach ($resolvedAuctionBids as $bid): ?>
                <div class="d-flex justify-content-between align-items-center py-2 border-bottom" style="border-color:var(--border)!important">
                    <div class="small">
                        <?php if ($bid->status === \app\models\MarketBid::STATUS_WON): ?>
                            <span class="badge" style="background:rgba(52,211,153,.15);color:#34d399">✅ <?= Yii::t('app', 'Won') ?></span>
                        <?php elseif ($bid->status === \app\models\MarketBid::STATUS_CANCELLED): ?>
                            <span class="badge" style="background:rgba(148,163,184,.15);color:#94a3b8"><?= Yii::t('app', 'Withdrawn') ?></span>
                        <?php else: ?>
                            <span class="badge" style="background:rgba(248,113,113,.15);color:#f87171">❌ <?= Yii::t('app', 'Lost') ?></span>
                        <?php endif; ?>
                        <span class="text-white ms-2"><?= Html::encode((string)($bid->result_note ?? '')) ?></span>
                    </div>
                    <div class="text-muted-gm" style="font-size:.74rem">
                        <?= $bid->resolved_at ? date('d/m H:i', (int)$bid->resolved_at) : '' ?>
                    </div>
                </div>
                <?php endforeach; ?>
                <?php if ($auctionHistoryPages > 1): ?>
                <div class="d-flex justify-content-between align-items-center mt-3">
                    <span class="text-muted-gm small"><?= Yii::t('app', 'page') ?> <?= (int) $auctionHistoryPage ?>/<?= (int) $auctionHistoryPages ?></span>
                    <div class="btn-group btn-group-sm">
                        <?= Html::a('<', $pagerUrl(['tab' => 'offers', 'auction-history-page' => max(1, $auctionHistoryPage - 1)]), ['class' => 'btn btn-outline-secondary' . ($auctionHistoryPage <= 1 ? ' disabled' : '')]) ?>
                        <?= Html::a('>', $pagerUrl(['tab' => 'offers', 'auction-history-page' => min($auctionHistoryPages, $auctionHistoryPage + 1)]), ['class' => 'btn btn-outline-secondary' . ($auctionHistoryPage >= $auctionHistoryPages ? ' disabled' : '')]) ?>
                    </div>
                </div>
                <?php endif; ?>
                <?php endif; ?>
            </div>

        </div>
    </div>
</div>

<!-- Modale offerta mercato -->
<div class="modal fade" id="bidModal" tabindex="-1" aria-labelledby="bidModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-sm">
        <div class="modal-content" style="background:#1a2235;border:1px solid var(--border)">
            <div class="modal-header border-0 pb-0">
                <div>
                    <h5 class="modal-title text-white mb-0" id="bidModalLabel">—</h5>
                    <div class="text-muted-gm" style="font-size:.72rem" id="bidModalType"></div>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form id="bidModalForm" method="post">
                <input type="hidden" name="<?= Yii::$app->request->csrfParam ?>" value="<?= Yii::$app->request->csrfToken ?>">
                <input type="hidden" name="offered_fee" id="bidModalFee" value="0">
                <div class="modal-body pt-3">
                    <div class="d-flex justify-content-between mb-3 pb-2" style="border-bottom:1px solid var(--border)">
                        <div>
                            <div class="text-muted-gm" style="font-size:.72rem"><?= Yii::t('app', 'Current request') ?></div>
                            <div class="text-gold fw-bold fs-5" id="bidModalAsk">—</div>
                        </div>
                        <div id="bidModalCurrentBidWrap" style="display:none;text-align:right">
                            <div class="text-muted-gm" style="font-size:.72rem"><?= Yii::t('app', 'Your bid') ?></div>
                            <div class="text-warning fw-bold fs-5" id="bidModalCurrentBid">—</div>
                        </div>
                    </div>
                    <label class="text-muted-gm small d-block mb-1" for="bidModalAmount"><?= Yii::t('app', 'Your bid (€)') ?></label>
                    <input type="number" id="bidModalAmount" min="1" step="1000" value="0"
                           class="form-control bg-dark text-white border-secondary">
                    <div class="invalid-feedback"><?= Yii::t('app', 'Minimum bid') ?>: <span id="bidModalMinimum"></span></div>
                </div>
                <div class="modal-footer border-0 pt-0">
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal"><?= Yii::t('app', 'Cancel') ?></button>
                    <button type="button" class="btn btn-gold btn-sm" id="bidModalConfirm"><?= Yii::t('app', 'Confirm') ?></button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php $this->registerJs(<<<JS
(function () {
    function fmtRemaining(sec) {
        sec = Math.max(0, sec | 0);
        var d = Math.floor(sec / 86400);
        var h = Math.floor((sec % 86400) / 3600);
        var m = Math.floor((sec % 3600) / 60);
        var s = sec % 60;
        if (d > 0) return d + 'g ' + h + 'h ' + m + 'm ' + s + 's';
        if (h > 0) return h + 'h ' + m + 'm ' + s + 's';
        if (m > 0) return m + 'm ' + s + 's';
        return s + 's';
    }

    function tickCountdowns() {
        var now = Math.floor(Date.now() / 1000);
        document.querySelectorAll('.auction-countdown[data-expires]').forEach(function (el) {
            var exp = parseInt(el.getAttribute('data-expires') || '0', 10);
            var pref = el.getAttribute('data-prefix') || '';
            if (!exp || isNaN(exp)) { el.textContent = '--'; return; }
            var rem = exp - now;
            if (rem <= 0) {
                el.textContent = 'scaduta';
                el.classList.remove('text-warning');
                el.classList.add('text-danger');
                return;
            }
            el.textContent = pref + fmtRemaining(rem);
        });
    }
    tickCountdowns();
    setInterval(tickCountdowns, 1000);

    var bidModalEl = document.getElementById('bidModal');
    if (bidModalEl) {
        var bidModal = new bootstrap.Modal(bidModalEl);
        var minBid = 1;
        document.querySelectorAll('.js-bid-open').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var ask        = parseInt(btn.dataset.ask || '0', 10);
                var currentBid = parseInt(btn.dataset.currentBid || '0', 10);
                var suggestedBid = parseInt(btn.dataset.suggestedBid || '0', 10);
                var fmt        = function (n) { return '€' + n.toLocaleString('it-IT'); };

                document.getElementById('bidModalLabel').textContent = btn.dataset.player || '—';
                document.getElementById('bidModalType').textContent  = btn.dataset.type   || '';
                document.getElementById('bidModalAsk').textContent   = fmt(ask);
                document.getElementById('bidModalForm').action       = btn.dataset.action || '';
                document.getElementById('bidModalAmount').value      = suggestedBid > 0
                    ? suggestedBid
                    : (currentBid > 0 ? currentBid : ask);
                document.getElementById('bidModalAmount').min        = suggestedBid > 0 ? suggestedBid : 1;
                document.getElementById('bidModalAmount').classList.remove('is-invalid');
                minBid = parseInt(btn.dataset.minBid || '1', 10);
                document.getElementById('bidModalMinimum').textContent = fmt(minBid);

                var wrap = document.getElementById('bidModalCurrentBidWrap');
                if (currentBid > 0) {
                    wrap.style.display = '';
                    document.getElementById('bidModalCurrentBid').textContent = fmt(currentBid);
                } else {
                    wrap.style.display = 'none';
                }

                bidModal.show();
                setTimeout(function () { document.getElementById('bidModalAmount').focus(); }, 300);
            });
        });

        document.getElementById('bidModalConfirm').addEventListener('click', function () {
            var amount = parseInt(document.getElementById('bidModalAmount').value, 10);
            if (!amount || amount < minBid) {
                document.getElementById('bidModalAmount').classList.add('is-invalid');
                return;
            }
            document.getElementById('bidModalFee').value = amount;
            document.getElementById('bidModalForm').submit();
        });
    }
}());
JS); ?>
