<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Team $team */
/** @var app\models\Transfer $transfer */
/** @var app\models\Player $player */
/** @var app\models\TransferOffer[] $offers */
/** @var app\models\TransferOffer[] $pendingOffers */
/** @var bool $windowOpen */

use app\assets\TransferMarketAsset;
use app\components\FixtureViewHelper;
use app\components\UiIconHelper;
use app\models\Transfer;
use app\models\TransferOffer;
use yii\helpers\Html;

$this->title = Yii::t('app', 'Listing: {name}', ['name' => $player->name]);
$this->params['breadcrumbs'][] = ['label' => Yii::t('app', 'Transfer Market'), 'url' => ['/transfer/market']];
$this->params['breadcrumbs'][] = $this->title;
TransferMarketAsset::register($this);

$isLoan = $transfer->transfer_type === Transfer::TYPE_LOAN;
$isActive = in_array($transfer->status, [Transfer::STATUS_LISTED, Transfer::STATUS_BID_MADE], true)
    && (int) $transfer->expires_at > time();
$canAccept = $isActive && ($isLoan || $windowOpen);
$askingFee = (int) ($transfer->asking_fee ?: $transfer->fee);
$statusMap = [
    TransferOffer::STATUS_PENDING => [Yii::t('app', 'Pending'), '#f59e0b', 'rgba(245,158,11,.15)'],
    TransferOffer::STATUS_ACCEPTED => [Yii::t('app', 'Accepted'), '#34d399', 'rgba(52,211,153,.15)'],
    TransferOffer::STATUS_REJECTED => [Yii::t('app', 'Rejected'), '#f87171', 'rgba(248,113,113,.15)'],
    TransferOffer::STATUS_WITHDRAWN => [Yii::t('app', 'Withdrawn'), '#94a3b8', 'rgba(148,163,184,.15)'],
];
?>

