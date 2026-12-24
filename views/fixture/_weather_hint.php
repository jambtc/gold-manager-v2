<?php

declare(strict_types=1);

/**
 * SIP-0315 phase 4: forecast weather and its effect on the tactics.
 *
 * @var yii\web\View $this
 * @var array{code:string,label:string,icon:string,favoured:list<string>,penalised:list<string>,heated:bool} $hint
 */

use yii\helpers\Html;

?>
<div class="gm-weather-hint" role="note">
    <p class="gm-weather-hint-head">
        <i class="bi <?= Html::encode($hint['icon']) ?>" aria-hidden="true"></i>
        <?= Html::encode(Yii::t('app', 'Expected weather: {weather}', ['weather' => $hint['label']])) ?>
    </p>
    <?php if ($hint['favoured'] === [] && $hint['penalised'] === []): ?>
        <p class="gm-weather-hint-none"><?= Html::encode(Yii::t('app', 'No effect on tactics.')) ?></p>
    <?php else: ?>
        <dl class="gm-weather-hint-list">
            <?php if ($hint['favoured'] !== []): ?>
                <div class="is-up">
                    <dt><i class="bi bi-arrow-up-short" aria-hidden="true"></i><?= Html::encode(Yii::t('app', 'Favoured tactics')) ?></dt>
                    <dd><?= Html::encode(implode(', ', $hint['favoured'])) ?></dd>
                </div>
            <?php endif; ?>
            <?php if ($hint['penalised'] !== []): ?>
                <div class="is-down">
                    <dt><i class="bi bi-arrow-down-short" aria-hidden="true"></i><?= Html::encode(Yii::t('app', 'Penalised tactics')) ?></dt>
                    <dd><?= Html::encode(implode(', ', $hint['penalised'])) ?></dd>
                </div>
            <?php endif; ?>
        </dl>
        <?php if ($hint['heated']): ?>
            <p class="gm-weather-hint-note"><?= Html::encode(Yii::t('app', 'Home match on your heated pitch: penalties halved.')) ?></p>
        <?php endif; ?>
    <?php endif; ?>
</div>
