<?php

/** @var yii\web\View $this */
/** @var app\models\Fixture[] $fixtures */
/** @var array<int,app\models\MatchState> $states */
/** @var array<int,array<string,mixed>> $lastEvents */
/** @var bool $recoveryEnabled */

use yii\helpers\Html;

$this->title = 'Live';
?>

<div class="py-4">

    <div class="d-flex align-items-center justify-content-between mb-4">
        <h1 class="h3 fw-black mb-0">
            <i class="bi bi-broadcast text-gold me-2"></i><?= Yii::t('app', 'In progress') ?>
        </h1>
        <?= Html::a('<i class="bi bi-arrow-left"></i> Admin', ['/admin/index'], ['class' => 'btn btn-outline-gold btn-sm', 'encode' => false]) ?>
    </div>

    <?php if (empty($fixtures)): ?>
        <div class="gm-card text-muted-gm small py-3 px-4"><?= Yii::t('app', 'No live matches.') ?></div>
    <?php else: ?>
    <div class="gm-card p-0" style="overflow:hidden">
        <table class="table-gm w-100 mb-0">
            <thead>
                <tr>
                    <th><?= Yii::t('app', 'Competition') ?></th>
                    <th><?= Yii::t('app', 'Home') ?></th>
                    <th class="text-center"><?= Yii::t('app', 'Score') ?></th>
                    <th><?= Yii::t('app', 'Away') ?></th>
                    <th><?= Yii::t('app', 'Engine state') ?></th>
                    <th><?= Yii::t('app', 'Last event') ?></th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($fixtures as $f): ?>
                <?php
                    $state = $states[(int) $f->id] ?? null;
                    $phase = strtolower((string) ($state->phase ?? ''));
                    $lastEventAt = (int) ($lastEvents[(int) $f->id]['last_event_at'] ?? 0);
                    $terminalMismatch = $state !== null && $phase === \app\models\MatchState::PHASE_FINISHED;
                    $stale = !$terminalMismatch && $lastEventAt > 0 && $lastEventAt < time() - 300;
                ?>
                <tr>
                    <td class="text-muted-gm small"><?= Html::encode($f->competition->getLabel()) ?></td>
                    <td class="text-white fw-semibold"><?= Html::encode($f->homeTeam->name) ?></td>
                    <td class="text-center fw-bold text-gold"><?= (int) $f->home_score ?> - <?= (int) $f->away_score ?></td>
                    <td class="text-white fw-semibold"><?= Html::encode($f->awayTeam->name) ?></td>
                    <td class="small">
                        <span class="badge <?= $terminalMismatch ? 'bg-danger' : ($stale ? 'bg-warning text-dark' : 'bg-success') ?>">
                            <?= Html::encode($phase !== '' ? $phase : Yii::t('app', 'Missing')) ?>
                            <?= $state !== null ? ' · ' . (int) $state->current_minute . "'" : '' ?>
                        </span>
                    </td>
                    <td class="text-muted-gm small">
                        <?= $lastEventAt > 0 ? Yii::$app->formatter->asRelativeTime($lastEventAt) : Yii::t('app', 'No events') ?>
                    </td>
                    <td class="text-end pe-4">
                        <?= Html::a('<i class="bi bi-eye"></i> ' . Yii::t('app', 'Watch'), ['/fixture/live', 'id' => $f->id], ['class' => 'btn btn-outline-gold btn-sm', 'encode' => false]) ?>
                        <?php if ($terminalMismatch && $recoveryEnabled): ?>
                            <?= Html::beginForm(['/admin/recover-live-fixture'], 'post', ['class' => 'd-inline']) ?>
                            <?= Html::hiddenInput('fixture_id', (int) $f->id) ?>
                            <?= Html::submitButton('<i class="bi bi-wrench-adjustable"></i> ' . Yii::t('app', 'Reconcile'), [
                                'class' => 'btn btn-outline-danger btn-sm ms-1',
                                'data-confirm' => Yii::t('app', 'Reconcile this terminal match using its frozen score?'),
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

</div>
