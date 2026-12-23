<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var array<int,array<string,mixed>> $waiting */
/** @var array<int,array<string,mixed>> $reserved */
/** @var array<int,array<string,mixed>> $failed */
/** @var array<int,array<string,mixed>> $recentRuns */
/** @var string $channel */

use yii\helpers\Html;
use yii\helpers\Url;

$this->title = Yii::t('app', 'Queued jobs');

$tz = new DateTimeZone('Europe/Rome');
$fmtTs = static function (int $ts) use ($tz): string {
    return (new DateTimeImmutable("@{$ts}"))->setTimezone($tz)->format('d/m H:i:s');
};

$okRuns = array_filter($recentRuns, static fn (array $r): bool => $r['status'] === 'ok');
?>
<div class="ad-head">
    <div>
        <h1><i class="bi bi-cpu" aria-hidden="true"></i><?= Html::encode(Yii::t('app', 'Queued jobs')) ?></h1>
        <p><?= Html::encode(Yii::t('app', 'Redis queue and orchestrator history over the last 24 hours.')) ?></p>
    </div>
    <div class="ad-acts">
        <a class="ad-btn-ghost" href="<?= Url::to(['/admin/jobs']) ?>"><i class="bi bi-arrow-clockwise" aria-hidden="true"></i> <?= Html::encode(Yii::t('app', 'Refresh')) ?></a>
    </div>
</div>

<div class="ad-kpis" role="list">
    <div role="listitem"><b style="color:var(--gold)"><?= count($waiting) ?></b><span><?= Html::encode(Yii::t('app', 'Pending')) ?></span></div>
    <div role="listitem"><b style="color:#34d399"><?= count($reserved) ?></b><span><?= Html::encode(Yii::t('app', 'Running')) ?></span></div>
    <div role="listitem"><b<?= $failed ? ' class="bad"' : '' ?>><?= count($failed) ?></b><span><?= Html::encode(Yii::t('app', 'Failed')) ?></span></div>
    <div role="listitem"><b><?= count($okRuns) ?></b><span><?= Html::encode(Yii::t('app', 'Executed (24h)')) ?></span></div>
</div>

<?php // SIP-0307 lot 13: failed jobs, the only section that needs an intervention, come first. ?>
<?php if (!empty($failed)): ?>
<section class="ad-attn red" aria-labelledby="ad-jobs-failed">
    <h2 id="ad-jobs-failed"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> <?= Html::encode(Yii::t('app', 'Failed')) ?> <span class="ad-meta"><?= Html::encode(Yii::t('app', 'last 50')) ?></span></h2>
    <?= $this->render('_jobs_table', ['jobs' => $failed]) ?>
</section>
<?php endif; ?>

<?php if (!empty($reserved)): ?>
<h2 class="ad-sec-title" style="margin-top:0"><span class="ad-st ok"><?= Html::encode(Yii::t('app', 'Running')) ?></span></h2>
<?= $this->render('_jobs_table', ['jobs' => $reserved]) ?>
<?php endif; ?>

<h2 class="ad-sec-title"><?= Html::encode(Yii::t('app', 'Pending')) ?></h2>
<?php if (empty($waiting)): ?>
    <div class="ad-card ad-empty"><?= Html::encode(Yii::t('app', 'No jobs in queue.')) ?></div>
<?php else: ?>
    <?= $this->render('_jobs_table', ['jobs' => $waiting]) ?>
<?php endif; ?>

<?php if (empty($failed)): ?>
<h2 class="ad-sec-title"><?= Html::encode(Yii::t('app', 'Failed')) ?></h2>
<div class="ad-card ad-empty"><?= Html::encode(Yii::t('app', 'No failed jobs.')) ?></div>
<?php endif; ?>

<h2 class="ad-sec-title"><i class="bi bi-clock-history" aria-hidden="true"></i> <?= Html::encode(Yii::t('app', 'Orchestrator - last 24h')) ?></h2>
<?php if (empty($recentRuns)): ?>
    <div class="ad-card ad-empty"><?= Html::encode(Yii::t('app', 'No runs in the last 24 hours.')) ?></div>
<?php else: ?>
<div class="ad-tbl-wrap">
    <table class="ad-tbl">
        <thead>
            <tr>
                <th><?= Html::encode(Yii::t('app', 'Job')) ?></th>
                <th class="c"><?= Html::encode(Yii::t('app', 'Status')) ?></th>
                <th class="c"><?= Html::encode(Yii::t('app', 'Started')) ?></th>
                <th class="c"><?= Html::encode(Yii::t('app', 'Duration')) ?></th>
                <th><?= Html::encode(Yii::t('app', 'Error')) ?></th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($recentRuns as $run):
                $started = (int) $run['started_at'];
                $finished = (int) $run['finished_at'];
                $dur = $finished && $started ? ($finished - $started) . 's' : '—';
                [$cls, $label] = match ($run['status']) {
                    'ok' => ['ok', Yii::t('app', 'ok')],
                    'running' => ['warn', Yii::t('app', 'running')],
                    default => ['bad', Yii::t('app', 'failed')],
                };
            ?>
            <tr<?= $cls === 'bad' ? ' class="flag"' : '' ?>>
                <td class="strong"><?= Html::encode((string) $run['job_name']) ?></td>
                <td class="c"><span class="ad-st <?= $cls ?>"><?= Html::encode($label) ?></span></td>
                <td class="c muted"><?= $started ? $fmtTs($started) : '—' ?></td>
                <td class="c muted"><?= $dur ?></td>
                <td class="muted" style="max-width:320px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="<?= Html::encode((string) ($run['error_text'] ?? '')) ?>"><?= Html::encode((string) ($run['error_text'] ?? '')) ?></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>

<p class="ad-hint" style="margin-top:1rem">
    <i class="bi bi-info-circle" aria-hidden="true"></i>
    <?= Html::encode(Yii::t('app', 'Redis channel')) ?>: <code class="ad-mono"><?= Html::encode($channel) ?></code> ·
    <?= Html::encode(Yii::t('app', 'Completed Redis jobs are removed from the queue (no history).')) ?>
</p>
