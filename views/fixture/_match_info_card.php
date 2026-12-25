<?php

declare(strict_types=1);

use yii\helpers\Html;

/**
 * @var \yii\web\View $this
 * @var \app\models\Fixture $fixture
 * @var string|null $weatherLabel     null = no data: the row is omitted (finished replay)
 * @var bool|null $weatherFixed       true = label comes from the stored weather code: live updates must not replace it
 * @var string|null $spectatorsLabel  null = no data: the row is omitted (finished replay)
 * @var bool $showLiveDebugControls
 * @var \app\models\ClubRivalry|null $rivalry
 * @var bool|null $bare               true = no card shell (inside a panel that is already a card)
 */

$showLiveDebugControls = isset($showLiveDebugControls) ? (bool) $showLiveDebugControls : false;
$rivalry = $rivalry ?? null;
$bare = !empty($bare);
?>

<div class="<?= $bare ? 'gm-match-info' : 'gm-card flex-shrink-0' ?>">
    <h6 class="text-white fw-bold mb-2" style="font-size:.8rem">
        <i class="bi bi-info-circle text-gold me-1"></i><?= Yii::t('app', 'Info') ?>
    </h6>
    <ul class="attribute-list" style="font-size:.75rem">
        <li>
            <span class="text-muted-gm"><?= Yii::t('app', 'Stadium') ?></span>
            <span class="text-white" style="font-size:.72rem"><?= \yii\helpers\Html::encode($fixture->homeTeam->stadium->name ?? Yii::t('app', 'Municipal Stadium')) ?></span>
        </li>
        <li>
            <span class="text-muted-gm"><?= Yii::t('app', 'Competition') ?></span>
            <span class="text-gold" style="font-size:.72rem"><?= \yii\helpers\Html::encode($fixture->competition->name) ?></span>
        </li>
        <?php if ($weatherLabel !== null): ?>
        <li>
            <span class="text-muted-gm"><?= Yii::t('app', 'Weather') ?></span>
            <span id="info-weather" class="text-white" style="font-size:.72rem"<?= !empty($weatherFixed) ? ' data-weather-fixed="1"' : '' ?>><?= \yii\helpers\Html::encode($weatherLabel) ?></span>
        </li>
        <?php endif; ?>
        <?php if ($spectatorsLabel !== null): ?>
        <li>
            <span class="text-muted-gm"><?= Yii::t('app', 'Spectators') ?></span>
            <span id="info-spectators" class="text-white" style="font-size:.72rem"><?= \yii\helpers\Html::encode($spectatorsLabel) ?></span>
        </li>
        <?php endif; ?>
    </ul>

    <?= $this->render('_rivalry_summary', [
        'fixture' => $fixture,
        'rivalry' => $rivalry,
        'compact' => true,
    ]) ?>
    <?php if ($showLiveDebugControls): ?>
        <div class="live-status-wrap">
            <span id="live-transport-badge" class="text-right live-transport-badge"><?= Yii::t('app', 'LIVE') ?>: <?= Yii::t('app', 'INIT') ?></span>
            <!-- <button type="button" id="live-debug-toggle" class="live-debug-btn"><?= Yii::t('app', 'DBG OFF') ?></button> -->
        </div>
    <?php endif; ?>
</div>
