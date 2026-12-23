<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var array<int,array<string,mixed>> $schedules */
/** @var array<string,array<string,mixed>> $lastRunByJob */
/** @var array<string,mixed> $health */

use app\assets\AdminOrchestratorAsset;
use yii\helpers\Html;
use yii\helpers\Url;

AdminOrchestratorAsset::register($this);
$this->title = 'Orchestrator';

$tz = new DateTimeZone('Europe/Rome');
$weekdays = [1 => Yii::t('app', 'Monday'), 2 => Yii::t('app', 'Tuesday'), 3 => Yii::t('app', 'Wednesday'), 4 => Yii::t('app', 'Thursday'),
    5 => Yii::t('app', 'Friday'), 6 => Yii::t('app', 'Saturday'), 7 => Yii::t('app', 'Sunday')];

$scheduleTypeLabel = static function (array $row) use ($weekdays): string {
    $time = sprintf('%02d:%02d', (int) $row['run_hour'], (int) $row['run_minute']);
    switch ((string) $row['schedule_type']) {
        case 'daily_at':
            return Yii::t('app', 'every day at {time}', ['time' => $time]);
        case 'weekly_at':
            $wd = (int) $row['run_weekday'];
            return Yii::t('app', '{day} at {time}', ['day' => $weekdays[$wd] ?? (string) $wd, 'time' => $time]);
        default:
            $sec = (int) $row['interval_seconds'];
            if ($sec >= 86400) return Yii::t('app', 'every {n} d', ['n' => intdiv($sec, 86400)]);
            if ($sec >= 3600)  return Yii::t('app', 'every {n} h', ['n' => intdiv($sec, 3600)]);
            if ($sec >= 60)    return Yii::t('app', 'every {n} min', ['n' => intdiv($sec, 60)]);
            return Yii::t('app', 'every {n} s', ['n' => $sec]);
    }
};

$fmtTs = static function (?int $ts) use ($tz): string {
    if (!$ts) return '—';
    return (new DateTimeImmutable("@{$ts}"))->setTimezone($tz)->format('d/m H:i');
};

$healthStatus = (string) ($health['status'] ?? 'critical');
$healthLabels = [
    'ok' => Yii::t('app', 'Operational'),
    'warning' => Yii::t('app', 'Attention required'),
    'critical' => Yii::t('app', 'Critical issues'),
];
$healthIcons = ['ok' => 'check-circle-fill', 'warning' => 'exclamation-triangle-fill', 'critical' => 'x-octagon-fill'];
$scheduleHealth = [
    'ok' => ['ok', Yii::t('app', 'OK')],
    'warning' => ['warn', Yii::t('app', 'Warning')],
    'critical' => ['bad', Yii::t('app', 'Critical')],
    'disabled' => ['off', Yii::t('app', 'Disabled')],
];
$metrics = $health['metrics'] ?? [];
$projection = $metrics['projection'] ?? [];

// SIP-0307 lot 13: overdue or failing jobs lead the table, disabled ones go to the bottom.
$rows = [];
foreach ($schedules as $row) {
    $jobName = (string) $row['job_name'];
    $enabled = (bool) $row['enabled'];
    $lastRun = $lastRunByJob[$jobName] ?? null;
    $jobHealth = $health['schedule_health'][$jobName] ?? ['status' => 'critical', 'detail' => 'Health unavailable.'];
    $nextTs = (int) $row['next_run_at'];
    $overdue = $enabled && $nextTs < time() - 60;
    $failing = $enabled && ($overdue || ($lastRun !== null && $lastRun['status'] === 'failed') || in_array($jobHealth['status'], ['critical', 'warning'], true));
    $rows[] = compact('row', 'jobName', 'enabled', 'lastRun', 'jobHealth', 'nextTs', 'overdue', 'failing')
        + ['rank' => $failing ? 0 : ($enabled ? 1 : 2)];
}
usort($rows, static fn (array $a, array $b): int => $a['rank'] <=> $b['rank']);
?>
<div class="ad-head">
    <div>
        <h1><i class="bi bi-clock-history" aria-hidden="true"></i>Orchestrator</h1>
        <p><?= Html::encode(Yii::t('app', 'Times in Europe/Rome · health windows follow each schedule frequency ·')) ?>
            <?= Html::a(Html::encode(Yii::t('app', 'refresh')), ['/admin/orchestrator'], ['style' => 'color:var(--gold)']) ?></p>
    </div>
</div>

