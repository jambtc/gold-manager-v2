<?php

declare(strict_types=1);

use yii\helpers\Html;

/** @var app\models\Fixture $fixture */
/** @var app\models\ClubRivalry|null $rivalry */
/** @var bool|null $compact */

$compact = $compact ?? false;
if ($rivalry === null || (int) $rivalry->score < 20) {
    return;
}

$heat = (int) $rivalry->score;
$heatLabel = $heat >= 70
    ? Yii::t('app', 'Derby')
    : ($heat >= 40 ? Yii::t('app', 'Heated rivalry') : Yii::t('app', 'Rivalry'));
$heatClass = $heat >= 70 ? 'is-derby' : ($heat >= 40 ? 'is-heated' : 'is-rivalry');
$homeIsTeamA = (int) $fixture->home_team_id === (int) $rivalry->team_a_id;
$homeWins = $homeIsTeamA ? (int) $rivalry->team_a_wins : (int) $rivalry->team_b_wins;
$awayWins = $homeIsTeamA ? (int) $rivalry->team_b_wins : (int) $rivalry->team_a_wins;
?>

<div class="gm-rivalry-summary <?= $compact ? 'gm-rivalry-summary-compact' : '' ?>">
    <span class="gm-rivalry-heat <?= $heatClass ?>">
        <i class="bi bi-lightning-charge-fill" aria-hidden="true"></i> <?= Html::encode($heatLabel) ?>
    </span>
    <span class="gm-rivalry-count">
        <?= Yii::t('app', '{count} matches', ['count' => (int) $rivalry->matches_played]) ?>
    </span>
    <span class="gm-rivalry-record"
          title="<?= Html::encode(Yii::t('app', 'Home wins - draws - away wins')) ?>">
        <?= Html::encode($fixture->homeTeam->name) ?>
        <?= $homeWins ?>–<?= (int) $rivalry->draws ?>–<?= $awayWins ?>
        <?= Html::encode($fixture->awayTeam->name) ?>
    </span>
</div>
