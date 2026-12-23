<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var array<string,mixed> $stats */

use app\models\Competition;
use app\models\Fixture;
use yii\helpers\Html;
use yii\helpers\Url;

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

// A value that asks for an intervention takes colour only when it is above zero.
$alarm = static function (int $value) use ($number): string {
    return $value > 0
        ? '<span class="ad-st bad">' . Html::encode($number($value)) . '</span>'
        : Html::encode($number($value));
};

$kvRows = static function (array $rows): string {
    $html = '';
    foreach ($rows as [$label, $value]) {
        $html .= '<tr><td>' . Html::encode($label) . '</td><td>' . $value . '</td></tr>';
    }
    return $html;
};

$failed = (int) ($stats['queue']['failed'] ?? 0);
$typeLabels = [
    'league'   => Yii::t('app', 'Leagues'),
    'cup'      => Yii::t('app', 'Cups'),
    'youth'    => Yii::t('app', 'Youth'),
    'friendly' => Yii::t('app', 'Friendlies'),
    'playoff'  => Yii::t('app', 'Playoffs'),
];
?>
<div class="ad-head">
    <div>
        <h1><i class="bi bi-bar-chart" aria-hidden="true"></i><?= Html::encode(Yii::t('app', 'Platform stats')) ?></h1>
        <p><?= Html::encode(Yii::t('app', 'Read-only platform metrics for admin audit and governance.')) ?></p>
    </div>
</div>

<div class="ad-kpis" role="list">
    <?php foreach ([
        [Yii::t('app', 'Users'), $stats['users']['total'] ?? 0],
        [Yii::t('app', 'Managers'), $stats['users']['managers'] ?? 0],
        [Yii::t('app', 'Teams'), $stats['teams']['total'] ?? 0],
        [Yii::t('app', 'Players'), $stats['players']['total'] ?? 0],
        [Yii::t('app', 'Competitions'), $stats['competitions']['total'] ?? 0],
        [Yii::t('app', 'Scheduled fixtures'), $stats['fixtures']['scheduled'] ?? 0],
        [Yii::t('app', 'Live fixtures'), $stats['fixtures']['playing'] ?? 0],
    ] as [$label, $value]): ?>
    <div role="listitem"><b><?= Html::encode($number((int) $value)) ?></b><span><?= Html::encode($label) ?></span></div>
    <?php endforeach; ?>
    <a role="listitem" href="<?= Url::to(['/admin/jobs']) ?>"><b<?= $failed > 0 ? ' class="bad"' : '' ?>><?= Html::encode($number($failed)) ?></b><span><?= Html::encode(Yii::t('app', 'Queue failed')) ?></span></a>
</div>

