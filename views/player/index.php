<?php

/** @var yii\web\View $this */
/** @var app\models\Player[] $players */
/** @var yii\data\Pagination $pagination */
/** @var array{q:string,position:string,youth:string} $filters */

use app\components\UiIconHelper;
use yii\helpers\Html;
use yii\helpers\Url;
use yii\widgets\LinkPager;

$this->title = Yii::t('app', 'Players');
$positions = ['' => Yii::t('app', 'All roles'), 'GK' => 'GK', 'DF' => 'DF', 'MF' => 'MF', 'WG' => 'WG', 'FW' => 'FW'];
$rosters = ['' => Yii::t('app', 'All rosters'), '0' => Yii::t('app', 'First team'), '1' => Yii::t('app', 'Youth')];
$fmtPct = static fn(int $v): string => Html::tag('span', $v . '%', [
    'style' => 'color:' . ($v >= 80 ? 'var(--accent-green)' : ($v >= 55 ? 'var(--gold)' : 'var(--accent-red)')),
]);
?>

<div class="py-4">
    <div class="d-flex align-items-center justify-content-between mb-4">
        <div>
            <h1 class="h3 fw-black mb-1">
                <i class="bi bi-person-badge text-gold me-2"></i><?= Yii::t('app', 'Players') ?>
            </h1>
            <div class="text-muted-gm small">
                <?= Yii::t('app', '{count} players found', ['count' => (int) $pagination->totalCount]) ?>
            </div>
        </div>
        <?= Html::a('<i class="bi bi-arrow-left"></i> Admin', ['/admin/index'], ['class' => 'btn btn-outline-gold btn-sm', 'encode' => false]) ?>
    </div>

    <div class="gm-card p-3 mb-3">
        <?= Html::beginForm(['/player/index'], 'get', ['class' => 'row g-2 align-items-end']) ?>
            <div class="col-12 col-md-5">
                <label class="form-label small text-muted-gm mb-1"><?= Yii::t('app', 'Search') ?></label>
                <?= Html::textInput('q', $filters['q'], [
                    'class' => 'form-control form-control-sm bg-dark text-white border-secondary',
                    'placeholder' => Yii::t('app', 'Player, team or nationality'),
                ]) ?>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small text-muted-gm mb-1"><?= Yii::t('app', 'Role') ?></label>
                <?= Html::dropDownList('position', $filters['position'], $positions, [
                    'class' => 'form-select form-select-sm bg-dark text-white border-secondary',
                ]) ?>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small text-muted-gm mb-1"><?= Yii::t('app', 'Roster') ?></label>
                <?= Html::dropDownList('youth', $filters['youth'], $rosters, [
                    'class' => 'form-select form-select-sm bg-dark text-white border-secondary',
                ]) ?>
            </div>
            <div class="col-12 col-md-3 d-flex gap-2 justify-content-md-end">
                <button type="submit" class="btn btn-gold btn-sm">
                    <i class="bi bi-search"></i> <?= Yii::t('app', 'Filter') ?>
                </button>
                <?= Html::a(Yii::t('app', 'Reset'), ['/player/index'], ['class' => 'btn btn-outline-secondary btn-sm']) ?>
            </div>
        <?= Html::endForm() ?>
    </div>

    <div class="gm-card p-0 overflow-hidden">
        <div class="table-responsive">
            <table class="table-gm w-100 mb-0" style="font-size:.82rem">
                <thead>
                    <tr>
                        <th style="width:54px"><?= Yii::t('app', 'Pos') ?></th>
                        <th><?= Yii::t('app', 'Player') ?></th>
                        <th><?= Yii::t('app', 'Team') ?></th>
                        <th class="text-center"><?= Yii::t('app', 'Age') ?></th>
                        <th class="text-center"><?= Yii::t('app', 'Ovr') ?></th>
                        <th class="text-center"><?= Yii::t('app', 'Gen') ?></th>
                        <th class="text-center"><?= Yii::t('app', 'For%') ?></th>
                        <th class="text-center"><?= Yii::t('app', 'Fr%') ?></th>
                        <th class="text-center"><?= Yii::t('app', 'Cond.') ?></th>
                        <th class="text-center"><?= Yii::t('app', 'Roster') ?></th>
                        <th class="text-end"></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($players)): ?>
                        <tr>
                            <td colspan="11" class="text-center text-muted-gm py-4"><?= Yii::t('app', 'No players found.') ?></td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($players as $player): ?>
                        <?php $team = $player->team; ?>
                        <tr>
                            <td><?= UiIconHelper::renderPositionBadge((string) $player->position, true, 10, 'font-size:.62rem;padding:.14rem .34rem') ?></td>
                            <td>
                                <div class="fw-semibold text-white" style="white-space:nowrap">
                                    <?php if (!empty($player->nationality)): ?><?= UiIconHelper::flagImg((string) $player->nationality, 16) ?> <?php endif; ?>
                                    <?= Html::encode((string) $player->name) ?>
                                </div>
                                <div class="text-muted-gm small">
                                    #<?= (int) $player->id ?> · <?= Html::encode((string) $player->nationality) ?>
                                </div>
                            </td>
                            <td class="text-muted-gm">
                                <?= $team
                                    ? Html::a((string) $team->name, ['/club/' . (int) $team->id], ['class' => 'text-decoration-none text-muted-gm'])
                                    : Yii::t('app', 'Free agent') ?>
                            </td>
                            <td class="text-center text-muted-gm"><?= (int) $player->age ?></td>
                            <td class="text-center fw-bold" style="color:var(--gold)"><?= (int) $player->getNaturalOverall() ?></td>
                            <td class="text-center text-muted-gm"><?= (int) $player->general_skill ?></td>
                            <td class="text-center"><?= $fmtPct((int) $player->form) ?></td>
                            <td class="text-center"><?= $fmtPct((int) $player->freshness) ?></td>
                            <td class="text-center"><?= $fmtPct((int) $player->condition) ?></td>
                            <td class="text-center">
                                <?php if ((int) $player->is_youth === 1): ?>
                                    <span class="badge" style="background:rgba(59,130,246,.15);color:#60a5fa"><?= Yii::t('app', 'Youth') ?></span>
                                <?php else: ?>
                                    <span class="badge" style="background:rgba(34,197,94,.15);color:#22c55e"><?= Yii::t('app', 'First team') ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="text-end pe-3">
                                <?= Html::a('<i class="bi bi-eye"></i>', ['/player/view', 'id' => $player->id, 'back' => Url::to(['/player/index', 'q' => $filters['q'], 'position' => $filters['position'], 'youth' => $filters['youth']])], [
                                    'class' => 'btn btn-outline-gold btn-sm py-0 px-2',
                                    'encode' => false,
                                    'title' => Yii::t('app', 'Details'),
                                ]) ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="mt-3">
        <?= LinkPager::widget([
            'pagination' => $pagination,
            'options' => ['class' => 'pagination pagination-sm mb-0'],
            'linkOptions' => ['class' => 'page-link'],
            'pageCssClass' => 'page-item',
            'activePageCssClass' => 'active',
            'disabledPageCssClass' => 'disabled',
        ]) ?>
    </div>
</div>
