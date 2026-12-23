<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Team[] $teams */
/** @var array<int,string> $teamLeague team_id => label */

use yii\helpers\Html;

$this->title = Yii::t('app', 'Quick Friendly');

$options = ['' => '— ' . Yii::t('app', 'Select') . ' —'];
foreach ($teams as $team) {
    $options[(int) $team->id] = $team->name . ' [' . ($teamLeague[$team->id] ?? '—') . ']' . ($team->is_cpu ? '' : ' ★');
}
?>
<div class="ad-head">
    <div>
        <h1><i class="bi bi-play-circle" aria-hidden="true"></i><?= Html::encode(Yii::t('app', 'Quick Friendly')) ?> <span class="ad-st warn" style="font-size:.72rem"><?= Html::encode(Yii::t('app', 'TEST')) ?></span></h1>
        <p><?= Html::encode(Yii::t('app', 'Create and instantly simulate a friendly match between two teams.')) ?>
            <?= Html::encode(Yii::t('app', 'Pure engine/AI commentary test')) ?>: <strong style="color:#fff"><?= Html::encode(Yii::t('app', 'no effect on standings, fatigue, experience or team news.')) ?></strong></p>
    </div>
</div>

<section class="ad-card" style="max-width:720px">
    <?= Html::beginForm(['/admin/play-friendly'], 'post', [
        'class' => 'ad-fr-form',
        'data-busy-label' => Yii::t('app', 'Simulation in progress…'),
    ]) ?>
        <label class="ad-fld"><?= Html::encode(Yii::t('app', 'Home Team')) ?>
            <?= Html::dropDownList('home_team_id', null, $options, ['class' => 'ad-ctl', 'required' => true]) ?>
        </label>
        <span class="ad-fr-vs" aria-hidden="true">vs</span>
        <label class="ad-fld"><?= Html::encode(Yii::t('app', 'Away Team')) ?>
            <?= Html::dropDownList('away_team_id', null, $options, ['class' => 'ad-ctl', 'required' => true]) ?>
        </label>
        <button type="submit" class="ad-btn-gold" style="grid-column:1/-1;justify-content:center">
            <i class="bi bi-play-circle" aria-hidden="true"></i> <?= Html::encode(Yii::t('app', 'Simulate Friendly')) ?>
        </button>
    <?= Html::endForm() ?>
    <p class="ad-hint" style="margin:.7rem 0 0"><?= Html::encode(Yii::t('app', '★ = team run by a manager.')) ?></p>
</section>

<section class="ad-card" style="max-width:720px;margin-top:1rem">
    <h2><i class="bi bi-terminal" aria-hidden="true"></i> <?= Html::encode(Yii::t('app', 'You can also simulate from console')) ?></h2>
    <pre class="ad-mono" style="margin:0;white-space:pre-wrap;background:rgba(0,0,0,.25);padding:.7rem .8rem;border-radius:.5rem">docker exec gold-manager-php php /var/www/html/yii game/friendly &lt;homeId&gt; &lt;awayId&gt;</pre>
</section>
