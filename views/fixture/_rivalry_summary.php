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
$heatColor = $heat >= 70 ? '#f87171' : ($heat >= 40 ? '#fb923c' : '#facc15');
$homeIsTeamA = (int) $fixture->home_team_id === (int) $rivalry->team_a_id;
$homeWins = $homeIsTeamA ? (int) $rivalry->team_a_wins : (int) $rivalry->team_b_wins;
$awayWins = $homeIsTeamA ? (int) $rivalry->team_b_wins : (int) $rivalry->team_a_wins;
?>

<div class="gm-rivalry-summary <?= $compact ? 'gm-rivalry-summary-compact' : '' ?>"
     style="<?= $compact ? 'margin-top:.75rem;padding-top:.55rem;border-top:1px solid var(--border)' : 'display:inline-flex;align-items:center;gap:.75rem;margin-top:.8rem;padding:.42rem .75rem;border:1px solid rgba(245,158,11,.25);border-radius:.4rem;background:rgba(245,158,11,.06)' ?>">
    <span style="font-size:.76rem;color:<?= $heatColor ?>;font-weight:800;white-space:<?= $compact ? 'normal' : 'nowrap' ?>">
        <i class="bi bi-lightning-charge-fill"></i> <?= Html::encode($heatLabel) ?>
    </span>
    <span style="font-size:.7rem;color:var(--text-secondary);white-space:<?= $compact ? 'normal' : 'nowrap' ?>">
        <?= Yii::t('app', '{count} matches', ['count' => (int) $rivalry->matches_played]) ?>
    </span>
    <span style="font-size:.72rem;color:#fff;font-weight:700;white-space:<?= $compact ? 'normal;overflow-wrap:anywhere' : 'nowrap' ?>"
          title="<?= Html::encode(Yii::t('app', 'Home wins - draws - away wins')) ?>">
        <?= Html::encode($fixture->homeTeam->name) ?>
        <?= $homeWins ?>–<?= (int) $rivalry->draws ?>–<?= $awayWins ?>
        <?= Html::encode($fixture->awayTeam->name) ?>
    </span>
</div>