<section class="orch-health-band is-<?= Html::encode($healthStatus) ?>" aria-label="<?= Html::encode(Yii::t('app', 'Runtime health')) ?>">
    <div class="orch-health-title">
        <i class="bi bi-<?= Html::encode($healthIcons[$healthStatus] ?? 'question-circle-fill') ?>" aria-hidden="true"></i>
        <span><?= Html::encode(Yii::t('app', 'Runtime health')) ?>: <?= Html::encode($healthLabels[$healthStatus] ?? $healthStatus) ?></span>
    </div>
    <div class="orch-health-metrics">
        <div class="orch-health-metric">
            <strong><?= (int) ($metrics['failed_events_24h'] ?? 0) ?></strong>
            <span><?= Html::encode(Yii::t('app', 'Failed events in 24h')) ?></span>
        </div>
        <div class="orch-health-metric">
            <strong><?= (int) ($metrics['overdue_pending_events'] ?? 0) ?></strong>
            <span><?= Html::encode(Yii::t('app', 'Overdue pending events')) ?></span>
        </div>
        <div class="orch-health-metric">
            <strong><?= (int) ($metrics['pending_human_rewards'] ?? 0) + (int) ($metrics['pending_human_revenue'] ?? 0) ?></strong>
            <span><?= Html::encode(Yii::t('app', 'Human match reconciliation gaps')) ?></span>
        </div>
        <div class="orch-health-metric">
            <strong><?= (int) ($projection['manager_reputation'] ?? 0) ?>/<?= (int) ($projection['human_teams'] ?? 0) ?> · <?= (int) ($projection['club_rivalries'] ?? 0) ?>/<?= (int) ($projection['expected_rivalries'] ?? 0) ?></strong>
            <span><?= Html::encode(Yii::t('app', 'Reputation and rivalry projections')) ?></span>
        </div>
    </div>
</section>

<?php if (!empty($health['alerts'])): ?>
<section class="orch-alert-list" aria-label="<?= Html::encode(Yii::t('app', 'Operational alerts')) ?>">
    <?php foreach ($health['alerts'] as $alert): ?>
        <div class="orch-alert-row is-<?= Html::encode((string) $alert['severity']) ?>">
            <i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i>
            <strong style="color:#fff"><?= Html::encode(Yii::t('app', (string) $alert['title'])) ?></strong>
            <span class="orch-alert-detail text-muted-gm"><?= Html::encode(Yii::t('app', (string) $alert['detail'])) ?></span>
            <span class="orch-health-badge is-<?= Html::encode((string) $alert['severity']) ?>">×<?= (int) ($alert['count'] ?? 1) ?></span>
        </div>
    <?php endforeach; ?>
</section>
<?php endif; ?>

