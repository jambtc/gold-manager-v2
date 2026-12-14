<?php

/** @var yii\web\View $this */
/** @var array[] $waiting */
/** @var array[] $reserved */
/** @var array[] $failed */
/** @var array[] $recentRuns */
/** @var string $channel */

use yii\helpers\Html;

$this->title = Yii::t('app', 'Queue Jobs');

$tz = new DateTimeZone('Europe/Rome');
$fmtTs = static function (int $ts) use ($tz): string {
    return (new DateTimeImmutable("@{$ts}"))->setTimezone($tz)->format('d/m H:i:s');
};

$okRuns     = array_filter($recentRuns, fn($r) => $r['status'] === 'ok');
$failedRuns = array_filter($recentRuns, fn($r) => $r['status'] === 'failed');
?>

<div class="py-4">

    <div class="d-flex align-items-center justify-content-between mb-4">
        <h1 class="h3 fw-black mb-0">
            <i class="bi bi-cpu text-gold me-2"></i><?= Yii::t('app', 'Queue Jobs') ?>
        </h1>
        <?= Html::a('<i class="bi bi-arrow-left"></i> ' . Yii::t('app', 'Admin'), ['/admin/index'], ['class' => 'btn btn-outline-gold btn-sm', 'encode' => false]) ?>
    </div>

    <!-- Stats -->
    <div class="row g-3 mb-4">
        <?php foreach ([
            ['bi-hourglass-split', Yii::t('app', 'Pending'),   count($waiting),  'var(--gold)'],
            ['bi-play-circle',     Yii::t('app', 'Running'),   count($reserved), 'var(--accent-green)'],
            ['bi-x-circle',        Yii::t('app', 'Failed'),    count($failed),   'var(--accent-red)'],
            ['bi-check-circle',    Yii::t('app', 'Executed (24h)'), count($okRuns), 'var(--accent-blue)'],
        ] as [$icon, $label, $count, $color]): ?>
        <div class="col-6 col-md-3">
            <div class="gm-card d-flex align-items-center gap-3 py-3 px-4">
                <i class="bi <?= $icon ?> fs-3" style="color:<?= $color ?>"></i>
                <div>
                    <div class="fw-black fs-4 text-white"><?= $count ?></div>
                    <div class="text-muted-gm" style="font-size:.75rem"><?= $label ?></div>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>

    <!-- Running -->
    <?php if (!empty($reserved)): ?>
    <h2 class="h5 fw-bold text-white mb-2">
        <span class="pulse d-inline-block me-2" style="width:8px;height:8px;border-radius:50%;background:var(--accent-green)"></span>
        <?= Yii::t('app', 'Running') ?>
    </h2>
    <?= $this->render('_jobs_table', ['jobs' => $reserved, 'emptyText' => '']) ?>
    <?php endif; ?>

    <!-- Waiting -->
    <h2 class="h5 fw-bold text-white mb-2 mt-4"><?= Yii::t('app', 'Pending') ?></h2>
    <?php if (empty($waiting)): ?>
        <div class="gm-card text-muted-gm small py-3 px-4"><?= Yii::t('app', 'No jobs in queue.') ?></div>
    <?php else: ?>
        <?= $this->render('_jobs_table', ['jobs' => $waiting, 'emptyText' => '']) ?>
    <?php endif; ?>

    <!-- Failed Redis -->
    <h2 class="h5 fw-bold text-white mb-2 mt-4">
        <i class="bi bi-exclamation-triangle text-danger me-1"></i><?= Yii::t('app', 'Failed') ?>
        <span class="text-muted-gm" style="font-size:.75rem;font-weight:400">(<?= Yii::t('app', 'last 50') ?>)</span>
    </h2>
    <?php if (empty($failed)): ?>
        <div class="gm-card text-muted-gm small py-3 px-4"><?= Yii::t('app', 'No failed jobs.') ?></div>
    <?php else: ?>
        <?= $this->render('_jobs_table', ['jobs' => $failed, 'emptyText' => '']) ?>
    <?php endif; ?>

    <!-- Orchestrator run history -->
    <h2 class="h5 fw-bold text-white mb-2 mt-5">
            <i class="bi bi-clock-history text-gold me-1"></i><?= Yii::t('app', 'Orchestrator - last 24h') ?>
    </h2>
    <?php if (empty($recentRuns)): ?>
        <div class="gm-card text-muted-gm small py-3 px-4"><?= Yii::t('app', 'No runs in the last 24 hours.') ?></div>
    <?php else: ?>
    <div class="gm-card p-0 overflow-hidden">
        <div class="table-responsive">
            <table class="table-gm w-100 mb-0" style="font-size:.82rem">
                <thead>
                    <tr>
                        <th><?= Yii::t('app', 'Job') ?></th>
                        <th class="text-center"><?= Yii::t('app', 'Status') ?></th>
                        <th class="text-center"><?= Yii::t('app', 'Started') ?></th>
                        <th class="text-center"><?= Yii::t('app', 'Duration') ?></th>
                        <th><?= Yii::t('app', 'Error') ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($recentRuns as $run):
                        $started  = (int) $run['started_at'];
                        $finished = (int) $run['finished_at'];
                        $dur = $finished && $started ? ($finished - $started) . 's' : '—';
                    ?>
                    <tr>
                        <td class="text-white"><?= Html::encode((string) $run['job_name']) ?></td>
                        <td class="text-center">
                            <?php if ($run['status'] === 'ok'): ?>
                                <span class="badge" style="background:rgba(34,197,94,.15);color:#22c55e"><?= Yii::t('app', 'ok') ?></span>
                            <?php elseif ($run['status'] === 'running'): ?>
                                <span class="badge" style="background:rgba(245,158,11,.15);color:var(--gold)"><?= Yii::t('app', 'running') ?></span>
                            <?php else: ?>
                                <span class="badge" style="background:rgba(239,68,68,.15);color:#f87171"><?= Yii::t('app', 'failed') ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="text-center text-muted-gm"><?= $started ? $fmtTs($started) : '—' ?></td>
                        <td class="text-center text-muted-gm"><?= $dur ?></td>
                        <td class="text-muted-gm small" style="max-width:300px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">
                            <?= Html::encode((string) ($run['error_text'] ?? '')) ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>

    <p class="text-muted-gm small mt-4">
        <i class="bi bi-info-circle me-1"></i>
        Redis channel: <code style="color:var(--gold)"><?= Html::encode($channel) ?></code> ·
        I job Redis completati vengono rimossi dalla coda (nessuna history) ·
        <?= Html::a('aggiorna', ['/admin/jobs'], ['class' => 'text-gold']) ?>
    </p>
</div>