<div class="transfer-listing-detail">
    <div class="d-flex align-items-start justify-content-between gap-3 mb-4 flex-wrap">
        <div class="d-flex align-items-center gap-3">
            <?= UiIconHelper::renderPositionBadge((string) $player->position, true, 14, 'font-size:.72rem;padding:.25rem .45rem') ?>
            <div>
                <h1 class="h3 fw-black mb-1"><?= Html::encode($player->name) ?></h1>
                <div class="text-muted-gm">
                    <?= (int) $player->age ?> <?= Yii::t('app', 'years') ?>
                    · OVR <span class="text-gold fw-bold"><?= (int) $player->getNaturalOverall() ?></span>
                    · <?= $isLoan ? Yii::t('app', 'Loan') : Yii::t('app', 'Sale') ?>
                </div>
            </div>
        </div>
        <?= Html::a(
            '<i class="bi bi-arrow-left"></i> ' . Yii::t('app', 'My listings'),
            ['/transfer/market', 'tab' => 'mine'],
            ['class' => 'btn btn-outline-secondary btn-sm', 'encode' => false]
        ) ?>
    </div>

    <div class="listing-summary-grid mb-4">
        <div class="listing-summary-cell">
            <div class="listing-summary-label"><?= Yii::t('app', 'Asking fee') ?></div>
            <div class="listing-summary-value text-gold">€<?= number_format($askingFee, 0, ',', '.') ?></div>
        </div>
        <div class="listing-summary-cell">
            <div class="listing-summary-label"><?= Yii::t('app', 'Interested clubs') ?></div>
            <div class="listing-summary-value">🔥 <?= (int) $transfer->interested_clubs ?></div>
        </div>
        <div class="listing-summary-cell">
            <div class="listing-summary-label"><?= Yii::t('app', 'Concrete offers') ?></div>
            <div class="listing-summary-value text-success"><?= count($pendingOffers) ?></div>
        </div>
        <div class="listing-summary-cell">
            <div class="listing-summary-label"><?= Yii::t('app', 'Expiry') ?></div>
            <div class="listing-summary-value">
                <?= $transfer->expires_at ? date('d/m/Y H:i', (int) $transfer->expires_at) : '—' ?>
                <?php if ($isActive): ?>
                    <div class="listing-countdown text-warning fw-normal"
                         style="font-size:.72rem"
                         data-expires="<?= (int) $transfer->expires_at ?>"
                         data-expired="<?= Html::encode(Yii::t('app', 'Expired')) ?>"
                         data-days-unit="<?= Html::encode(Yii::t('app', 'd')) ?>"
                         data-hours-unit="<?= Html::encode(Yii::t('app', 'h')) ?>"
                         data-minutes-unit="<?= Html::encode(Yii::t('app', 'm')) ?>"
                         data-seconds-unit="<?= Html::encode(Yii::t('app', 's')) ?>"></div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="d-flex align-items-center justify-content-between gap-3 mb-3 flex-wrap">
        <div>
            <h2 class="h5 text-white mb-1"><?= Yii::t('app', 'Offers received') ?></h2>
            <p class="text-muted-gm small mb-0">
                <?= Yii::t('app', 'Interest is an estimate. Only the offers listed below can be accepted.') ?>
            </p>
        </div>
        <?php if (!$isLoan && !$windowOpen): ?>
            <span class="badge bg-danger"><?= Yii::t('app', 'Transfer window closed') ?></span>
        <?php endif; ?>
    </div>

    <?php if ($offers === []): ?>
        <div class="gm-card p-5 text-center">
            <i class="bi bi-inbox d-block mb-2 text-muted-gm" style="font-size:2rem"></i>
            <div class="text-white fw-semibold"><?= Yii::t('app', 'No concrete offers received yet.') ?></div>
            <div class="text-muted-gm small mt-1"><?= Yii::t('app', 'Interested clubs may submit an offer during a later market cycle.') ?></div>
        </div>
    <?php else: ?>
        <div class="gm-card p-0 overflow-hidden">
            <div class="table-responsive">
                <table class="table-gm w-100 mb-0">
                    <thead>
                        <tr>
                            <th><?= Yii::t('app', 'Club') ?></th>
                            <th class="text-center"><?= Yii::t('app', 'Offer') ?></th>
                            <th><?= Yii::t('app', 'Received') ?></th>
                            <th><?= Yii::t('app', 'Expiry') ?></th>
                            <th class="text-center"><?= Yii::t('app', 'Status') ?></th>
                            <th class="text-end"><?= Yii::t('app', 'Action') ?></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($offers as $offer):
                        $buyer = $offer->fromTeam;
                        $offerStatus = $statusMap[$offer->status] ?? $statusMap[TransferOffer::STATUS_WITHDRAWN];
                        $offerIsPending = $offer->status === TransferOffer::STATUS_PENDING
                            && (int) $offer->expires_at > time();
                        $buyerName = $buyer?->name ?? Yii::t('app', 'Unknown club');
                        $left = (string) ($buyer?->color_left ?: '#f59e0b');
                        $right = (string) ($buyer?->color_right ?: '#dc2626');
                        $letter = strtoupper(substr($buyerName, 0, 1));
                        $confirm = $isLoan
                            ? Yii::t('app', 'Accept the loan offer from {team} for €{amount}? The player will move immediately.', [
                                'team' => $buyerName,
                                'amount' => number_format((int) $offer->offered_fee, 0, ',', '.'),
                            ])
                            : Yii::t('app', 'Accept the offer from {team} for €{amount}? The sale will be completed immediately.', [
                                'team' => $buyerName,
                                'amount' => number_format((int) $offer->offered_fee, 0, ',', '.'),
                            ]);
                    ?>
                        <tr>
                            <td>
                                <div class="d-inline-flex align-items-center gap-2">
                                    <?= FixtureViewHelper::renderShieldSvg($left, $right, $letter, 24, 27, 'listingBuyer') ?>
                                    <span class="text-white fw-semibold"><?= Html::encode($buyerName) ?></span>
                                </div>
                            </td>
                            <td class="text-center text-gold fw-bold">€<?= number_format((int) $offer->offered_fee, 0, ',', '.') ?></td>
                            <td class="text-muted-gm small"><?= date('d/m/Y H:i', (int) $offer->created_at) ?></td>
                            <td>
                                <div class="text-muted-gm small"><?= date('d/m/Y H:i', (int) $offer->expires_at) ?></div>
                                <?php if ($offerIsPending): ?>
                                    <div class="listing-countdown text-warning"
                                         style="font-size:.7rem"
                                         data-expires="<?= (int) $offer->expires_at ?>"
                                         data-expired="<?= Html::encode(Yii::t('app', 'Expired')) ?>"
                                         data-days-unit="<?= Html::encode(Yii::t('app', 'd')) ?>"
                                         data-hours-unit="<?= Html::encode(Yii::t('app', 'h')) ?>"
                                         data-minutes-unit="<?= Html::encode(Yii::t('app', 'm')) ?>"
                                         data-seconds-unit="<?= Html::encode(Yii::t('app', 's')) ?>"></div>
                                <?php endif; ?>
                            </td>
                            <td class="text-center">
                                <span class="badge" style="color:<?= $offerStatus[1] ?>;background:<?= $offerStatus[2] ?>">
                                    <?= Html::encode($offerStatus[0]) ?>
                                </span>
                            </td>
                            <td class="text-end">
                                <?php if ($offerIsPending && $canAccept): ?>
                                    <?= Html::beginForm(
                                        ['/transfer/accept-offer', 'id' => (int) $offer->id],
                                        'post',
                                        [
                                            'class' => 'd-inline',
                                            'data-market-confirm-form' => '1',
                                            'data-confirm-message' => $confirm,
                                        ]
                                    ) ?>
                                    <button type="submit" class="btn btn-gold btn-sm">
                                        <i class="bi bi-check2-circle"></i>
                                        <?= $isLoan ? Yii::t('app', 'Accept loan now') : Yii::t('app', 'Sell now') ?>
                                    </button>
                                    <?= Html::endForm() ?>
                                <?php elseif ($offerIsPending): ?>
                                    <span class="text-muted-gm small"><?= Yii::t('app', 'Window closed') ?></span>
                                <?php else: ?>
                                    <span class="text-muted-gm">—</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($isActive): ?>
        <div class="d-flex justify-content-end mt-3">
            <?= Html::beginForm(
                ['/transfer/delist', 'id' => (int) $transfer->id],
                'post',
                [
                    'data-market-confirm-form' => '1',
                    'data-confirm-message' => Yii::t('app', 'Withdraw this listing? Pending offers will be cancelled.'),
                ]
            ) ?>
            <button type="submit" class="btn btn-outline-danger btn-sm">
                <i class="bi bi-x-circle"></i> <?= Yii::t('app', 'Withdraw listing') ?>
            </button>
            <?= Html::endForm() ?>
        </div>
    <?php endif; ?>
</div>
