<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Team $team */
/** @var bool $hasScout */
/** @var app\models\ScoutingReport[] $pending */
/** @var app\models\ScoutingReport[] $ready */
/** @var app\models\ScoutingRecommendation[] $suggestions */
/** @var string $needPosition */
/** @var int $minOverall */
/** @var int $scoutEff */
/** @var int $scoutTier */

use app\assets\ScoutingAsset;
use app\models\ScoutingRecommendation;
use yii\helpers\Html;
use yii\helpers\Url;

$this->title = Yii::t('app', 'Scouting');
$this->params['breadcrumbs'][] = $this->title;
ScoutingAsset::register($this);

$positions = [
    '' => Yii::t('app', 'All roles'),
    'GK' => Yii::t('app', 'Goalkeeper'),
    'DF' => Yii::t('app', 'Defender'),
    'MF' => Yii::t('app', 'Midfielder'),
    'WG' => Yii::t('app', 'Winger'),
    'FW' => Yii::t('app', 'Forward'),
];
?>

<div class="scouting-market py-2">
    <header class="scouting-header mb-4">
        <div>
            <h1 class="h3 fw-black mb-1"><i class="bi bi-binoculars text-gold me-2"></i><?= Yii::t('app', 'First-team scouting') ?></h1>
            <div class="text-muted-gm scouting-meta">
                <?= Yii::t('app', 'Scout efficiency') ?>: <strong><?= (int) $scoutEff ?></strong>
                · <?= Yii::t('app', 'Tier {n}', ['n' => $scoutTier]) ?>
                · <?= Yii::t('app', 'AI selections') ?>: <strong><?= count($suggestions) ?></strong>
            </div>
        </div>
        <?php if ($hasScout): ?>
            <?= Html::beginForm(['/scouting/refresh-ai-ranking'], 'post') ?>
                <button type="submit" class="btn btn-outline-secondary btn-sm">
                    <i class="bi bi-robot me-1"></i><?= Yii::t('app', 'Select best candidates') ?>
                </button>
            <?= Html::endForm() ?>
        <?php else: ?>
            <?= Html::a(Yii::t('app', 'Hire a scout'), ['/staff/view'], ['class' => 'btn btn-outline-gold btn-sm']) ?>
        <?php endif; ?>
    </header>

    <?php if (!$hasScout): ?>
        <section class="gm-card text-center py-5">
            <i class="bi bi-binoculars scouting-empty-icon"></i>
            <h2 class="h5 text-white mt-3"><?= Yii::t('app', 'No scout in squad') ?></h2>
            <p class="text-muted-gm"><?= Yii::t('app', 'Hire a scout to search players outside your club.') ?></p>
        </section>
    <?php else: ?>
        <?php // SIP-0307 lotto 3: the permanent search request is a compact bar, not a card at the same weight as the picks. ?>
        <section class="scouting-filter mb-4">
            <div>
                <h2 class="scouting-filter-title"><i class="bi bi-funnel text-gold me-2"></i><?= Yii::t('app', 'Persistent search request') ?></h2>
                <p class="text-muted-gm mb-0"><?= Yii::t('app', 'The scout uses these filters for automatic and AI recommendations.') ?></p>
            </div>
            <?= Html::beginForm(['/scouting/save-needs'], 'post', ['class' => 'scouting-filter-form']) ?>
                <?= Html::dropDownList('need_position', $needPosition, $positions, [
                    'class' => 'form-select form-select-sm',
                    'aria-label' => Yii::t('app', 'Role'),
                ]) ?>
                <label class="scouting-ovr-filter">
                    <span><?= Yii::t('app', 'Minimum OVR') ?></span>
                    <?= Html::input('number', 'min_ovr', (string) $minOverall, [
                        'class' => 'form-control form-control-sm',
                        'min' => 0,
                        'max' => 99,
                    ]) ?>
                </label>
                <button type="submit" class="btn btn-gold btn-sm"><i class="bi bi-check2 me-1"></i><?= Yii::t('app', 'Apply') ?></button>
            <?= Html::endForm() ?>
        </section>

        <?php if ($suggestions !== []): ?>
            <?php // SIP-0307 lotto 3: scout picks carry a real decision deadline, so they are the dominant zone. ?>
            <section class="scouting-today mb-4">
                <h2 class="scouting-today-title"><i class="bi bi-stars me-2"></i><?= Yii::t('app', 'Scout selections') ?></h2>
                <div class="scouting-picks">
                    <?php foreach ($suggestions as $suggestion): ?>
                        <?php if (!$suggestion->player) continue; $payload = json_decode((string) $suggestion->ai_payload_json, true) ?: []; ?>
                        <?php
                        $pros = array_slice((array) ($payload['pros'] ?? []), 0, 3);
                        $cons = array_slice((array) ($payload['cons'] ?? []), 0, 3);
                        ?>
                        <article class="scouting-pick">
                            <span class="scouting-pick-rank">#<?= (int) ($suggestion->ai_rank ?: 1) ?></span>
                            <div>
                                <h3 class="scouting-pick-name"><?= Html::encode($suggestion->player->name) ?></h3>
                                <div class="scouting-pick-sub"><?= Html::encode($suggestion->player->position) ?> · OVR <?= (int) $suggestion->player->getNaturalOverall() ?> · <?= Yii::t('app', 'AI score') ?> <?= (int) $suggestion->ai_score ?></div>
                                <p><?= Html::encode((string) ($suggestion->ai_reason ?: $suggestion->reason_text)) ?></p>
                                <?php if ($pros !== [] || $cons !== []): ?>
                                    <div class="scouting-badges">
                                        <?php foreach ($pros as $pro): ?>
                                            <span class="scouting-badge scouting-pro"><?= Html::encode((string) $pro) ?></span>
                                        <?php endforeach; ?>
                                        <?php foreach ($cons as $con): ?>
                                            <span class="scouting-badge scouting-con"><?= Html::encode((string) $con) ?></span>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>
                                <?php if ($suggestion->expires_at !== null): ?>
                                    <div class="scouting-expiry" title="<?= Html::encode(Yii::$app->formatter->asDatetime((int) $suggestion->expires_at, 'php:d/m/Y H:i')) ?>">
                                        <i class="bi bi-clock"></i>
                                        <span><?= Yii::t('app', 'Decision deadline') ?>:</span>
                                        <strong class="scouting-countdown"
                                                data-expires-at="<?= (int) $suggestion->expires_at ?>"
                                                data-expired-label="<?= Html::encode(Yii::t('app', 'Expired - removed on refresh')) ?>">
                                            <?= Yii::$app->formatter->asDatetime((int) $suggestion->expires_at, 'php:d/m/Y H:i') ?>
                                        </strong>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <div class="scouting-pick-actions">
                                <?= Html::a(
                                    '<i class="bi bi-person-lines-fill"></i><span>' . Yii::t('app', 'Player details') . '</span>',
                                    ['/player/view', 'id' => (int) $suggestion->player_id, 'back' => Url::current()],
                                    ['class' => 'btn btn-outline-secondary btn-sm', 'encode' => false]
                                ) ?>
                                <?= Html::beginForm(['/scouting/scout'], 'post') ?>
                                    <?= Html::hiddenInput('player_id', (string) $suggestion->player_id) ?>
                                    <button class="btn btn-gold btn-sm" type="submit"><i class="bi bi-binoculars"></i><span><?= Yii::t('app', 'Observe') ?></span></button>
                                <?= Html::endForm() ?>
                                <?= Html::beginForm(['/scouting/dismiss-suggestion', 'id' => (int) $suggestion->id], 'post') ?>
                                    <button class="btn btn-outline-secondary btn-sm scouting-dismiss" type="submit"><i class="bi bi-x-lg"></i><span><?= Yii::t('app', 'Remove') ?></span></button>
                                <?= Html::endForm() ?>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php $activeReports = array_merge($pending, $ready); ?>
        <?php if ($activeReports !== []): ?>
            <?php // SIP-0307 lotto 3: reports under observation have no deadline: lighter consultation list. ?>
            <section class="gm-card mb-4">
                <h2 class="scouting-ref-label"><i class="bi bi-eye me-2"></i><?= Yii::t('app', 'Players under observation') ?></h2>
                <div class="scouting-simple-list">
                    <?php foreach ($activeReports as $report): ?>
                        <div>
                            <span><?= Html::encode($report->player !== null ? $report->player->name : ('#' . $report->player_id)) ?></span>
                            <?php if ($report->status === 'pending'): ?>
                                <span><span class="scouting-status is-pending"><?= Yii::t('app', 'Analyzing') ?></span></span>
                            <?php else: ?>
                                <span><span class="scouting-status is-ready"><?= Yii::t('app', 'Ready') ?></span></span>
                                <?= Html::a(Yii::t('app', 'View'), ['/scouting/report', 'id' => (int) $report->id], ['class' => 'btn btn-outline-secondary btn-sm']) ?>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>

    <?php endif; ?>
</div>
