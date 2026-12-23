<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Team|null $team */
/** @var array<int,array<string,mixed>> $loanRows */
/** @var app\models\Transfer[] $myLoanListings */
/** @var app\models\TransferOffer[] $incomingLoanOffers */
/** @var app\models\Transfer[] $borrowedTransfers */
/** @var app\models\TransferOffer[] $myLoanOffersSent */
/** @var app\components\PlayerValuator $valuator */
/** @var string $q */
/** @var string $pos */
/** @var int $minSkill */
/** @var int $maxFee */
/** @var int $maxAge */
/** @var int $loanTotal */
/** @var int $pendingCount */

use app\assets\TransferMarketAsset;
use app\components\FixtureViewHelper;
use app\components\PlayerAttributeHelper;
use app\components\UiIconHelper;
use app\models\Transfer;
use yii\helpers\Html;
use yii\helpers\Url;

$this->title = Yii::t('app', 'Loan Market');
$this->params['breadcrumbs'][] = $this->title;
TransferMarketAsset::register($this);

$loanOfferNow = time();
$loanOfferUrgencyWindow = 6 * 3600;
// Offerte di prestito ricevute che scadono entro la finestra di urgenza.
$urgentLoanOffers = array_values(array_filter($incomingLoanOffers, static function ($offer) use ($loanOfferNow, $loanOfferUrgencyWindow): bool {
    $remaining = (int) $offer->expires_at - $loanOfferNow;
    return $offer->player !== null && $remaining > 0 && $remaining <= $loanOfferUrgencyWindow;
}));

$backUrl = Url::to([
    '/transfer/loans',
    'q' => $q,
    'pos' => $pos,
    'min_skill' => $minSkill,
    'max_fee' => $maxFee,
    'max_age' => $maxAge,
]);

$footLbl = static fn(string $f): string => match ($f) {
    'R' => Yii::t('app', 'Right foot'),
    'L' => Yii::t('app', 'Left foot'),
    'LR' => Yii::t('app', 'Amb.'),
    default => $f,
};
?>