<div class="ad-tbl-wrap">
    <table class="ad-tbl ad-tbl-wrap-head">
        <thead>
            <tr>
                <th><?= Html::encode(Yii::t('app', 'Job')) ?></th>
                <th class="c"><?= Html::encode(Yii::t('app', 'On')) ?></th>
                <th><?= Html::encode(Yii::t('app', 'Schedule')) ?></th>
                <th class="c"><?= Html::encode(Yii::t('app', 'Last run')) ?></th>
                <th class="c"><?= Html::encode(Yii::t('app', 'Next run')) ?></th>
                <th class="c"><?= Html::encode(Yii::t('app', 'Last status')) ?></th>
                <th class="c"><?= Html::encode(Yii::t('app', 'Health')) ?></th>
                <th><span class="visually-hidden"><?= Html::encode(Yii::t('app', 'Actions')) ?></span></th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($rows as $r):
                $row = $r['row'];
                $id = (int) $row['id'];
                $type = (string) ($row['schedule_type'] ?: 'interval');
                [$hCls, $hLabel] = $scheduleHealth[(string) $r['jobHealth']['status']] ?? ['off', (string) $r['jobHealth']['status']];
            ?>
            <tr<?= $r['failing'] ? ' class="flag"' : (!$r['enabled'] ? ' class="off"' : '') ?>>
                <td class="strong"><?= Html::encode($r['jobName']) ?></td>
                <td class="c">
                    <?php if ($r['enabled']): ?>
                        <i class="bi bi-check-circle-fill" style="color:#34d399" title="<?= Html::encode(Yii::t('app', 'Active')) ?>"></i>
                    <?php else: ?>
                        <i class="bi bi-dash-circle" style="color:var(--text-secondary)" title="<?= Html::encode(Yii::t('app', 'Disabled')) ?>"></i>
                    <?php endif; ?>
                </td>
                <td class="muted" style="white-space:nowrap" title="<?= Html::encode((string) $row['timezone']) ?>"><?= Html::encode($scheduleTypeLabel($row)) ?></td>
                <td class="c muted"><?= $fmtTs((int) $row['last_run_at'] ?: null) ?></td>
                <td class="c"<?= $r['overdue'] ? ' style="color:#f87171;font-weight:800"' : '' ?>>
                    <?= $fmtTs($r['nextTs']) ?><?php if ($r['overdue']): ?> <i class="bi bi-exclamation-triangle" title="<?= Html::encode(Yii::t('app', 'Overdue')) ?>"></i><?php endif; ?>
                </td>
                <td class="c">
                    <?php if ($r['lastRun']): ?>
                        <?php if ($r['lastRun']['status'] === 'ok'): ?>
                            <span class="ad-st ok"><?= Html::encode(Yii::t('app', 'ok')) ?></span>
                        <?php elseif ($r['lastRun']['status'] === 'running'): ?>
                            <span class="ad-st warn"><?= Html::encode(Yii::t('app', 'running')) ?></span>
                        <?php else: ?>
                            <span class="ad-st bad" title="<?= Html::encode((string) $r['lastRun']['error_text']) ?>"><?= Html::encode(Yii::t('app', 'failed')) ?></span>
                        <?php endif; ?>
                    <?php else: ?>
                        <span class="muted">—</span>
                    <?php endif; ?>
                </td>
                <td class="c"><span class="ad-st <?= $hCls ?>" title="<?= Html::encode(Yii::t('app', (string) $r['jobHealth']['detail'])) ?>"><?= Html::encode($hLabel) ?></span></td>
                <td class="acts">
                    <button type="button" class="ad-btn-mini" data-orchestrator-edit="orch-edit-<?= $id ?>" aria-expanded="false" aria-controls="orch-edit-<?= $id ?>">
                        <i class="bi bi-pencil" aria-hidden="true"></i> <?= Html::encode(Yii::t('app', 'Edit')) ?>
                    </button>
                </td>
            </tr>
            <?php // SIP-0307 lot 13: the job is edited inside its row (was a modal over the table). ?>
            <tr id="orch-edit-<?= $id ?>" class="orch-edit-row" hidden>
                <td colspan="8">
                    <?= Html::beginForm(['/admin/orchestrator-save'], 'post', ['class' => 'orch-edit-form', 'data-orch-form' => '1']) ?>
                    <?= Html::hiddenInput('id', $id) ?>
                    <input type="hidden" name="enabled" value="0">
                    <label class="ad-fld orch-check"><span><input type="checkbox" name="enabled" value="1"<?= $r['enabled'] ? ' checked' : '' ?>> <?= Html::encode(Yii::t('app', 'Active')) ?></span></label>
                    <label class="ad-fld"><?= Html::encode(Yii::t('app', 'Schedule type')) ?>
                        <?= Html::dropDownList('schedule_type', $type, [
                            'interval' => Yii::t('app', 'Interval'),
                            'daily_at' => Yii::t('app', 'Daily at'),
                            'weekly_at' => Yii::t('app', 'Weekly at'),
                        ], ['class' => 'ad-ctl', 'data-orch-type' => '1']) ?>
                    </label>
                    <label class="ad-fld" data-orch-show="interval"><?= Html::encode(Yii::t('app', 'Interval (seconds)')) ?>
                        <?= Html::input('number', 'interval_seconds', (int) ($row['interval_seconds'] ?: 300), ['class' => 'ad-ctl', 'min' => 30, 'style' => 'width:8rem']) ?>
                    </label>
                    <label class="ad-fld" data-orch-show="weekly_at"><?= Html::encode(Yii::t('app', 'Weekday')) ?>
                        <?= Html::dropDownList('run_weekday', (int) ($row['run_weekday'] ?: 1), $weekdays, ['class' => 'ad-ctl']) ?>
                    </label>
                    <label class="ad-fld" data-orch-show="daily_at weekly_at"><?= Html::encode(Yii::t('app', 'Hour (0-23)')) ?>
                        <?= Html::input('number', 'run_hour', (int) $row['run_hour'], ['class' => 'ad-ctl', 'min' => 0, 'max' => 23, 'style' => 'width:6rem']) ?>
                    </label>
                    <label class="ad-fld" data-orch-show="daily_at weekly_at"><?= Html::encode(Yii::t('app', 'Minute (0-59)')) ?>
                        <?= Html::input('number', 'run_minute', (int) $row['run_minute'], ['class' => 'ad-ctl', 'min' => 0, 'max' => 59, 'style' => 'width:6rem']) ?>
                    </label>
                    <label class="ad-fld"><?= Html::encode(Yii::t('app', 'Timezone')) ?>
                        <?= Html::textInput('timezone', (string) ($row['timezone'] ?: 'Europe/Rome'), ['class' => 'ad-ctl', 'placeholder' => 'Europe/Rome', 'style' => 'width:11rem']) ?>
                    </label>
                    <button type="button" class="ad-btn-ghost" data-orchestrator-edit="orch-edit-<?= $id ?>"><?= Html::encode(Yii::t('app', 'Cancel')) ?></button>
                    <button type="submit" class="ad-btn-gold"><?= Html::encode(Yii::t('app', 'Save')) ?></button>
                    <?= Html::endForm() ?>
                </td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>
