<?php

/** @var yii\web\View $this */
/** @var array[] $schedules */
/** @var array[] $lastRunByJob */
/** @var array<string,mixed> $health */

use app\assets\AdminOrchestratorAsset;
use yii\helpers\Html;
use yii\helpers\Url;

AdminOrchestratorAsset::register($this);
$this->title = 'Orchestrator';

$tz = new DateTimeZone('Europe/Rome');

$scheduleTypeLabel = static function (array $row): string {
    switch ((string) $row['schedule_type']) {
        case 'daily_at':
            return sprintf('daily %02d:%02d', (int) $row['run_hour'], (int) $row['run_minute']);
        case 'weekly_at':
            $days = ['', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
            $wd   = (int) $row['run_weekday'];
            return sprintf('%s %02d:%02d', $days[$wd] ?? "day{$wd}", (int) $row['run_hour'], (int) $row['run_minute']);
        default:
            $sec = (int) $row['interval_seconds'];
            if ($sec >= 86400) return sprintf('every %dd', intdiv($sec, 86400));
            if ($sec >= 3600)  return sprintf('every %dh', intdiv($sec, 3600));
            if ($sec >= 60)    return sprintf('every %dm', intdiv($sec, 60));
            return "every {$sec}s";
    }
};

$fmtTs = static function (?int $ts) use ($tz): string {
    if (!$ts) return '—';
    return (new DateTimeImmutable("@{$ts}"))->setTimezone($tz)->format('d/m H:i');
};

// Pass all rows as JSON for the edit modal.
$rowsJson = json_encode(array_values($schedules), JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP);
$saveUrl  = Url::to(['/admin/orchestrator-save']);
$csrf     = Yii::$app->request->csrfToken;

$healthStatus = (string) ($health['status'] ?? 'critical');
$healthLabels = [
    'ok' => Yii::t('app', 'Operational'),
    'warning' => Yii::t('app', 'Attention required'),
    'critical' => Yii::t('app', 'Critical issues'),
];
$healthIcons = ['ok' => 'check-circle-fill', 'warning' => 'exclamation-triangle-fill', 'critical' => 'x-octagon-fill'];
$scheduleHealthLabels = [
    'ok' => Yii::t('app', 'OK'),
    'warning' => Yii::t('app', 'Warning'),
    'critical' => Yii::t('app', 'Critical'),
    'disabled' => Yii::t('app', 'Disabled'),
];
$metrics = $health['metrics'] ?? [];
$projection = $metrics['projection'] ?? [];
?>

<div class="py-4">
    <div class="d-flex align-items-center justify-content-between mb-4">
        <h1 class="h3 fw-black mb-0">
            <i class="bi bi-clock-history text-gold me-2"></i><?= Yii::t('app', 'Orchestrator') ?>
        </h1>
        <?= Html::a('<i class="bi bi-arrow-left"></i> ' . Yii::t('app', 'Admin'), ['/admin/index'], ['class' => 'btn btn-outline-gold btn-sm', 'encode' => false]) ?>
    </div>

    <section class="orch-health-band is-<?= Html::encode($healthStatus) ?>" aria-label="<?= Yii::t('app', 'Runtime health') ?>">
        <div class="orch-health-title">
            <i class="bi bi-<?= Html::encode($healthIcons[$healthStatus] ?? 'question-circle-fill') ?>"></i>
            <span><?= Yii::t('app', 'Runtime health') ?>: <?= Html::encode($healthLabels[$healthStatus] ?? $healthStatus) ?></span>
        </div>
        <div class="orch-health-metrics">
            <div class="orch-health-metric">
                <strong><?= (int) ($metrics['failed_events_24h'] ?? 0) ?></strong>
                <span><?= Yii::t('app', 'Failed events in 24h') ?></span>
            </div>
            <div class="orch-health-metric">
                <strong><?= (int) ($metrics['overdue_pending_events'] ?? 0) ?></strong>
                <span><?= Yii::t('app', 'Overdue pending events') ?></span>
            </div>
            <div class="orch-health-metric">
                <strong><?= (int) ($metrics['pending_human_rewards'] ?? 0) + (int) ($metrics['pending_human_revenue'] ?? 0) ?></strong>
                <span><?= Yii::t('app', 'Human match reconciliation gaps') ?></span>
            </div>
            <div class="orch-health-metric">
                <strong><?= (int) ($projection['manager_reputation'] ?? 0) ?>/<?= (int) ($projection['human_teams'] ?? 0) ?> · <?= (int) ($projection['club_rivalries'] ?? 0) ?>/<?= (int) ($projection['expected_rivalries'] ?? 0) ?></strong>
                <span><?= Yii::t('app', 'Reputation and rivalry projections') ?></span>
            </div>
        </div>
    </section>

    <?php if (!empty($health['alerts'])): ?>
        <section class="orch-alert-list" aria-label="<?= Yii::t('app', 'Operational alerts') ?>">
            <?php foreach ($health['alerts'] as $alert): ?>
                <div class="orch-alert-row is-<?= Html::encode((string) $alert['severity']) ?>">
                    <i class="bi bi-exclamation-triangle-fill"></i>
                    <strong class="text-white"><?= Html::encode(Yii::t('app', (string) $alert['title'])) ?></strong>
                    <span class="orch-alert-detail text-muted-gm"><?= Html::encode(Yii::t('app', (string) $alert['detail'])) ?></span>
                    <span class="orch-health-badge is-<?= Html::encode((string) $alert['severity']) ?>">×<?= (int) ($alert['count'] ?? 1) ?></span>
                </div>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>

    <div class="gm-card p-0 overflow-hidden">
        <div class="table-responsive">
            <table class="table-gm w-100 mb-0" style="font-size:.82rem">
                <thead>
                    <tr>
                        <th><?= Yii::t('app', 'Job') ?></th>
                        <th class="text-center"><?= Yii::t('app', 'On') ?></th>
                        <th><?= Yii::t('app', 'Schedule') ?></th>
                        <th><?= Yii::t('app', 'Timezone') ?></th>
                        <th class="text-center"><?= Yii::t('app', 'Last run') ?></th>
                        <th class="text-center"><?= Yii::t('app', 'Next run') ?></th>
                        <th class="text-center"><?= Yii::t('app', 'Last status') ?></th>
                        <th class="text-center"><?= Yii::t('app', 'Health') ?></th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($schedules as $row):
                        $jobName  = (string) $row['job_name'];
                        $enabled  = (bool)   $row['enabled'];
                        $lastRun  = $lastRunByJob[$jobName] ?? null;
                        $jobHealth = $health['schedule_health'][$jobName] ?? ['status' => 'critical', 'detail' => Yii::t('app', 'Health unavailable.')];
                        $nextTs   = (int) $row['next_run_at'];
                        $overdue  = $enabled && $nextTs < time() - 60;
                    ?>
                    <tr style="<?= !$enabled ? 'opacity:.45' : '' ?>">
                        <td class="text-white fw-semibold"><?= Html::encode($jobName) ?></td>
                        <td class="text-center">
                            <?php if ($enabled): ?>
                                <span class="text-success"><i class="bi bi-check-circle-fill"></i></span>
                            <?php else: ?>
                                <span class="text-muted-gm"><i class="bi bi-dash-circle"></i></span>
                            <?php endif; ?>
                        </td>
                        <td class="text-muted-gm"><?= Html::encode($scheduleTypeLabel($row)) ?></td>
                        <td class="text-muted-gm" style="font-size:.75rem"><?= Html::encode((string) $row['timezone']) ?></td>
                        <td class="text-center text-muted-gm"><?= $fmtTs((int) $row['last_run_at'] ?: null) ?></td>
                        <td class="text-center <?= $overdue ? 'text-danger fw-bold' : 'text-muted-gm' ?>">
                            <?= $fmtTs($nextTs) ?>
                            <?php if ($overdue): ?><i class="bi bi-exclamation-triangle ms-1"></i><?php endif; ?>
                        </td>
                        <td class="text-center">
	                            <?php if ($lastRun): ?>
	                                <?php if ($lastRun['status'] === 'ok'): ?>
		                                    <span class="badge" style="background:rgba(34,197,94,.15);color:#22c55e"><?= Yii::t('app', 'ok') ?></span>
	                                <?php elseif ($lastRun['status'] === 'running'): ?>
		                                    <span class="badge" style="background:rgba(245,158,11,.15);color:var(--gold)"><?= Yii::t('app', 'running') ?></span>
	                                <?php else: ?>
	                                    <span class="badge" style="background:rgba(239,68,68,.15);color:#f87171"
	                                          title="<?= Html::encode((string) $lastRun['error_text']) ?>"><?= Yii::t('app', 'failed') ?></span>
	                                <?php endif; ?>
	                            <?php else: ?>
	                                <span class="text-muted-gm">—</span>
	                            <?php endif; ?>
                        </td>
                        <td class="text-center">
                            <span class="orch-health-badge is-<?= Html::encode((string) $jobHealth['status']) ?>"
                                  title="<?= Html::encode(Yii::t('app', (string) $jobHealth['detail'])) ?>">
                                <?= Html::encode($scheduleHealthLabels[(string) $jobHealth['status']] ?? (string) $jobHealth['status']) ?>
                            </span>
                        </td>
                        <td class="text-center">
                            <button type="button" class="btn btn-outline-gold btn-sm py-0 px-2"
                                    data-orchestrator-edit="<?= (int) $row['id'] ?>"
                                    title="<?= Yii::t('app', 'Edit') ?>">
                                <i class="bi bi-pencil"></i>
                            </button>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

	    <p class="text-muted-gm small mt-3">
	        <i class="bi bi-info-circle me-1"></i>
	        <?= Yii::t('app', 'Times in Europe/Rome · health windows follow each schedule frequency ·') ?>
		        <?= Html::a(Yii::t('app', 'refresh'), ['/admin/orchestrator'], ['class' => 'text-gold']) ?>
	    </p>
</div>

<!-- Edit modal -->
<div class="modal fade" id="orchModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content" style="background:var(--card-bg);border:1px solid var(--border)">
            <div class="modal-header border-0 pb-0">
                <h5 class="modal-title text-white fw-black" id="orchModalTitle"></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form method="post" action="<?= Html::encode($saveUrl) ?>">
                <input type="hidden" name="<?= Yii::$app->request->csrfParam ?>" value="<?= Html::encode($csrf) ?>">
                <input type="hidden" name="id" id="orch_id">
                <div class="modal-body pt-3">
                    <div class="row g-3">

                        <!-- Enabled -->
                        <div class="col-12">
                            <input type="hidden" name="enabled" value="0">
                            <div class="form-check form-switch">
                                <input type="checkbox" name="enabled" value="1" id="orch_enabled" class="form-check-input" role="switch">
                                <label for="orch_enabled" class="form-check-label text-white"><?= Yii::t('app', 'Active') ?></label>
                            </div>
                        </div>

                        <!-- Schedule type -->
                        <div class="col-12">
                            <label class="text-muted-gm small mb-1"><?= Yii::t('app', 'Schedule type') ?></label>
                            <select name="schedule_type" id="orch_schedule_type" class="form-select form-select-sm bg-dark text-white border-secondary">
                                <option value="interval"><?= Yii::t('app', 'Interval') ?></option>
                                <option value="daily_at"><?= Yii::t('app', 'Daily at') ?></option>
                                <option value="weekly_at"><?= Yii::t('app', 'Weekly at') ?></option>
                            </select>
                        </div>

                        <!-- Interval -->
                        <div class="col-12" id="orch_row_interval">
                            <label class="text-muted-gm small mb-1"><?= Yii::t('app', 'Interval (seconds)') ?></label>
                            <input type="number" name="interval_seconds" id="orch_interval_seconds" min="30"
                                   class="form-control form-control-sm bg-dark text-white border-secondary">
                        </div>

                        <!-- Weekday (weekly_at only) -->
                        <div class="col-12" id="orch_row_weekday" hidden>
                            <label class="text-muted-gm small mb-1"><?= Yii::t('app', 'Weekday (ISO: 1=Mon ... 7=Sun)') ?></label>
                            <select name="run_weekday" id="orch_run_weekday" class="form-select form-select-sm bg-dark text-white border-secondary">
                                <?php foreach (['', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'] as $i => $d): ?>
                                    <?php if ($i === 0) continue; ?>
                                    <option value="<?= $i ?>"><?= Yii::t('app', $d) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <!-- Hour / Minute (daily_at + weekly_at) -->
                        <div class="col-6" id="orch_row_hour" hidden>
                            <label class="text-muted-gm small mb-1"><?= Yii::t('app', 'Hour (0-23)') ?></label>
                            <input type="number" name="run_hour" id="orch_run_hour" min="0" max="23"
                                   class="form-control form-control-sm bg-dark text-white border-secondary">
                        </div>
                        <div class="col-6" id="orch_row_minute" hidden>
                            <label class="text-muted-gm small mb-1"><?= Yii::t('app', 'Minute (0-59)') ?></label>
                            <input type="number" name="run_minute" id="orch_run_minute" min="0" max="59"
                                   class="form-control form-control-sm bg-dark text-white border-secondary">
                        </div>

                        <!-- Timezone -->
                        <div class="col-12">
                            <label class="text-muted-gm small mb-1"><?= Yii::t('app', 'Timezone') ?></label>
                            <input type="text" name="timezone" id="orch_timezone"
                                   class="form-control form-control-sm bg-dark text-white border-secondary"
                                   placeholder="Europe/Rome">
                        </div>

                    </div>
                </div>
                <div class="modal-footer border-0 pt-0">
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal"><?= Yii::t('app', 'Cancel') ?></button>
                    <button type="submit" class="btn btn-gold btn-sm"><?= Yii::t('app', 'Save') ?></button>
                </div>
            </form>
        </div>
    </div>
</div>
<script type="application/json" id="orchestrator-schedule-data"><?= $rowsJson ?></script>