<div class="ad-grid-3">
    <section class="ad-card">
        <h2><i class="bi bi-people-fill" aria-hidden="true"></i> <?= Html::encode(Yii::t('app', 'Users')) ?></h2>
        <table class="ad-kv"><tbody><?= $kvRows([
            [Yii::t('app', 'Admins'), Html::encode($number((int) $stats['users']['admins']))],
            [Yii::t('app', 'Managers'), Html::encode($number((int) $stats['users']['managers']))],
            [Yii::t('app', 'Active'), Html::encode($number((int) $stats['users']['active']))],
            [Yii::t('app', 'Pending'), Html::encode($number((int) $stats['users']['pending']))],
            [Yii::t('app', 'Error'), $alarm((int) $stats['users']['error'])],
            [Yii::t('app', 'Retention exempt'), Html::encode($number((int) $stats['users']['retention_exempt']))],
            [Yii::t('app', 'Scheduled deletion'), Html::encode($number((int) $stats['users']['scheduled_deletion']))],
        ]) ?></tbody></table>
    </section>

    <section class="ad-card">
        <h2><i class="bi bi-shield-fill" aria-hidden="true"></i> <?= Html::encode(Yii::t('app', 'Teams')) ?></h2>
        <table class="ad-kv"><tbody><?= $kvRows([
            [Yii::t('app', 'Manager controlled'), Html::encode($number((int) $stats['teams']['manager_controlled']))],
            [Yii::t('app', 'CPU / free'), Html::encode($number((int) $stats['teams']['cpu']))],
            [Yii::t('app', 'Countries initialized'), Html::encode($number((int) $stats['teams']['countries_initialized']))],
            [Yii::t('app', 'Total budget'), Html::encode($money((int) $stats['teams']['total_budget']))],
            [Yii::t('app', 'Academy budget'), Html::encode($money((int) $stats['teams']['academy_budget']))],
        ]) ?></tbody></table>
    </section>

    <section class="ad-card">
        <h2><i class="bi bi-person-lines-fill" aria-hidden="true"></i> <?= Html::encode(Yii::t('app', 'Players')) ?></h2>
        <table class="ad-kv"><tbody><?= $kvRows([
            [Yii::t('app', 'First team'), Html::encode($number((int) $stats['players']['first_team']))],
            [Yii::t('app', 'Youth'), Html::encode($number((int) $stats['players']['youth']))],
            [Yii::t('app', 'Free agents'), Html::encode($number((int) $stats['players']['free_agents']))],
            [Yii::t('app', 'Injured'), Html::encode($number((int) $stats['players']['injured']))],
            [Yii::t('app', 'Suspended'), Html::encode($number((int) $stats['players']['suspended']))],
            [Yii::t('app', 'Average age'), Html::encode($number((float) $stats['players']['avg_age']))],
            [Yii::t('app', 'Average OVR'), Html::encode($number((float) $stats['players']['avg_ovr']))],
            [Yii::t('app', 'Average form'), Html::encode($number((float) $stats['players']['avg_form']))],
            [Yii::t('app', 'Average freshness'), Html::encode($number((float) $stats['players']['avg_freshness']))],
            [Yii::t('app', 'Average condition'), Html::encode($number((float) $stats['players']['avg_condition']))],
        ]) ?></tbody></table>
    </section>

    <section class="ad-card">
        <h2><i class="bi bi-calendar2-check" aria-hidden="true"></i> <?= Html::encode(Yii::t('app', 'Fixtures')) ?></h2>
        <table class="ad-kv"><tbody><?= $kvRows([
            [Yii::t('app', 'Scheduled'), Html::encode($number((int) $stats['fixtures']['scheduled']))],
            [Yii::t('app', 'In progress'), Html::encode($number((int) $stats['fixtures']['playing']))],
            [Yii::t('app', 'Played'), Html::encode($number((int) $stats['fixtures']['finished']))],
            [Yii::t('app', 'Overdue scheduled'), $alarm((int) $stats['fixtures']['overdue'])],
            [Yii::t('app', 'Next 24h'), Html::encode($number((int) $stats['fixtures']['next_24h']))],
        ]) ?>
            <tr class="head"><td colspan="2"><?= Html::encode(Yii::t('app', 'By competition type')) ?></td></tr>
            <?php foreach (($stats['fixtures']['by_competition_type'] ?? []) as $row): ?>
            <tr class="sub"><td><?= Html::encode((string) $row['type']) ?></td><td><?= Html::encode($number((int) $row['total'])) ?></td></tr>
            <?php endforeach; ?>
        </tbody></table>
    </section>

    <section class="ad-card">
        <h2><i class="bi bi-trophy-fill" aria-hidden="true"></i> <?= Html::encode(Yii::t('app', 'Competitions')) ?> <span class="ad-meta">admin_test <?= Html::encode(Yii::t('app', 'excluded')) ?></span></h2>
        <table class="ad-kv"><tbody>
            <tr class="head"><td colspan="2"><?= Html::encode(Yii::t('app', 'By type')) ?></td></tr>
            <?php foreach (($stats['competitions']['by_type'] ?? []) as $row): ?>
            <tr><td><?= Html::encode($typeLabels[$row['type']] ?? ucfirst((string) $row['type'])) ?></td><td><?= Html::encode($number((int) $row['total'])) ?></td></tr>
            <?php endforeach; ?>
            <tr class="head"><td colspan="2"><?= Html::encode(Yii::t('app', 'By tier')) ?></td></tr>
            <?php foreach (($stats['competitions']['by_tier'] ?? []) as $row): ?>
            <tr><td><?= Html::encode($tierLabel((int) $row['tier'])) ?></td><td><?= Html::encode($number((int) $row['total'])) ?></td></tr>
            <?php endforeach; ?>
            <tr class="head"><td colspan="2"><?= Html::encode(Yii::t('app', 'Free CPU slots by tier')) ?></td></tr>
            <?php foreach (($stats['competitions']['free_slots_by_tier'] ?? []) as $row): ?>
            <tr><td><?= Html::encode($tierLabel((int) $row['tier'])) ?></td><td><?= Html::encode($number((int) $row['total'])) ?></td></tr>
            <?php endforeach; ?>
        </tbody></table>
    </section>

    <section class="ad-card">
        <h2><i class="bi bi-list-task" aria-hidden="true"></i> <?= Html::encode(Yii::t('app', 'Queue')) ?></h2>
        <?php if (!($stats['queue']['available'] ?? false)): ?>
            <p class="ad-st warn" style="margin:0 0 .8rem"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> <?= Html::encode(Yii::t('app', 'Queue backend not available.')) ?></p>
        <?php endif; ?>
        <table class="ad-kv"><tbody><?= $kvRows([
            [Yii::t('app', 'Waiting'), Html::encode($number((int) $stats['queue']['waiting']))],
            [Yii::t('app', 'Reserved'), Html::encode($number((int) $stats['queue']['reserved']))],
            [Yii::t('app', 'Failed'), $alarm($failed)],
        ]) ?></tbody></table>
        <p class="ad-hint" style="margin:.8rem 0 0"><a href="<?= Url::to(['/admin/jobs']) ?>" style="color:var(--gold)"><?= Html::encode(Yii::t('app', 'Open the queued jobs')) ?></a></p>
    </section>
