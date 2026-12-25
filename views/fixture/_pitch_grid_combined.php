<?php

declare(strict_types=1);

/** @var array|null $homeSlots */
/** @var array|null $awaySlots */

use yii\helpers\Html;
use yii\helpers\Json;

$pitchMaxWidth = max(100, min(1200, (int) ($pitchMaxWidth ?? 460)));
$cameraContext = in_array($cameraContext ?? null, ['live', 'replay'], true) ? $cameraContext : 'shared';
$teams = [];
$slotSets = ['home' => $homeSlots ?? [], 'away' => $awaySlots ?? []];
$names = ['home' => $homeName ?? '', 'away' => $awayName ?? ''];
foreach ($slotSets as $side => $slots) {
    $players = [];
    foreach ($slots as $zone => $slot) {
        $players[] = [
            'zone' => (int) $zone,
            'player_id' => (int) ($slot['player_id'] ?? 0),
            'name' => (string) ($slot['name'] ?? ''),
            'number' => (int) ($slot['number'] ?? 0),
            'position' => (string) ($slot['position'] ?? ''),
        ];
    }
    $teams[$side] = ['team_name' => (string) $names[$side], 'players' => $players];
    if (isset($kitPalette[$side], $kitPalette['gk'][$side])) {
        $teams[$side]['kit'] = $kitPalette[$side];
        $teams[$side]['goalkeeper_kit'] = $kitPalette['gk'][$side];
    }
}
?>
<div class="combi-viewer" id="match-pitch" data-camera-context="<?= $cameraContext ?>" data-lineups="<?= Html::encode(Json::htmlEncode($teams)) ?>">
    <noscript><link rel="stylesheet" href="<?= Html::encode(Yii::getAlias('@web/css/noscript-fallback.css')) ?>"></noscript>
    <div id="pitch-3d-unavailable" class="text-muted-gm py-2" role="status" hidden>
        <?= Html::encode(Yii::t('app', '3D view unavailable. Data remains available below.')) ?>
    </div>
    <div id="pitch-3d-wrap" hidden>
<?php if ($cameraContext === 'replay' || $cameraContext === 'live'): ?>
        <?php /* SIP-0320: animated match scene (replay and live); shape and camera switch in bundles/match-3d/match-3d.css */ ?>
        <div id="pitch-3d-canvas" class="match3d-canvas"></div>
        <div id="pitch-3d-controls" class="match3d-controls"
             data-camera-label="<?= Html::encode(Yii::t('app', 'Camera')) ?>"
             data-cam-tv="<?= Html::encode(Yii::t('app', 'TV')) ?>"
             data-cam-tactical="<?= Html::encode(Yii::t('app', 'Tactical')) ?>"
             data-cam-goal="<?= Html::encode(Yii::t('app', 'Behind the goal')) ?>"></div>
<?php else: ?>
        <div id="pitch-3d-canvas" style="width:100%;max-width:<?= $pitchMaxWidth ?>px;aspect-ratio:2/3;margin:0 auto;border-radius:.5rem;overflow:hidden"></div>
        <div id="pitch-3d-controls" data-reset-label="<?= Html::encode(Yii::t('app', 'Reset')) ?>"
             data-title="<?= Html::encode(Yii::t('app', '3D view')) ?>"
             data-height-label="<?= Html::encode(Yii::t('app', 'Height (Y)')) ?>"
             data-distance-label="<?= Html::encode(Yii::t('app', 'Distance (Z)')) ?>"
             data-rotation-label="<?= Html::encode(Yii::t('app', 'Rotation')) ?>"
             data-pan-label="<?= Html::encode(Yii::t('app', 'Vertical framing')) ?>"
             data-pan-up="<?= Html::encode(Yii::t('app', 'Up')) ?>"
             data-pan-down="<?= Html::encode(Yii::t('app', 'Down')) ?>"
             data-pan-center="<?= Html::encode(Yii::t('app', 'Centered')) ?>"></div>
<?php endif; ?>
    </div>
    <details id="pitch-lineups" open hidden>
        <summary><?= Html::encode(Yii::t('app', 'Lineups')) ?></summary>
        <div class="row g-2 mt-1">
            <?php foreach ($teams as $side => $team): ?>
                <div class="col-12 col-sm-6">
                    <strong id="pitch-<?= $side ?>-name"><?= Html::encode($team['team_name']) ?></strong>
                    <ul id="pitch-<?= $side ?>-players" class="list-unstyled mb-0">
                        <?php foreach ($team['players'] as $player): ?>
                            <li><?= Html::encode($player['number'] . ' ' . $player['position'] . ' - ' . $player['name']) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endforeach; ?>
        </div>
    </details>
</div>
