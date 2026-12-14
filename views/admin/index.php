<?php

/** @var yii\web\View $this */
/** @var array $stats */

use yii\helpers\Html;
use yii\helpers\Url;

$this->title = Yii::t('app', 'Admin Panel');
?>

<div class="py-4">

    <!-- Header -->
    <div class="d-flex align-items-center mb-4">
        <h1 class="h3 fw-black mb-0 me-3"><?= Yii::t('app', 'Admin Panel') ?></h1>
        <span class="badge bg-danger px-2"><?= Yii::t('app', 'Admin') ?></span>
        <span class="ms-3 text-muted-gm small"><?= Yii::t('app', 'Season') ?> <?= (int)$stats['season'] ?></span>
    </div>

    <!-- Stats cards -->
    <div class="row g-3 mb-5">
        <?php foreach ([
            ['bi-people-fill',          Yii::t('app', 'Active managers'),   $stats['managers'],                                                  'var(--accent-blue)',    ['/admin/users']],
            ['bi-controller',           Yii::t('app', 'Free slots (B)'),   $stats['free_slots'],                                                'var(--accent-green)',   ['/admin/competitions']],
            ['bi-trophy-fill',          Yii::t('app', 'Leagues'),           $stats['competitions'],                                              'var(--gold)',           ['/standing/index']],
            ['bi-globe',                Yii::t('app', 'Countries'),         $stats['countries_initialized'] . '/' . $stats['countries_total'],   'var(--gold)',           ['/admin/competitions']],
            ['bi-broadcast',            Yii::t('app', 'In progress'),       $stats['playing'],                                                   'var(--accent-red)',     ['/admin/live']],
            ['bi-calendar2-check',      Yii::t('app', 'Scheduled'),         $stats['scheduled'],                                                 'var(--text-secondary)', ['/fixture/index']],
            ['bi-person-badge',         Yii::t('app', 'Players'),           $stats['total_players'],                                             'var(--accent-blue)',    ['/player/index']],
            ['bi-bar-chart-fill',       Yii::t('app', 'Platform stats'),    Yii::t('app', 'Open'),                                               'var(--gold)',           ['/admin/stats']],
            ['bi-envelope-exclamation', Yii::t('app', 'Reported messages'), $stats['flagged_messages'],                                          'var(--accent-red)',     ['/admin/messages']],
            ['bi-shield-exclamation',   Yii::t('app', 'Moderation'),        $stats['moderation_pending'] ?? Yii::t('app', 'Open'),               'var(--accent-red)',     ['/admin/moderation']],
            ['bi-clock-history',        'Orchestrator',                     Yii::t('app', 'Open'),                                               'var(--accent-blue)',    ['/admin/orchestrator']],
            ['bi-activity',             Yii::t('app', 'Activity monitor'),  Yii::t('app', 'Live'),                                               'var(--accent-green)',   ['/admin/activity']],
            ['bi-cash-coin',            Yii::t('app', 'League prizes'),     Yii::t('app', 'Open'),                                               'var(--gold)',           ['/admin/prizes']],
            ['bi-table',                Yii::t('app', 'Standings health'),  Yii::t('app', 'Check'),                                              'var(--accent-green)',   ['/admin/standing-health']],
            ['bi-trophy',               Yii::t('app', 'Cup tools'),         Yii::t('app', 'Open'),                                               'var(--gold)',           ['/admin/cup-tools']],
        ] as [$icon, $label, $value, $color, $url]): ?>
        <div class="col-6 col-md-3">
            <?= $url ? Html::beginTag('a', ['href' => Url::to($url), 'class' => 'gm-card h-100 py-3 px-3 d-block text-decoration-none']) : Html::beginTag('div', ['class' => 'gm-card h-100 py-3 px-3']) ?>
                <i class="bi <?= $icon ?> d-block mb-2 fs-5" style="color:<?= $color ?>"></i>
                <div class="fw-black fs-4 text-white"><?= $value ?></div>
                <div class="text-muted-gm" style="font-size:.72rem;letter-spacing:.04em"><?= $label ?></div>
            <?= $url ? Html::endTag('a') : Html::endTag('div') ?>
        </div>
        <?php endforeach; ?>
    </div>

</div>
