<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Fixture[] $fixtures */
/** @var array<int,app\models\MatchState> $states */
/** @var array<int,array<string,mixed>> $lastEvents */
/** @var bool $recoveryEnabled */

use app\models\MatchState;
use yii\helpers\Html;

$this->title = Yii::t('app', 'Matches in progress');

// SIP-0307 lot 13: the only case the admin acts on (finished in the engine, still open in the
// database) goes to the top with a tinted row; a match silent for over 5 minutes gets its own tint.
$rows = [];
foreach ($fixtures as $f) {
    $state = $states[(int) $f->id] ?? null;
    $phase = strtolower((string) ($state->phase ?? ''));
    $lastEventAt = (int) ($lastEvents[(int) $f->id]['last_event_at'] ?? 0);
    $terminalMismatch = $state !== null && $phase === MatchState::PHASE_FINISHED;
    $stale = !$terminalMismatch && $lastEventAt > 0 && $lastEventAt < time() - 300;
    $rows[] = [
        'fixture' => $f,
        'state' => $state,
        'phase' => $phase,
        'lastEventAt' => $lastEventAt,
        'mismatch' => $terminalMismatch,
        'stale' => $stale,
        'rank' => $terminalMismatch ? 0 : ($stale ? 1 : 2),
    ];
}
usort($rows, static fn (array $a, array $b): int => $a['rank'] <=> $b['rank']);
?>
<div class="ad-head">
    <div>
        <h1><i class="bi bi-broadcast" aria-hidden="true"></i><?= Html::encode(Yii::t('app', 'Matches in progress')) ?></h1>
        <p><?= Html::encode(Yii::t('app', 'Engine state for every match being played now.')) ?></p>
    </div>
</div>

<?php if ($rows === []): ?>
    <div class="ad-card ad-empty"><?= Html::encode(Yii::t('app', 'No live matches.')) ?></div>
<?php else: ?>
<div class="ad-tbl-wrap">
    <table class="ad-tbl">
        <thead>
            <tr>
                <th><?= Html::encode(Yii::t('app', 'Competition')) ?></th>
                <th><?= Html::encode(Yii::t('app', 'Home')) ?></th>
                <th class="c"><?= Html::encode(Yii::t('app', 'Score')) ?></th>
                <th><?= Html::encode(Yii::t('app', 'Away')) ?></th>
                <th><?= Html::encode(Yii::t('app', 'Engine state')) ?></th>
                <th><?= Html::encode(Yii::t('app', 'Last event')) ?></th>
                <th><span class="visually-hidden"><?= Html::encode(Yii::t('app', 'Actions')) ?></span></th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($rows as $row):
                $f = $row['fixture'];
                $state = $row['state'];
            ?>
            <tr<?= $row['mismatch'] ? ' class="flag"' : ($row['stale'] ? ' class="warnrow"' : '') ?>>
                <td class="muted"><?= Html::encode($f->competition->getLabel()) ?></td>
                <td class="strong"><?= Html::encode($f->homeTeam->name) ?></td>
                <td class="c" style="color:var(--gold);font-weight:800"><?= (int) $f->home_score ?> - <?= (int) $f->away_score ?></td>
                <td class="strong"><?= Html::encode($f->awayTeam->name) ?></td>
                <td>
                    <span class="ad-st <?= $row['mismatch'] ? 'bad' : ($row['stale'] ? 'warn' : 'ok') ?>">
                        <?= Html::encode($row['phase'] !== '' ? $row['phase'] : Yii::t('app', 'Missing')) ?><?= $state !== null ? ' · ' . (int) $state->current_minute . "'" : '' ?>
                    </span>
                    <?php if ($row['mismatch']): ?>
                        <div class="ad-hint"><?= Html::encode(Yii::t('app', 'Finished in the engine, still open in the database')) ?></div>
                    <?php elseif ($row['stale']): ?>
                        <div class="ad-hint"><?= Html::encode(Yii::t('app', 'No events for over 5 minutes')) ?></div>
                    <?php endif; ?>
                </td>
                <td class="muted">
                    <?= Html::encode($row['lastEventAt'] > 0 ? Yii::$app->formatter->asRelativeTime($row['lastEventAt']) : Yii::t('app', 'No events')) ?>
                </td>
                <td class="acts">
                    <?= Html::a('<i class="bi bi-eye" aria-hidden="true"></i> ' . Html::encode(Yii::t('app', 'Watch')), ['/fixture/live', 'id' => $f->id], ['class' => 'ad-btn-mini']) ?>
                    <?php if ($row['mismatch'] && $recoveryEnabled): ?>
                        <?= Html::beginForm(['/admin/recover-live-fixture'], 'post') ?>
                        <?= Html::hiddenInput('fixture_id', (int) $f->id) ?>
                        <?= Html::submitButton('<i class="bi bi-wrench-adjustable" aria-hidden="true"></i> ' . Html::encode(Yii::t('app', 'Reconcile')), [
                            'class' => 'ad-btn-mini danger',
                            'data-gm-confirm' => Yii::t('app', 'Reconcile this terminal match using its frozen score?'),
                        ]) ?>
                        <?= Html::endForm() ?>
                    <?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>
