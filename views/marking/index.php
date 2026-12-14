<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Fixture $fixture */
/** @var app\models\Team $myTeam */
/** @var app\models\Team $oppTeam */
/** @var app\models\FormationSlot[] $myStarters */
/** @var app\models\FormationSlot[] $myDefenders */
/** @var array[] $oppRoster */
/** @var app\models\ManMarking[] $markings */

use app\assets\MarkingAsset;
use app\components\PitchZoneHelper;
use app\components\UiIconHelper;
use app\models\Fixture;
use yii\helpers\Html;
use yii\helpers\Json;
use yii\helpers\Url;

MarkingAsset::register($this);
$this->title = Yii::t('app', 'Man Markings');
$this->params['breadcrumbs'][] = ['label' => Yii::t('app', 'Matches'), 'url' => ['/fixture/index']];
$this->params['breadcrumbs'][] = $this->title;
$canEdit = $fixture->status === Fixture::STATUS_SCHEDULED && $fixture->competition?->type !== 'youth';
$displayZone = static function (int $zone): int {
    if (!PitchZoneHelper::isOnPitch($zone)) {
        return 0;
    }
    if (PitchZoneHelper::isStoredDisplayZone($zone)) {
        return PitchZoneHelper::decodeStoredDisplayZone($zone);
    }
    if (PitchZoneHelper::isGoalkeeperZone($zone)) {
        return PitchZoneHelper::DISPLAY_GK_ZONE;
    }
    return PitchZoneHelper::isCurrentZone($zone) ? PitchZoneHelper::toLegacyDisplayZone($zone) : $zone;
};
$markerOptions = [];
foreach ($myDefenders as $slot) {
    if ($slot->player) {
        $markerOptions[(int) $slot->player_id] = $slot->player->name . ' (' . $slot->player->position . ')';
    }
}
$ownSlots = [];
foreach ($myStarters as $slot) {
    if (!$slot->player || !($zone = $displayZone((int) $slot->zone))) {
        continue;
    }
    $ownSlots[] = ['player_id' => (int) $slot->player_id, 'zone' => $zone,
        'name' => $slot->player->name, 'number' => (int) $slot->player->number,
        'position' => (string) $slot->player->position];
}
$opponentSlots = [];
$targetOptions = [];
foreach ($oppRoster as $player) {
    $id = (int) ($player['player_id'] ?? 0);
    if ($id <= 0) {
        continue;
    }
    $targetOptions[$id] = (string) $player['name'] . ' (' . (string) $player['position'] . ') ' . (string) ($player['skill'] ?? '');
    $zone = $displayZone((int) ($player['zone'] ?? 0));
    if ($zone) {
        $opponentSlots[] = ['player_id' => $id, 'zone' => $zone,
            'name' => (string) $player['name'], 'number' => (int) ($player['number'] ?? 0),
            'position' => (string) $player['position']];
    }
}
$roleOrder = ['GK' => 0, 'DF' => 1, 'MF' => 2, 'WG' => 3, 'FW' => 4];
$sortPlayers = static fn (array $a, array $b): int =>
    [$roleOrder[$a['position'] ?? ''] ?? 5, (int) ($a['number'] ?? 0), (int) ($a['player_id'] ?? 0)]
    <=> [$roleOrder[$b['position'] ?? ''] ?? 5, (int) ($b['number'] ?? 0), (int) ($b['player_id'] ?? 0)];