<div class="transfer-market">
    <div class="d-flex align-items-center justify-content-between mb-4 flex-wrap gap-3">
        <div>
            <h1 class="h3 fw-black mb-0"><?= Yii::t('app', 'Loan Market') ?></h1>
            <p class="text-muted-gm mb-0">
                <?= (int) $loanTotal ?> <?= Yii::t('app', 'loan listings') ?>
                · <?= (int) $pendingCount ?> <?= Yii::t('app', 'pending offers') ?>
            </p>
        </div>
        <?php if ($team): ?>
            <div class="gm-card py-2 px-3 text-end" style="min-width:170px">
                <div class="text-gold fw-black fs-5">€<?= number_format((int) $team->budget, 0, ',', '.') ?></div>
                <div class="text-muted-gm" style="font-size:.7rem"><?= Yii::t('app', 'Available budget') ?></div>
            </div>
        <?php endif; ?>
    </div>

    <?php if ($urgentLoanOffers !== []): ?>
    <section class="gm-card market-urgent mb-4" aria-labelledby="loan-urgent-title">
        <h2 class="market-urgent-title" id="loan-urgent-title">
            <i class="bi bi-lightning-fill" aria-hidden="true"></i> <?= Yii::t('app', 'An incoming loan offer is about to expire') ?>
        </h2>
        <?php foreach ($urgentLoanOffers as $urgentOffer):
            $uoPlayer = $urgentOffer->player;
            $uoTeamName = $urgentOffer->fromTeam?->name ?? Yii::t('app', 'Unknown club');
            $uoAmount = number_format((int) $urgentOffer->offered_fee, 0, ',', '.');
        ?>
        <div class="market-urgent-row">
            <div class="market-urgent-who">
                <?= UiIconHelper::renderPositionBadge((string) $uoPlayer->position, true, 10, 'font-size:.72rem;padding:.1rem .36rem') ?>
                <div>
                    <div class="market-urgent-name"><?= Html::encode($uoPlayer->name) ?></div>
                    <div class="market-urgent-meta">
                        <?= Html::encode($uoTeamName) ?> · €<?= $uoAmount ?>
                        · <span class="auction-countdown market-urgent-countdown" data-expires="<?= (int) $urgentOffer->expires_at ?>" data-prefix="<?= Html::encode(Yii::t('app', 'expires in')) ?> ">--</span>
                    </div>
                </div>
            </div>
            <?= Html::beginForm(
                ['/transfer/accept-offer', 'id' => (int) $urgentOffer->id],
                'post',
                [
                    'class' => 'd-inline',
                    'data-market-confirm-form' => '1',
                    'data-confirm-message' => Yii::t('app', 'Accept the loan offer from {team} for €{amount}? The player will move immediately.', [
                        'team' => $uoTeamName,
                        'amount' => $uoAmount,
                    ]),
                ]
            ) ?>
                <button type="submit" class="btn btn-gold btn-sm">
                    <i class="bi bi-check2-circle" aria-hidden="true"></i> <?= Yii::t('app', 'Accept loan now') ?>
                </button>
            <?= Html::endForm() ?>
        </div>
        <?php endforeach; ?>
    </section>
    <?php endif; ?>

    <form method="get" action="<?= Html::encode(Url::to(['/transfer/loans'])) ?>" class="gm-card py-3 px-4 mb-4 d-flex align-items-center gap-3 flex-wrap">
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
            <option value="FW" <?= $pos === 'FW' ? 'selected' : '' ?> style="background:#0f172a">FW</option>
        </select>
        <input type="number" name="min_skill" value="<?= (int) $minSkill ?>" min="0" max="99" placeholder="<?= Yii::t('app', 'Min OVR') ?>"
               style="width:100px;<?= $selStyle ?>">
        <input type="number" name="max_fee" value="<?= (int) $maxFee ?>" min="0" placeholder="<?= Yii::t('app', 'Max price') ?>"
               style="width:130px;<?= $selStyle ?>">
        <input type="number" name="max_age" value="<?= (int) $maxAge ?>" min="0" max="45" placeholder="<?= Yii::t('app', 'Max age') ?>"
               style="width:100px;<?= $selStyle ?>">
        <button type="submit" class="btn btn-gold btn-sm px-4"><?= Yii::t('app', 'Filter') ?></button>
        <a href="<?= Html::encode(Url::to(['/transfer/loans'])) ?>" class="btn btn-outline-secondary btn-sm"><?= Yii::t('app', 'Reset') ?></a>
    </form>

    <div class="gm-card p-0 overflow-hidden mb-4">
        <div class="px-4 py-3 border-bottom" style="border-color:var(--border)!important">
            <h3 class="h6 text-white mb-0"><?= Yii::t('app', 'Available loans') ?></h3>
        </div>
        <?php if (empty($loanRows)): ?>
            <div class="p-5 text-center">
                <i class="bi bi-hourglass d-block mb-3 text-muted-gm" style="font-size:3rem;opacity:.35"></i>
                <p class="text-muted-gm mb-0"><?= Yii::t('app', 'No loan listings available right now.') ?></p>
            </div>
        <?php else: ?>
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
                        <?php foreach ($loanRows as $row): ?>
                            <?php
                            /** @var app\models\Player|null $p */
                            $p = $row['player'] ?? null;
                            if (!$p) { continue; }
                            /** @var app\models\Transfer|null $transfer */
                            $transfer = $row['transfer'] ?? null;
                            /** @var app\models\Team|null $sourceTeam */
                            $sourceTeam = $row['team'] ?? null;
                            $ask = (int) ($row['askingFee'] ?? 0);
                            $salaryAsk = (int) ($row['salaryAsk'] ?? 0);
                            $expiresAt = (int) ($row['expiresAt'] ?? 0);
                            $talents = PlayerAttributeHelper::talents($p, 2);
                            ?>
                            <tr<?= $expiresAt > 0 ? ' data-expire-lock="order"' : '' ?>>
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
                                    <span class="badge" style="background:rgba(59,130,246,.25);color:#93c5fd;font-size:.74rem"><?= Yii::t('app', 'Loan') ?></span>
                                    <?php if ($salaryAsk > 0): ?>
                                        <div style="font-size:.74rem;color:var(--text-secondary);margin-top:.2rem">
                                            <?= Yii::t('app', 'Salary ask') ?>: €<?= number_format($salaryAsk, 0, ',', '.') ?>/<?= Yii::t('app', 'yr') ?>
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
                                </td>
                                <td class="text-end">
                                    <div class="d-inline-flex gap-1 align-items-center">
                                        <?= Html::a('<i class="bi bi-person"></i>', ['/player/view', 'id' => $p->id, 'back' => $backUrl], ['class' => 'btn btn-outline-secondary btn-sm', 'encode' => false, 'title' => Yii::t('app', 'Card')]) ?>
                                        <button type="button" class="btn btn-gold btn-sm js-bid-open"
                                                data-player="<?= Html::encode($p->name) ?>"
                                                data-action="<?= Html::encode(Url::to(['/transfer/make-offer', 'id' => (int) $transfer?->id])) ?>"
                                                data-ask="<?= $ask ?>"
                                                data-type="<?= Yii::t('app', 'Loan') ?>"
                                                data-current-bid="0">
                                            <?= Yii::t('app', 'Bid') ?>
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <div class="row g-4">
        <div class="col-lg-6">
            <div class="gm-card h-100">
                <h3 class="h6 text-white mb-3"><?= Yii::t('app', 'Outgoing loans') ?></h3>
                <?php if (empty($myLoanListings)): ?>
                    <p class="text-muted-gm mb-0"><?= Yii::t('app', 'No players listed for loan.') ?></p>
                <?php else: ?>
                    <?php
                    $offerCountByTransfer = [];
                    foreach ($incomingLoanOffers as $offer) {
                        $offerCountByTransfer[(int) $offer->transfer_id] = ($offerCountByTransfer[(int) $offer->transfer_id] ?? 0) + 1;
                    }
                    foreach ($myLoanListings as $transfer):
                        $p = $transfer->player;
                        if (!$p) { continue; }
                    ?>
                    <div class="d-flex justify-content-between align-items-start py-2 border-bottom" style="border-color:var(--border)!important">
                        <div>
                            <div class="d-flex align-items-center gap-2">
                                <?= UiIconHelper::renderPositionBadge((string) $p->position, true, 9, 'font-size:.72rem;padding:.1rem .36rem') ?>
                                <span class="text-white small fw-bold"><?= Html::encode($p->name) ?></span>
                            </div>
                            <div class="text-muted-gm" style="font-size:.72rem">
                                <?= Yii::t('app', 'Loan') ?> · €<?= number_format((int) ($transfer->asking_fee ?: $transfer->fee), 0, ',', '.') ?>
                                · <?= Yii::t('app', 'expires') ?> <?= $transfer->loan_ends_at ? date('d/m/Y H:i', (int) $transfer->loan_ends_at) : '—' ?>
                                <?php if (($offerCountByTransfer[(int) $transfer->id] ?? 0) > 0): ?>
                                    <br><span class="text-warning fw-bold"><?= $offerCountByTransfer[(int) $transfer->id] ?> <?= Yii::t('app', 'pending offers') ?></span>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?= Html::beginForm(['/transfer/delist', 'id' => (int) $transfer->id], 'post', ['class' => 'd-inline']) ?>
                            <button class="btn btn-outline-danger btn-sm" type="button"
                                    onclick="window.gmConfirm('<?= Yii::t('app', 'Withdraw loan listing for') ?> <?= Html::encode($p->name) ?>?').then(function(ok){if(ok)this.closest('form').submit();}.bind(this))">
                                <?= Yii::t('app', 'Withdraw') ?>
                            </button>
                        <?= Html::endForm() ?>
                    </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>

        <div class="col-lg-6">
            <div class="gm-card h-100">
                <h3 class="h6 text-white mb-3"><?= Yii::t('app', 'Incoming loans') ?></h3>
                <?php if (empty($borrowedTransfers)): ?>
                    <p class="text-muted-gm mb-3"><?= Yii::t('app', 'No players currently on loan to your club.') ?></p>
                <?php else: ?>
                    <div class="mb-3">
                        <?php foreach ($borrowedTransfers as $loan): ?>
                            <?php $p = $loan->player; if (!$p) { continue; } ?>
                            <div class="d-flex justify-content-between align-items-start py-2 border-bottom" style="border-color:var(--border)!important">
                                <div>
                                    <div class="d-flex align-items-center gap-2">
                                        <?= UiIconHelper::renderPositionBadge((string) $p->position, true, 9, 'font-size:.72rem;padding:.1rem .36rem') ?>
                                        <span class="text-white small fw-bold"><?= Html::encode($p->name) ?></span>
                                    </div>
                                    <div class="text-muted-gm" style="font-size:.72rem">
                                        <?= Yii::t('app', 'Loan from') ?> <?= Html::encode($loan->fromTeam?->name ?? '-') ?>
                                        · <?= Yii::t('app', 'Loan expires') ?> <?= $loan->loan_ends_at ? date('d/m/Y H:i', (int) $loan->loan_ends_at) : '—' ?>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <h4 class="h6 text-white mb-3"><?= Yii::t('app', 'Loan offers received') ?></h4>
                <?php if (empty($incomingLoanOffers)): ?>
                    <p class="text-muted-gm mb-0"><?= Yii::t('app', 'No pending loan offers.') ?></p>
                <?php else: ?>
                    <?php foreach ($incomingLoanOffers as $offer): ?>
                        <?php $p = $offer->player; if (!$p) { continue; } ?>
                        <div class="d-flex justify-content-between align-items-start py-2 border-bottom" style="border-color:var(--border)!important">
                            <div>
                                <div class="d-flex align-items-center gap-2">
                                    <?= UiIconHelper::renderPositionBadge((string) $p->position, true, 9, 'font-size:.72rem;padding:.1rem .36rem') ?>
                                    <span class="text-white small fw-bold"><?= Html::encode($p->name) ?></span>
                                </div>
                                <div class="text-muted-gm" style="font-size:.72rem">
                                    <?= Html::encode($offer->fromTeam?->name ?? '-') ?> · €<?= number_format((int) $offer->offered_fee, 0, ',', '.') ?>
                                    · <?= Yii::t('app', 'expires') ?> <?= date('d/m/Y H:i', (int) $offer->expires_at) ?>
                                </div>
                            </div>
                            <div class="d-flex gap-1">
                                <?= Html::beginForm(['/transfer/accept-offer', 'id' => (int) $offer->id], 'post', ['class' => 'd-inline']) ?>
                                    <button type="button" class="btn btn-gold btn-sm"
                                            onclick="window.gmConfirm('<?= Yii::t('app', 'Accept loan offer for') ?> <?= Html::encode($p->name) ?>?').then(function(ok){if(ok)this.closest('form').submit();}.bind(this))">
                                        <?= Yii::t('app', 'Accept') ?>
                                    </button>
                                <?= Html::endForm() ?>
                                <?= Html::beginForm(['/transfer/reject-offer', 'id' => (int) $offer->id], 'post', ['class' => 'd-inline']) ?>
                                    <button type="button" class="btn btn-outline-danger btn-sm"
                                            onclick="window.gmConfirm('<?= Yii::t('app', 'Reject loan offer for') ?> <?= Html::encode($p->name) ?>?').then(function(ok){if(ok)this.closest('form').submit();}.bind(this))">
                                        <?= Yii::t('app', 'Reject') ?>
                                    </button>
                                <?= Html::endForm() ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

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
                    </div>
                    <label class="text-muted-gm small d-block mb-1" for="bidModalAmount"><?= Yii::t('app', 'Your bid (€)') ?></label>
                    <input type="number" id="bidModalAmount" min="1" step="1000" value="0"
                           class="form-control bg-dark text-white border-secondary">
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
        document.querySelectorAll('.js-bid-open').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var ask        = parseInt(btn.dataset.ask || '0', 10);
                var currentBid = parseInt(btn.dataset.currentBid || '0', 10);
                var fmt        = function (n) { return '€' + n.toLocaleString('it-IT'); };

                document.getElementById('bidModalLabel').textContent = btn.dataset.player || '—';
                document.getElementById('bidModalType').textContent  = btn.dataset.type   || '';
                document.getElementById('bidModalAsk').textContent   = fmt(ask);
                document.getElementById('bidModalForm').action       = btn.dataset.action || '';
                document.getElementById('bidModalAmount').value      = currentBid > 0 ? currentBid : ask;

                bidModal.show();
                setTimeout(function () { document.getElementById('bidModalAmount').focus(); }, 300);
            });
        });

        document.getElementById('bidModalConfirm').addEventListener('click', function () {
            var amount = parseInt(document.getElementById('bidModalAmount').value, 10);
            if (!amount || amount < 1) { return; }
            document.getElementById('bidModalFee').value = amount;
            document.getElementById('bidModalForm').submit();
        });
    }
}());
JS); ?>
