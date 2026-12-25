<?php

declare(strict_types=1);

/**
 * @var \yii\web\View $this
 * @var string|null $panelColumnClass
 * @var int|null $pitchMaxWidth
 * @var array|null $kitPalette
 * @var string|null $cameraContext
 * @var string|null $weather
 * @var bool|null $heatedPitch
 */
$showEvents = isset($showEvents) ? (bool) $showEvents : (isset($showScorers) ? (bool) $showScorers : true);
$panelColumnClass = (string) ($panelColumnClass ?? 'col-lg-5');
$pitchMaxWidth = (int) ($pitchMaxWidth ?? 460);
?>

<div class="<?= $panelColumnClass ?>" id="tab-formazioni-panel">
    <div class="gm-card">
        <div id="formations-loading" class="text-center py-4 text-muted-gm">
            <i class="bi bi-hourglass-split me-2"></i><?= Yii::t('app', 'Loading lineups...') ?>
        </div>
        <div id="formations-content" style="display:none">
            <div style="max-width:<?= $pitchMaxWidth ?>px;margin:0 auto">
                <?= $this->render('_pitch_grid_combined', ['kitPalette' => $kitPalette ?? null, 'cameraContext' => $cameraContext ?? null, 'weather' => $weather ?? null, 'heatedPitch' => $heatedPitch ?? false]) ?>
            </div>
        </div>
    </div>

    <?php if ($showEvents): ?>
        <div class="row g-3 mt-3">
            <div class="col-12">
                <div class="gm-card flex-shrink-0" id="match-events-card">
                    <h6 class="text-white fw-bold mb-2" style="font-size:.8rem">
                        <i class="bi bi-list-ol text-gold me-1"></i><?= Yii::t('app', 'Events') ?>
                    </h6>
                    <div id="match-events-sheet" class="gm-scorer-sheet">
                        <div class="text-muted-gm text-center py-1">—</div>
                    </div>
                </div>
            </div>
        </div>
    <?php endif; ?>
</div>
