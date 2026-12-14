<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var array<string,mixed> $stats */

use app\models\Competition;
use app\models\Fixture;
use yii\helpers\Html;

$this->title = Yii::t('app', 'Platform stats');

$statusLabel = static function (int $status): string {
    return match ($status) {
        Fixture::STATUS_SCHEDULED => Yii::t('app', 'Scheduled'),
        Fixture::STATUS_PLAYING => Yii::t('app', 'In progress'),
        Fixture::STATUS_FINISHED => Yii::t('app', 'Played'),
        default => (string) $status,
    };
};

$tierLabel = static function (int $tier): string {
    return Competition::TIER_NAMES[$tier] ?? Yii::t('app', 'Tier') . ' ' . $tier;
};

$money = static fn(int $value): string => \app\components\FormatHelper::eur($value);
$number = static fn(int|float $value): string => is_float($value)
    ? number_format($value, 1, ',', '.')
    : number_format($value, 0, ',', '.');

$cards = [
    [Yii::t('app', 'Users'), $stats['users']['total'] ?? 0, 'bi-people-fill'],
    [Yii::t('app', 'Managers'), $stats['users']['managers'] ?? 0, 'bi-person-badge'],
    [Yii::t('app', 'Teams'), $stats['teams']['total'] ?? 0, 'bi-shield-fill'],
    [Yii::t('app', 'Players'), $stats['players']['total'] ?? 0, 'bi-person-lines-fill'],
    [Yii::t('app', 'Competitions'), $stats['competitions']['total'] ?? 0, 'bi-trophy-fill'],
    [Yii::t('app', 'Scheduled fixtures'), $stats['fixtures']['scheduled'] ?? 0, 'bi-calendar2-check'],
    [Yii::t('app', 'Live fixtures'), $stats['fixtures']['playing'] ?? 0, 'bi-broadcast'],
    [Yii::t('app', 'Queue failed'), $stats['queue']['failed'] ?? 0, 'bi-exclamation-triangle'],
];
?>

