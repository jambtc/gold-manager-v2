<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Team $team */
/** @var app\models\TeamSponsor|null $activeSponsor */
/** @var app\models\TeamSponsor[] $offers */
/** @var app\models\TeamSponsor[] $history */
/** @var string $historyTab 'contracts' | 'lapsed' */
/** @var array{contracts:int,lapsed:int} $historyCounts */
/** @var yii\data\Pagination $historyPagination */
/** @var int $prestige */

use app\assets\SponsorIndexAsset;
use app\models\TeamSponsor;
use yii\helpers\Html;
use yii\helpers\Url;
use yii\widgets\LinkPager;

SponsorIndexAsset::register($this);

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
                    <button type="submit" form="frmSponsorTerminate" class="btn btn-outline-danger btn-sm w-100"
                            data-gm-confirm="<?= Html::encode(Yii::t('app', 'Confirm termination? A penalty will be applied.')) ?>">
                        <?= Yii::t('app', 'TERMINATE') ?>
                    </button>
                </div>
            </div>
        </div>

    <?php elseif (!empty($offers)): ?>
        <div class="gm-card mb-4">
            <h3 class="h5 mb-1 text-white"><i class="bi bi-megaphone text-gold me-2"></i><?= Yii::t('app', 'Sponsor Proposals') ?></h3>
            <p class="text-muted-gm small mb-3"><?= Yii::t('app', 'Pick one proposal: accepting it signs the contract and the other proposals lapse.') ?></p>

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
                                <button type="submit" class="btn btn-gold btn-sm w-100 fw-bold"
                                        data-gm-confirm="<?= Html::encode(Yii::t('app', 'Accept sponsorship from {name}? The other proposals will lapse.', ['name' => $offer->sponsor->name])) ?>">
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

    <?php if ($historyCounts['contracts'] + $historyCounts['lapsed'] > 0): ?>
    <div class="gm-card">
        <h5 class="text-white fw-bold mb-3"><i class="bi bi-clock-history text-muted-gm me-2"></i><?= Yii::t('app', 'Contract History') ?></h5>
        <?php /* Issue #79: signed contracts and lapsed proposals are separate tabs. */ ?>
        <ul class="nav nav-pills sponsor-history-tabs mb-3">
            <?php foreach (['contracts' => Yii::t('app', 'Contracts'), 'lapsed' => Yii::t('app', 'Lapsed proposals')] as $tab => $tabLabel): ?>
                <li class="nav-item">
                    <a class="nav-link<?= $historyTab === $tab ? ' active' : '' ?>" href="<?= Url::to(['/sponsor/index', 'history' => $tab]) ?>"<?= $historyTab === $tab ? ' aria-current="page"' : '' ?>>
                        <?= Html::encode($tabLabel) ?> <span class="badge bg-secondary ms-1"><?= (int) $historyCounts[$tab] ?></span>
                    </a>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php if ($history === []): ?>
            <p class="text-muted-gm small mb-0"><?= $historyTab === 'lapsed' ? Yii::t('app', 'No lapsed proposals.') : Yii::t('app', 'No signed contracts yet.') ?></p>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table-gm align-middle mb-0">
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
                        <td><?= Html::encode($row->sponsor->name ?? 'N/D') ?></td>
                        <td><?= date('d/m/Y', (int) $row->signed_at) ?></td>
                        <td>
                            <?php $badge = match ($row->status) { TeamSponsor::STATUS_ACTIVE => 'success', TeamSponsor::STATUS_EXPIRED => 'secondary', default => 'warning' }; ?>
                            <span class="badge bg-<?= $badge ?>"><?= Html::encode($row->historyStatusLabel()) ?></span>
                        </td>
                        <td class="text-end">€<?= number_format((int) ($row->sponsor->base_payment ?? 0), 0, ',', '.') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($historyPagination->getPageCount() > 1): ?>
            <nav class="mt-3" aria-label="<?= Html::encode(Yii::t('app', 'Sponsor history pages')) ?>">
                <?= LinkPager::widget([
                    'pagination' => $historyPagination,
                    'options' => ['class' => 'pagination pagination-sm flex-wrap mb-0'],
                    'linkOptions' => ['class' => 'page-link'],
                    'pageCssClass' => 'page-item',
                    'prevPageCssClass' => 'page-item prev',
                    'nextPageCssClass' => 'page-item next',
                    'disabledListItemSubTagOptions' => ['tag' => 'span', 'class' => 'page-link'],
                    'activePageCssClass' => 'active',
                    'disabledPageCssClass' => 'disabled',
                ]) ?>
            </nav>
        <?php endif; ?>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</div>