usort($ownSlots, $sortPlayers);
$opponentList = $oppRoster;
usort($opponentList, $sortPlayers);
$playerLabel = static function (array $player): string {
    $number = (int) ($player['number'] ?? 0);
    return Html::tag('span', $number >= 1 && $number <= 99 ? (string) $number : '-', ['class' => 'marking-number text-gold'])
        . Html::tag('span', UiIconHelper::renderPositionBadge((string) ($player['position'] ?? '?')), ['class' => 'marking-role'])
        . Html::tag('span', Html::encode((string) $player['name']), ['class' => 'marking-name']);
};
$config = [
    'fixtureId' => (int) $fixture->id, 'canEdit' => $canEdit,
    'ownSlots' => $ownSlots, 'opponentSlots' => $opponentSlots,
    'markerIds' => array_keys($markerOptions), 'targetIds' => array_keys($targetOptions),
    'ownSide' => (int) $fixture->home_team_id === (int) $myTeam->id ? 'home' : 'away',
    'gkZone' => PitchZoneHelper::DISPLAY_GK_ZONE,
    'markings' => array_map(static fn ($m): array => ['id' => (int) $m->id,
        'markerId' => (int) $m->marker_id, 'targetId' => (int) $m->marked_id], $markings),
    'assignUrl' => Url::to(['/marking/assign']), 'removeUrl' => Url::to(['/marking/remove']),
    'csrfParam' => Yii::$app->request->csrfParam, 'csrfToken' => Yii::$app->request->getCsrfToken(),
    'messages' => [
        'selectMarker' => Yii::t('app', 'Select a defender or midfielder from the left pitch first.'),
        'limit' => Yii::t('app', 'Maximum 3 markings per match.'),
        'error' => Yii::t('app', 'Error saving marking.'),
        'network' => Yii::t('app', 'Network error.'),
    ],
];
?>
<script type="application/json" id="marking-config"><?= Json::htmlEncode($config) ?></script>
<div id="marking-page">
    <div class="d-flex align-items-center justify-content-between gap-3 mb-4">
        <div>
            <h1 class="h4 text-white"><?= Html::encode($this->title) ?></h1>
            <div class="text-muted-gm small"><?= Html::encode($fixture->homeTeam->name) ?> &middot; <?= Html::encode($fixture->awayTeam->name) ?>
                &middot; <?= Html::encode(Yii::$app->formatter->asDatetime($fixture->match_date, 'php:d/m H:i')) ?></div>
        </div>
        <div class="d-flex align-items-center gap-2">
            <span class="badge bg-secondary"><?= count($markings) ?>/3</span>
            <?= Html::a('<i class="bi bi-arrow-left" aria-hidden="true"></i> ' . Html::encode(Yii::t('app', 'Back')),
                ['/formation/view'], ['class' => 'btn btn-outline-secondary btn-sm']) ?>
        </div>
    </div>
    <p id="marking-status" class="text-danger small" role="status" aria-live="polite"></p>
    <div class="row g-4">
        <div class="col-lg-8">
            <div id="marking-pitches" class="row g-3" hidden>
                <?php foreach (['own' => $myTeam, 'opponent' => $oppTeam] as $side => $team): ?>
                    <section class="col-sm-6">
                        <h2 class="h6 text-white mb-2"><?= Html::encode($team->name) ?></h2>
                        <div id="marking-<?= $side ?>-canvas" class="marking-scene" role="img" aria-label="<?= Html::encode($team->name) ?>"></div>
                        <div class="text-center text-muted-gm small mt-1">
                            <i class="bi bi-arrow-<?= $side === 'own' ? 'up' : 'down' ?>" aria-hidden="true"></i>
                            <?= Yii::t('app', 'ATTACK') ?>
                        </div>
                    </section>
                <?php endforeach; ?>
            </div>
            <p id="marking-unavailable" class="text-muted-gm small" role="status"><?= Yii::t('app', '3D view unavailable. Data remains available below.') ?></p>
            <div class="row g-3 mt-2">
                <?php foreach (['own' => $ownSlots, 'opponent' => $opponentList] as $side => $players): ?>
                    <section class="col-sm-6">
                        <h2 class="h6 text-white"><?= Html::encode($side === 'own' ? $myTeam->name : $oppTeam->name) ?></h2>
                        <ul class="list-unstyled mb-0">
                            <?php foreach ($players as $player): ?>
                                <?php $id = (int) ($player['player_id'] ?? 0);
                                $eligible = $canEdit && array_key_exists($id, $side === 'own' ? $markerOptions : $targetOptions); ?>
                                <li class="py-1">
                                    <?php if ($eligible): ?>
                                        <button type="button" class="btn btn-outline-secondary btn-sm marking-player marking-player-label w-100 text-start" data-side="<?= $side ?>" data-player-id="<?= $id ?>" aria-pressed="false"><?= $playerLabel($player) ?></button>
                                    <?php else: ?>
                                        <span class="marking-player-label marking-player-unavailable text-muted-gm small" aria-disabled="true"><?= $playerLabel($player) ?></span>
                                    <?php endif; ?>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </section>
                <?php endforeach; ?>
            </div>
        </div>
        <aside class="col-lg-4">
            <h2 class="h6 text-white mb-3"><?= Yii::t('app', 'Active markings') ?></h2>
            <?php if (!$markings): ?>
                <p class="text-muted-gm small"><?= Yii::t('app', 'No markings assigned yet.') ?></p>
            <?php endif; ?>
            <?php foreach ($markings as $marking): ?>
                <div class="d-flex align-items-center justify-content-between gap-2 border-bottom border-secondary py-2">
                    <span class="small text-white"><?= Html::encode($marking->marker?->name ?? '#' . $marking->marker_id) ?>
                        <i class="bi bi-arrow-right text-gold" aria-hidden="true"></i>
                        <?= Html::encode($marking->marked?->name ?? '#' . $marking->marked_id) ?></span>
                    <?php if ($canEdit): ?>
                        <?= Html::beginForm(['/marking/remove', 'id' => (int) $marking->id], 'post', ['class' => 'marking-remove', 'data-marking-id' => (int) $marking->id]) ?>
                        <button type="submit" class="btn btn-outline-danger btn-sm" title="<?= Html::encode(Yii::t('app', 'Remove marking')) ?>" aria-label="<?= Html::encode(Yii::t('app', 'Remove marking')) ?>"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
                        <?= Html::endForm() ?>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </aside>
    </div>
</div>
