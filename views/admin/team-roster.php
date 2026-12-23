<?php

declare(strict_types=1);

use yii\helpers\Html;
use yii\helpers\Url;

/** @var yii\web\View $this */
/** @var app\models\Team $team */
/** @var app\models\Player[] $players */
/** @var app\models\Player[] $youths */
/** @var app\components\PlayerValuator $valuator */
/** @var array<int,array{goals:int,assists:int}> $seasonStatsMap */
/** @var int $season */
/** @var array<int,array<string,int>> $skillPreviousMap */

// The layout encodes the title: encoding it here too showed entities literally.
$this->title = $team->name . ' — ' . Yii::t('app', 'Roster (admin)');
?>
<div class="ad-head">
    <div>
        <h1><i class="bi bi-shield" aria-hidden="true"></i><?= Html::encode($team->name) ?> <span class="ad-st off" style="font-size:.74rem"><?= Html::encode(Yii::t('app', 'Read only')) ?></span></h1>
        <p><?= Html::encode(Yii::t('app', 'First team and youth roster, without actions.')) ?></p>
    </div>
    <div class="ad-acts">
        <a class="ad-btn-ghost" href="<?= Url::to(['/team/profile', 'id' => (int) $team->id]) ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i> <?= Html::encode(Yii::t('app', 'Back to club')) ?></a>
    </div>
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