</div>

<h2 class="ad-sec-title"><i class="bi bi-clock-history" aria-hidden="true"></i> <?= Html::encode(Yii::t('app', 'Recent fixtures')) ?>
    <span class="ad-meta"><?= Html::encode(Yii::t('app', 'times shown in your timezone ({tz})', ['tz' => date_default_timezone_get()])) ?></span></h2>
<div class="ad-tbl-wrap">
    <table class="ad-tbl">
        <thead>
        <tr>
            <th><?= Html::encode(Yii::t('app', 'Date')) ?></th>
            <th><?= Html::encode(Yii::t('app', 'Competition')) ?></th>
            <th><?= Html::encode(Yii::t('app', 'Match')) ?></th>
            <th><?= Html::encode(Yii::t('app', 'Status')) ?></th>
            <th class="r"><?= Html::encode(Yii::t('app', 'Score')) ?></th>
        </tr>
        </thead>
        <tbody>
        <?php foreach (($stats['fixtures']['recent'] ?? []) as $fixture): ?>
            <tr>
                <td class="muted"><?= date('d/m/Y H:i', (int) $fixture->match_date) ?></td>
                <td class="muted"><?= Html::encode($fixture->competition?->getLabel() ?? '—') ?></td>
                <td class="strong"><?= Html::encode(($fixture->homeTeam?->name ?? '—') . ' - ' . ($fixture->awayTeam?->name ?? '—')) ?></td>
                <td class="muted"><?= Html::encode($statusLabel((int) $fixture->status)) ?></td>
                <td class="r strong"><?= (int) $fixture->home_score ?> - <?= (int) $fixture->away_score ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
