<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Team $team */
/** @var app\models\TeamSponsor|null $activeSponsor */
/** @var app\models\TeamSponsor[] $offers */
/** @var app\models\TeamSponsor[] $history */
/** @var int $prestige */

use app\models\TeamSponsor;
use yii\helpers\Html;

$this->title = Yii::t('app', 'Commercial Office: Sponsors');
$this->params['breadcrumbs'][] = $this->title;
?>

<div class="sponsor-index">
    <div class="d-flex align-items-center justify-content-between mb-4 flex-wrap gap-2">
        <div>
            <h1 class="mb-0"><?= Html::encode($this->title) ?></h1>
            <p class="text-muted-gm mb-0"><?= Yii::t('app', 'Manage club partnerships and commercial renewals.') ?></p>
        </div>
        <div class="text-end text-gold ms-auto">
            <div class="d-flex align-items-center justify-content-end gap-3">
                <small class="text-muted-gm"><?= Yii::t('app', 'Club Prestige') ?></small>
                <span class="h6 mb-0"><?= (int) $prestige ?>/100</span>
            </div>
            <div class="d-flex align-items-center justify-content-end gap-3 mt-1">
                <small class="text-muted-gm"><?= Yii::t('app', 'Current Budget') ?></small>
                <span class="h4 mb-0">€<?= number_format((int) $team->budget, 0, ',', '.') ?></span>
            </div>
        </div>
    </div>

    <?php if ($activeSponsor && $activeSponsor->sponsor): ?>
        <div class="gm-card mb-4" style="border-left: 5px solid var(--gold);">
            <h3 class="h5 mb-3 text-white"><i class="bi bi-briefcase"></i> <?= Yii::t('app', 'Official Sponsor') ?></h3>
            <div class="row align-items-center">
                <div class="col-md-2 text-center">
                    <div class="mx-auto mb-0 d-flex align-items-center justify-content-center" style="width:80px;height:80px;border:2px solid var(--gold);border-radius:1rem">
                        <i class="bi bi-buildings text-gold display-5"></i>
                    </div>
                </div>
                <div class="col-md-5">
                    <h2 class="h4 text-white mb-1"><?= Html::encode($activeSponsor->sponsor->name) ?></h2>
                    <div class="text-gold small fw-bold"><?= Yii::t('app', 'ACTIVE CONTRACT') ?></div>
                    <p class="text-muted-gm small mt-2 mb-0"><?= Yii::t('app', 'Valid until end of season') ?> · <?= Yii::t('app', 'Signed') ?> <?= date('d/m/Y', (int) $activeSponsor->signed_at) ?></p>
                </div>
                <div class="col-md-5">
                    <div class="row text-center g-2 mb-3">
                        <div class="col-6">
                            <div class="p-2 rounded bg-dark border border-secondary">
                                <div class="text-muted-gm" style="font-size:.72rem"><?= Yii::t('app', 'BASE / SEASON') ?></div>
                                <div class="text-white fw-bold">€<?= number_format((int) $activeSponsor->sponsor->base_payment, 0, ',', '.') ?></div>
                            </div>
                        </div>
                        <div class="col-6">
                            <div class="p-2 rounded bg-dark border border-secondary">
                                <div class="text-muted-gm" style="font-size:.72rem"><?= Yii::t('app', 'WIN BONUS') ?></div>
                                <div class="text-success fw-bold">€<?= number_format((int) $activeSponsor->sponsor->win_bonus, 0, ',', '.') ?></div>
                            </div>
                        </div>
                    </div>
                    <?= Html::beginForm(['sponsor/terminate'], 'post', ['id' => 'frmSponsorTerminate']) ?>
                    <?= Html::endForm() ?>
                    <button type="button" class="btn btn-outline-danger btn-sm w-100"
                            onclick="window.gmConfirm(<?= Html::encode(json_encode(Yii::t('app', 'Confirm termination? A penalty will be applied.'))) ?>).then(function(ok){if(ok)document.getElementById('frmSponsorTerminate').submit();})">
                        <?= Yii::t('app', 'TERMINATE') ?>
                    </button>
                </div>
            </div>
        </div>

    <?php elseif (!empty($offers)): ?>
        <div class="gm-card mb-4">
            <h3 class="h5 mb-1 text-white"><i class="bi bi-megaphone text-gold me-2"></i><?= Yii::t('app', 'Sponsor Proposals') ?></h3>
            <p class="text-muted-gm small mb-3"><?= Yii::t('app', 'Choose a sponsor and make an offer. They may accept or decline based on your bid.') ?></p>

            <div class="row g-3">
                <?php foreach ($offers as $offer): ?>
                <?php if (!$offer->sponsor) continue; $remaining = max(0, (int) $offer->ends_at - time()); $hours = (int) floor($remaining / 3600); $mins = (int) floor(($remaining % 3600) / 60); $secs = (int) ($remaining % 60); ?>
                <div class="col-lg-4 col-md-6">
                    <div class="h-100" style="background:rgba(255,255,255,.02);border:1px solid var(--border);border-radius:.8rem;padding:1rem;display:flex;flex-direction:column">
                        <div class="d-flex align-items-center gap-2 mb-2">
                            <i class="bi bi-buildings text-info" style="font-size:1.4rem"></i>
                            <div>
                                <div class="fw-bold text-white" style="font-size:.9rem"><?= Html::encode($offer->sponsor->name) ?></div>
                                <span class="badge bg-warning text-dark js-sponsor-countdown" data-ends-at="<?= (int) $offer->ends_at ?>" style="font-size:.72rem"><i class="bi bi-clock"></i> <?= $hours ?>h <?= $mins ?>m <?= $secs ?>s</span>
                            </div>
                        </div>
                        <div class="row text-center g-2 mb-2">
                            <div class="col-6">
                                <div class="text-muted-gm" style="font-size:.72rem"><?= Yii::t('app', 'BASE / SEASON') ?></div>
                                <div class="text-white fw-bold" style="font-size:.85rem">€<?= number_format((int) $offer->sponsor->base_payment, 0, ',', '.') ?></div>
                            </div>
                            <div class="col-6">
                                <div class="text-muted-gm" style="font-size:.72rem"><?= Yii::t('app', 'WIN BONUS') ?></div>
                                <div class="text-success fw-bold" style="font-size:.85rem">€<?= number_format((int) $offer->sponsor->win_bonus, 0, ',', '.') ?></div>
                            </div>
                        </div>
                        <div class="text-muted-gm mb-2" style="font-size:.72rem">
                            <?= Yii::t('app', 'Prestige req.') ?>: <?= (int) $offer->sponsor->prestige_required ?>
                        </div>
                        <div class="mt-auto">
                            <?= Html::beginForm(['sponsor/accept', 'id' => (int) $offer->id], 'post') ?>
                                <input type="hidden" name="<?= Yii::$app->request->csrfParam ?>" value="<?= Yii::$app->request->getCsrfToken() ?>">
                                <button type="button" class="btn btn-gold btn-sm w-100 fw-bold"
                                        onclick="window.gmConfirm(<?= Html::encode(json_encode(Yii::t('app', 'Accept sponsorship from') . ' ' . $offer->sponsor->name . '?')) ?>).then(function(ok){if(ok)this.closest('form').submit();}.bind(this))">
                                    <i class="bi bi-check-circle me-1"></i><?= Yii::t('app', 'ACCEPT') ?>
                                </button>
                            <?= Html::endForm() ?>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>

    <?php else: ?>
        <div class="gm-card mb-4 text-center py-4">
            <i class="bi bi-patch-question text-muted-gm display-1 mb-3"></i>
            <h4 class="text-muted-gm"><?= Yii::t('app', 'No active sponsor') ?></h4>
            <p class="text-muted-gm small mb-0"><?= Yii::t('app', 'New sponsor proposals will arrive soon. Check back later.') ?></p>
        </div>
    <?php endif; ?>

    <?php if (!empty($history)): ?>
    <div class="gm-card">
        <h5 class="text-white fw-bold mb-3"><i class="bi bi-clock-history text-muted-gm me-2"></i><?= Yii::t('app', 'Contract History') ?></h5>
        <div class="table-responsive">
            <table class="table table-dark table-hover align-middle mb-0">
                <thead>
                <tr>
                    <th><?= Yii::t('app', 'Sponsor') ?></th>
                    <th><?= Yii::t('app', 'Sign') ?></th>
                    <th><?= Yii::t('app', 'Status') ?></th>
                    <th class="text-end"><?= Yii::t('app', 'Season Base') ?></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($history as $row): ?>
                    <tr>
                        <td><?= Html::encode($row->sponsor?->name ?? 'N/D') ?></td>
                        <td><?= date('d/m/Y', (int) $row->signed_at) ?></td>
                        <td>
                            <?php $badge = match ($row->status) { TeamSponsor::STATUS_ACTIVE => 'success', TeamSponsor::STATUS_EXPIRED => 'secondary', default => 'warning' }; ?>
                            <span class="badge bg-<?= $badge ?>"><?= strtoupper(Html::encode($row->status)) ?></span>
                        </td>
                        <td class="text-end">€<?= number_format((int) ($row->sponsor->base_payment ?? 0), 0, ',', '.') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>
</div>

<?php
$this->registerJs(<<<JS
(function() {
    function pad(n) { return String(n).padStart(2, '0'); }
    function tick() {
        document.querySelectorAll('.js-sponsor-countdown').forEach(function(el) {
            var endsAt = parseInt(el.getAttribute('data-ends-at') || '0', 10);
            if (!endsAt) return;
            var remaining = Math.max(0, endsAt - Math.floor(Date.now() / 1000));
            var h = Math.floor(remaining / 3600);
            var m = Math.floor((remaining % 3600) / 60);
            var s = remaining % 60;
            el.innerHTML = '<i class="bi bi-clock"></i> ' + h + 'h ' + pad(m) + 'm ' + pad(s) + 's';
        });
    }
    tick();
    setInterval(tick, 1000);
})();
JS
);
?>