<div class="py-4">
    <div class="d-flex align-items-center justify-content-between mb-4">
        <div>
            <h1 class="h3 fw-black mb-1">
                <i class="bi bi-bar-chart-fill text-gold me-2"></i><?= Yii::t('app', 'Platform stats') ?>
            </h1>
            <div class="text-muted-gm small"><?= Yii::t('app', 'Read-only platform metrics for admin audit and governance.') ?></div>
        </div>
        <?= Html::a('<i class="bi bi-arrow-left"></i> ' . Yii::t('app', 'Admin'), ['/admin/index'], ['class' => 'btn btn-outline-gold btn-sm', 'encode' => false]) ?>
    </div>

    <div class="row g-3 mb-4">
        <?php foreach ($cards as [$label, $value, $icon]): ?>
            <div class="col-6 col-md-3 col-xl">
                <div class="gm-card h-100 py-3 px-3">
                    <i class="bi <?= Html::encode($icon) ?> d-block mb-2 fs-5 text-gold"></i>
                    <div class="fw-black fs-4 text-white"><?= Html::encode($number((int) $value)) ?></div>
                    <div class="text-muted-gm" style="font-size:.72rem;letter-spacing:.04em"><?= Html::encode($label) ?></div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <div class="row g-4">
        <div class="col-lg-6">
            <div class="gm-card p-3 h-100">
                <h2 class="h6 fw-black text-white mb-3"><i class="bi bi-people-fill text-gold me-2"></i><?= Yii::t('app', 'Users') ?></h2>
                <table class="table-gm w-100 mb-0">
                    <tbody>
                    <tr><td><?= Yii::t('app', 'Admins') ?></td><td class="text-end fw-semibold text-white"><?= $number((int) $stats['users']['admins']) ?></td></tr>
                    <tr><td><?= Yii::t('app', 'Managers') ?></td><td class="text-end fw-semibold text-white"><?= $number((int) $stats['users']['managers']) ?></td></tr>
                    <tr><td><?= Yii::t('app', 'Active') ?></td><td class="text-end fw-semibold text-white"><?= $number((int) $stats['users']['active']) ?></td></tr>
                    <tr><td><?= Yii::t('app', 'Pending') ?></td><td class="text-end fw-semibold text-white"><?= $number((int) $stats['users']['pending']) ?></td></tr>
                    <tr><td><?= Yii::t('app', 'Error') ?></td><td class="text-end fw-semibold text-white"><?= $number((int) $stats['users']['error']) ?></td></tr>
                    <tr><td><?= Yii::t('app', 'Retention exempt') ?></td><td class="text-end fw-semibold text-white"><?= $number((int) $stats['users']['retention_exempt']) ?></td></tr>
                    <tr><td><?= Yii::t('app', 'Scheduled deletion') ?></td><td class="text-end fw-semibold text-white"><?= $number((int) $stats['users']['scheduled_deletion']) ?></td></tr>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="col-lg-6">
            <div class="gm-card p-3 h-100">
                <h2 class="h6 fw-black text-white mb-3"><i class="bi bi-shield-fill text-gold me-2"></i><?= Yii::t('app', 'Teams') ?></h2>
                <table class="table-gm w-100 mb-0">
                    <tbody>
                    <tr><td><?= Yii::t('app', 'Manager controlled') ?></td><td class="text-end fw-semibold text-white"><?= $number((int) $stats['teams']['manager_controlled']) ?></td></tr>
                    <tr><td><?= Yii::t('app', 'CPU / free') ?></td><td class="text-end fw-semibold text-white"><?= $number((int) $stats['teams']['cpu']) ?></td></tr>
                    <tr><td><?= Yii::t('app', 'Countries initialized') ?></td><td class="text-end fw-semibold text-white"><?= $number((int) $stats['teams']['countries_initialized']) ?></td></tr>
                    <tr><td><?= Yii::t('app', 'Total budget') ?></td><td class="text-end fw-semibold text-white"><?= Html::encode($money((int) $stats['teams']['total_budget'])) ?></td></tr>
                    <tr><td><?= Yii::t('app', 'Academy budget') ?></td><td class="text-end fw-semibold text-white"><?= Html::encode($money((int) $stats['teams']['academy_budget'])) ?></td></tr>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="col-lg-6">
            <div class="gm-card p-3 h-100">
                <h2 class="h6 fw-black text-white mb-3"><i class="bi bi-person-lines-fill text-gold me-2"></i><?= Yii::t('app', 'Players') ?></h2>
                <table class="table-gm w-100 mb-0">
                    <tbody>
                    <tr><td><?= Yii::t('app', 'First team') ?></td><td class="text-end fw-semibold text-white"><?= $number((int) $stats['players']['first_team']) ?></td></tr>
                    <tr><td><?= Yii::t('app', 'Youth') ?></td><td class="text-end fw-semibold text-white"><?= $number((int) $stats['players']['youth']) ?></td></tr>
                    <tr><td><?= Yii::t('app', 'Free agents') ?></td><td class="text-end fw-semibold text-white"><?= $number((int) $stats['players']['free_agents']) ?></td></tr>
                    <tr><td><?= Yii::t('app', 'Injured') ?></td><td class="text-end fw-semibold text-white"><?= $number((int) $stats['players']['injured']) ?></td></tr>
                    <tr><td><?= Yii::t('app', 'Suspended') ?></td><td class="text-end fw-semibold text-white"><?= $number((int) $stats['players']['suspended']) ?></td></tr>
                    <tr><td><?= Yii::t('app', 'Average age') ?></td><td class="text-end fw-semibold text-white"><?= $number((float) $stats['players']['avg_age']) ?></td></tr>
                    <tr><td><?= Yii::t('app', 'Average OVR') ?></td><td class="text-end fw-semibold text-white"><?= $number((float) $stats['players']['avg_ovr']) ?></td></tr>
                    <tr><td><?= Yii::t('app', 'Average form') ?></td><td class="text-end fw-semibold text-white"><?= $number((float) $stats['players']['avg_form']) ?></td></tr>
                    <tr><td><?= Yii::t('app', 'Average freshness') ?></td><td class="text-end fw-semibold text-white"><?= $number((float) $stats['players']['avg_freshness']) ?></td></tr>
                    <tr><td><?= Yii::t('app', 'Average condition') ?></td><td class="text-end fw-semibold text-white"><?= $number((float) $stats['players']['avg_condition']) ?></td></tr>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="col-lg-6">
            <div class="gm-card p-3 h-100">
                <h2 class="h6 fw-black text-white mb-3"><i class="bi bi-calendar2-check text-gold me-2"></i><?= Yii::t('app', 'Fixtures') ?></h2>
                <table class="table-gm w-100 mb-0">
                    <tbody>
                    <tr><td><?= Yii::t('app', 'Scheduled') ?></td><td class="text-end fw-semibold text-white"><?= $number((int) $stats['fixtures']['scheduled']) ?></td></tr>
                    <tr><td><?= Yii::t('app', 'In progress') ?></td><td class="text-end fw-semibold text-white"><?= $number((int) $stats['fixtures']['playing']) ?></td></tr>
                    <tr><td><?= Yii::t('app', 'Played') ?></td><td class="text-end fw-semibold text-white"><?= $number((int) $stats['fixtures']['finished']) ?></td></tr>
                    <tr><td><?= Yii::t('app', 'Overdue scheduled') ?></td><td class="text-end fw-semibold text-white"><?= $number((int) $stats['fixtures']['overdue']) ?></td></tr>
                    <tr><td><?= Yii::t('app', 'Next 24h') ?></td><td class="text-end fw-semibold text-white"><?= $number((int) $stats['fixtures']['next_24h']) ?></td></tr>
                    </tbody>
                </table>

                <h3 class="h6 fw-black text-white mt-4 mb-2"><?= Yii::t('app', 'By competition type') ?></h3>
                <table class="table-gm w-100 mb-0">
                    <tbody>
                    <?php foreach (($stats['fixtures']['by_competition_type'] ?? []) as $row): ?>
                        <tr><td><?= Html::encode((string) $row['type']) ?></td><td class="text-end fw-semibold text-white"><?= $number((int) $row['total']) ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="col-lg-6">
            <div class="gm-card p-3 h-100">
                <h2 class="h6 fw-black text-white mb-3"><i class="bi bi-trophy-fill text-gold me-2"></i><?= Yii::t('app', 'Competitions') ?></h2>

                <?php
                $typeLabels = [
                    'league'   => Yii::t('app', 'Leagues'),
                    'cup'      => Yii::t('app', 'Cups'),
                    'youth'    => Yii::t('app', 'Youth'),
                    'friendly' => Yii::t('app', 'Friendlies'),
                    'playoff'  => Yii::t('app', 'Playoffs'),
                ];
                ?>
                <h3 class="h6 text-muted-gm mb-2"><?= Yii::t('app', 'By type') ?> <span class="text-muted-gm">(admin_test <?= Yii::t('app', 'excluded') ?>)</span></h3>
                <table class="table-gm w-100 mb-3">
                    <tbody>
                    <?php foreach (($stats['competitions']['by_type'] ?? []) as $row): ?>
                        <tr><td><?= Html::encode($typeLabels[$row['type']] ?? ucfirst((string) $row['type'])) ?></td><td class="text-end fw-semibold text-white"><?= $number((int) $row['total']) ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>

                <h3 class="h6 text-muted-gm mb-2"><?= Yii::t('app', 'By tier') ?></h3>
                <table class="table-gm w-100 mb-3">
                    <tbody>
                    <?php foreach (($stats['competitions']['by_tier'] ?? []) as $row): ?>
                        <tr><td><?= Html::encode($tierLabel((int) $row['tier'])) ?></td><td class="text-end fw-semibold text-white"><?= $number((int) $row['total']) ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>

                <h3 class="h6 text-muted-gm mb-2"><?= Yii::t('app', 'Free CPU slots by tier') ?></h3>
                <table class="table-gm w-100 mb-0">
                    <tbody>
                    <?php foreach (($stats['competitions']['free_slots_by_tier'] ?? []) as $row): ?>
                        <tr><td><?= Html::encode($tierLabel((int) $row['tier'])) ?></td><td class="text-end fw-semibold text-white"><?= $number((int) $row['total']) ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="col-lg-6">
            <div class="gm-card p-3 h-100">
                <h2 class="h6 fw-black text-white mb-3"><i class="bi bi-list-task text-gold me-2"></i><?= Yii::t('app', 'Queue') ?></h2>
                <?php if (!($stats['queue']['available'] ?? false)): ?>
                    <div class="alert alert-warning py-2 small mb-3"><?= Yii::t('app', 'Queue backend not available.') ?></div>
                <?php endif; ?>
                <table class="table-gm w-100 mb-0">
                    <tbody>
                    <tr><td><?= Yii::t('app', 'Waiting') ?></td><td class="text-end fw-semibold text-white"><?= $number((int) $stats['queue']['waiting']) ?></td></tr>
                    <tr><td><?= Yii::t('app', 'Reserved') ?></td><td class="text-end fw-semibold text-white"><?= $number((int) $stats['queue']['reserved']) ?></td></tr>
                    <tr><td><?= Yii::t('app', 'Failed') ?></td><td class="text-end fw-semibold text-white"><?= $number((int) $stats['queue']['failed']) ?></td></tr>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="col-12">
            <div class="gm-card p-3">
                <h2 class="h6 fw-black text-white mb-3"><i class="bi bi-clock-history text-gold me-2"></i><?= Yii::t('app', 'Recent fixtures') ?>
                    <small class="text-muted-gm fw-normal"><?= Yii::t('app', 'times shown in your timezone ({tz})', ['tz' => date_default_timezone_get()]) ?></small>
                </h2>
                <div class="table-responsive">
                    <table class="table-gm w-100 mb-0">
                        <thead>
                        <tr>
                            <th><?= Yii::t('app', 'Date') ?></th>
                            <th><?= Yii::t('app', 'Competition') ?></th>
                            <th><?= Yii::t('app', 'Match') ?></th>
                            <th><?= Yii::t('app', 'Status') ?></th>
                            <th class="text-end"><?= Yii::t('app', 'Score') ?></th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach (($stats['fixtures']['recent'] ?? []) as $fixture): ?>
                            <tr>
                                <td class="text-muted-gm small"><?= date('d/m/Y H:i', (int) $fixture->match_date) ?></td>
                                <td class="text-muted-gm small"><?= Html::encode($fixture->competition?->getLabel() ?? '—') ?></td>
                                <td class="text-white"><?= Html::encode(($fixture->homeTeam?->name ?? '—') . ' - ' . ($fixture->awayTeam?->name ?? '—')) ?></td>
                                <td class="text-muted-gm small"><?= Html::encode($statusLabel((int) $fixture->status)) ?></td>
                                <td class="text-end fw-semibold text-white"><?= (int) $fixture->home_score ?> - <?= (int) $fixture->away_score ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>
