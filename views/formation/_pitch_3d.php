<?php

declare(strict_types=1);

/** @var array<int, app\models\FormationSlot> $activeSlots */

use yii\helpers\Html;

$zoneOptions = [];
foreach (range(1, 64) as $zone) {
    $name = $activeSlots[$zone]->player->name ?? '-';
    $zoneOptions[$zone] = Yii::t('app', 'Zone') . ' ' . $zone . ' - ' . $name;
}
?>
<div id="formation-scene" class="formation-scene" hidden></div>
<noscript><style>#formation-text-controls[hidden], #formation-scene-unavailable[hidden] { display: block !important; }</style></noscript>
<p id="formation-scene-unavailable" class="text-muted-gm small" role="status" hidden><?= Yii::t('app', '3D view unavailable. Data remains available below.') ?></p>
<p id="formation-zone-detail" class="text-muted-gm small mb-2" role="status" aria-live="polite">-</p>
<div id="formation-text-controls" hidden>
<div class="d-flex align-items-end gap-2 mb-2">
    <div class="flex-grow-1" style="min-width:0">
        <?= Html::label(Yii::t('app', 'Zone'), 'formation-zone', ['class' => 'text-muted-gm small']) ?>
        <?= Html::dropDownList('display_zone', 64, $zoneOptions, ['id' => 'formation-zone', 'class' => 'form-select form-select-sm bg-dark text-white border-secondary']) ?>
    </div>
    <button type="button" id="formation-zone-select" class="btn btn-outline-gold btn-sm" title="<?= Html::encode(Yii::t('app', 'Select')) ?>" aria-label="<?= Html::encode(Yii::t('app', 'Select')) ?>"><i class="bi bi-check-lg" aria-hidden="true"></i></button>
</div>
<div id="formation-slot-list" class="formation-slot-list">
    <?php foreach ($activeSlots as $zone => $slot): ?>
        <?php if (!$slot->player) { continue; } ?>
        <button type="button" class="btn btn-outline-secondary btn-sm text-start formation-slot" data-zone="<?= (int) $zone ?>" data-player-id="<?= (int) $slot->player_id ?>" aria-pressed="false">
            <?= Html::encode($zoneOptions[$zone]) ?>
        </button>
    <?php endforeach; ?>
</div>
</div>
