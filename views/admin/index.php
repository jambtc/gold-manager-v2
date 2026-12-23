<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var array<string,int> $stats */

use yii\helpers\Html;
use yii\helpers\Url;

$this->title = Yii::t('app', 'Admin Panel');
$f = Yii::$app->formatter;

// SIP-0307 lot 13: the queues that need a decision come first; the sections live in the side menu.
$queues = array_values(array_filter([
    $stats['moderation_pending'] > 0 ? [
        'n' => $stats['moderation_pending'], 'tone' => 'red',
        'title' => Yii::t('app', 'Blocked attempts in the moderation queue'),
        'sub' => Yii::t('app', 'Team names or chat stopped by the filter, to confirm or dismiss'),
        'url' => ['/admin/moderation'], 'action' => Yii::t('app', 'Review'), 'primary' => true,
    ] : null,
    $stats['flagged_messages'] > 0 ? [
        'n' => $stats['flagged_messages'], 'tone' => 'amber',
        'title' => Yii::t('app', 'Messages reported by managers'),
        'sub' => Yii::t('app', 'Read them before deciding whether to delete them'),
        'url' => ['/admin/messages'], 'action' => Yii::t('app', 'Open'), 'primary' => true,
    ] : null,
    $stats['playing'] > 0 ? [
        'n' => $stats['playing'], 'tone' => 'green',
        'title' => Yii::t('app', 'Matches in progress'),
        'sub' => Yii::t('app', 'Check the engine state'),
        'url' => ['/admin/live'], 'action' => Yii::t('app', 'Watch'), 'primary' => false,
    ] : null,
]));
$needsDecision = $stats['moderation_pending'] > 0 || $stats['flagged_messages'] > 0;
?>
<div class="ad-head">
    <div><h1><i class="bi bi-sliders" aria-hidden="true"></i><?= Html::encode(Yii::t('app', 'Admin Panel')) ?></h1></div>
</div>

<section class="ad-attn<?= $needsDecision ? ' red' : ($queues ? '' : ' calm') ?>" aria-labelledby="ad-attn-h">
    <h2 id="ad-attn-h"><i class="bi bi-bell" aria-hidden="true"></i> <?= Html::encode(Yii::t('app', 'Look at this now')) ?></h2>
    <?php if ($queues === []): ?>
        <p class="ad-attn-ok"><i class="bi bi-check-circle" aria-hidden="true"></i> <?= Html::encode(Yii::t('app', 'No report or blocked attempt to review.')) ?></p>
    <?php else: ?>
        <ul class="ad-attn-list">
            <?php foreach ($queues as $q): ?>
            <li>
                <span class="n <?= $q['tone'] ?>"><?= $f->asInteger($q['n']) ?></span>
                <span class="t"><?= Html::encode($q['title']) ?><small><?= Html::encode($q['sub']) ?></small></span>
                <a class="ad-btn-mini<?= $q['primary'] ? ' gold' : '' ?>" href="<?= Url::to($q['url']) ?>"><?= Html::encode($q['action']) ?></a>
            </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>

<div class="ad-kpis" role="list" aria-label="<?= Html::encode(Yii::t('app', 'State of the world')) ?>">
    <?php foreach ([
        [$f->asInteger($stats['managers']), Yii::t('app', 'Active managers'), ['/admin/users']],
        [$f->asInteger($stats['free_slots']), Yii::t('app', 'Free slots (Serie C)'), ['/admin/competitions']],
        [$f->asInteger($stats['competitions']), Yii::t('app', 'Leagues'), ['/admin/competitions']],
        [$stats['countries_initialized'] . '/' . $stats['countries_total'], Yii::t('app', 'Countries'), ['/admin/competitions']],
        [$f->asInteger($stats['playing']), Yii::t('app', 'In progress'), ['/admin/live']],
        [$f->asInteger($stats['scheduled']), Yii::t('app', 'Scheduled'), ['/fixture/index']],
        [$f->asInteger($stats['total_players']), Yii::t('app', 'Players'), ['/player/index']],
    ] as [$value, $label, $url]): ?>
    <a role="listitem" href="<?= Url::to($url) ?>"><b><?= Html::encode((string) $value) ?></b><span><?= Html::encode($label) ?></span></a>
    <?php endforeach; ?>
</div>

<div class="ad-grid-2">
    <section class="ad-card">
        <h2><i class="bi bi-tools" aria-hidden="true"></i> <?= Html::encode(Yii::t('app', 'Match tools')) ?></h2>
        <p class="ad-hint" style="margin:0 0 .8rem"><?= Html::encode(Yii::t('app', 'Interventions on calendar and results: each one asks for confirmation.')) ?></p>
        <div class="ad-btn-row">
            <a class="ad-btn-ghost" href="<?= Url::to(['/admin/standing-health']) ?>"><i class="bi bi-table" aria-hidden="true"></i> <?= Html::encode(Yii::t('app', 'Standings health')) ?></a>
            <a class="ad-btn-ghost" href="<?= Url::to(['/admin/cup-tools']) ?>"><i class="bi bi-diagram-3" aria-hidden="true"></i> <?= Html::encode(Yii::t('app', 'Cup tools')) ?></a>
            <a class="ad-btn-ghost" href="<?= Url::to(['/admin/friendly']) ?>"><i class="bi bi-play-circle" aria-hidden="true"></i> <?= Html::encode(Yii::t('app', 'Quick friendly')) ?></a>
        </div>
    </section>
    <section class="ad-card">
        <h2><i class="bi bi-hdd-stack" aria-hidden="true"></i> <?= Html::encode(Yii::t('app', 'System')) ?></h2>
        <p class="ad-hint" style="margin:0 0 .8rem"><?= Html::encode(Yii::t('app', 'Job scheduling, Redis queue, end-of-season prizes.')) ?></p>
        <div class="ad-btn-row">
            <a class="ad-btn-ghost" href="<?= Url::to(['/admin/orchestrator']) ?>"><i class="bi bi-clock-history" aria-hidden="true"></i> Orchestrator</a>
            <a class="ad-btn-ghost" href="<?= Url::to(['/admin/jobs']) ?>"><i class="bi bi-cpu" aria-hidden="true"></i> <?= Html::encode(Yii::t('app', 'Queued jobs')) ?></a>
            <a class="ad-btn-ghost" href="<?= Url::to(['/admin/prizes']) ?>"><i class="bi bi-cash-coin" aria-hidden="true"></i> <?= Html::encode(Yii::t('app', 'League prizes')) ?></a>
        </div>
    </section>
</div>
