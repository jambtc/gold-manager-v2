<?php

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var app\models\Team $team */
/** @var app\models\Player[] $players */
/** @var app\models\Player[] $youths */
/** @var app\components\PlayerValuator $valuator */
/** @var array<int,array{goals:int,assists:int}> $seasonStatsMap */
/** @var int $season */
/** @var array<int,array<string,int>> $skillPreviousMap */

$this->title = Html::encode($team->name) . ' — ' . Yii::t('app', 'Roster (admin)');
?>

<div class="container-xxl py-4">
    <div class="d-flex align-items-center gap-3 mb-4">
        <div>
            <h1 class="h3 fw-black mb-0"><?= Html::encode($team->name) ?></h1>
            <p class="text-muted-gm mb-0"><?= Yii::t('app', 'Read-only roster (admin) — SIP-0231') ?></p>
        </div>
        <?= Html::a('<i class="bi bi-arrow-left"></i> ' . Yii::t('app', 'Back to club'), ['/team/profile', 'id' => (int) $team->id], ['class' => 'btn btn-sm btn-outline-light ms-auto', 'encode' => false]) ?>
    </div>

    <?= $this->render('@app/views/team/view', [
        'team'             => $team,
        'players'          => $players,
        'valuator'         => $valuator,
        'seasonStatsMap'   => $seasonStatsMap,
        'season'           => $season,
        'skillPreviousMap' => $skillPreviousMap,
        'showActions'      => false,
    ]) ?>

    <div class="mt-4">
        <?= $this->render('@app/views/academy/roster', [
            'team'        => $team,
            'youths'      => $youths,
            'showActions' => false,
        ]) ?>
    </div>
</div>
