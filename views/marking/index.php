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
        . Html::tag('span', UiIconHelper::renderPositionBadge((string) ($player['position'] ?? '?'), true, 12, 'font-size:.72rem;'), ['class' => 'marking-role'])
        . Html::tag('span', Html::encode((string) $player['name']), ['class' => 'marking-name']);
};
$isYouth = $fixture->competition?->type === 'youth';
$markingSlots = [];
foreach (array_slice(array_values($markings), 0, 3) as $marking) {
    $markingSlots[] = [
        'marking' => $marking,
        'marker' => ['name' => $marking->marker?->name ?? '#' . $marking->marker_id,
            'number' => (int) ($marking->marker?->number ?? 0), 'position' => (string) ($marking->marker?->position ?? '?')],
        'target' => ['name' => $marking->marked?->name ?? '#' . $marking->marked_id,
            'number' => (int) ($marking->marked?->number ?? 0), 'position' => (string) ($marking->marked?->position ?? '?')],
    ];
}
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
        'freeSlot' => Yii::t('app', 'Free slot'),
        'chooseTarget' => Yii::t('app', '{name}: now choose the opponent'),
    ],
];
?>
<script type="application/json" id="marking-config"><?= Json::htmlEncode($config) ?></script>
<div id="marking-page" class="mk-page">
    <div class="mk-head">
        <div>
            <h1><?= Html::encode($this->title) ?></h1>
            <p class="mk-match"><?= Html::encode($fixture->homeTeam->name) ?> &middot; <?= Html::encode($fixture->awayTeam->name) ?>
                &middot; <?= Html::encode(Yii::$app->formatter->asDatetime($fixture->match_date, 'php:d/m H:i')) ?></p>
        </div>
        <?= Html::a('<i class="bi bi-arrow-left" aria-hidden="true"></i> ' . Html::encode(Yii::t('app', 'Back to tactics')),
            ['/formation/view'], ['class' => 'btn btn-outline-gold']) ?>
    </div>

    <section class="mk-slots" aria-labelledby="mk-slots-h">
        <div class="mk-slots-head">
            <h2 id="mk-slots-h"><i class="bi bi-person-lock" aria-hidden="true"></i> <?= Yii::t('app', 'Active markings') ?>
                <span class="mk-count"><?= count($markings) ?>/3</span></h2>
            <?php if ($canEdit): ?>
                <span class="mk-who"><?= Yii::t('app', 'Maximum 3 markings per match.') ?></span>
            <?php else: ?>
                <span class="mk-who"><i class="bi bi-lock" aria-hidden="true"></i>
                    <?= $isYouth
                        ? Yii::t('app', 'Man markings are not available in youth matches.')
                        : Yii::t('app', 'The match has started: markings can no longer be changed.') ?></span>
            <?php endif; ?>
        </div>
        <ol class="mk-slot-list">
            <?php for ($i = 0; $i < 3; $i++): ?>
                <?php if (isset($markingSlots[$i])): $slotData = $markingSlots[$i]; ?>
                    <li class="full">
                        <span class="mk-who-pair"><?= $playerLabel($slotData['marker']) ?></span>
                        <i class="bi bi-arrow-right" aria-hidden="true"></i>
                        <span class="visually-hidden"><?= Yii::t('app', 'marks') ?></span>
                        <span class="mk-who-pair"><?= $playerLabel($slotData['target']) ?></span>
                        <?php if ($canEdit): ?>
                            <?= Html::beginForm(['/marking/remove', 'id' => (int) $slotData['marking']->id], 'post', ['class' => 'marking-remove', 'data-marking-id' => (int) $slotData['marking']->id]) ?>
                            <button type="submit" class="mk-rm" title="<?= Html::encode(Yii::t('app', 'Remove marking')) ?>" aria-label="<?= Html::encode(Yii::t('app', 'Remove marking')) ?>"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
                            <?= Html::endForm() ?>
                        <?php endif; ?>
                    </li>
                <?php else: ?>
                    <li class="empty"<?= $i === count($markingSlots) && $canEdit ? ' id="marking-next-slot"' : '' ?>><?= Yii::t('app', 'Free slot') ?></li>
                <?php endif; ?>
            <?php endfor; ?>
        </ol>
    </section>

    <p id="marking-status" class="mk-status" role="status" aria-live="polite"></p>
    <p id="marking-unavailable" class="mk-unavailable" role="status"><?= Yii::t('app', '3D view unavailable. Data remains available below.') ?></p>

    <div class="mk-grid">
        <?php foreach (['own' => [$myTeam, $ownSlots], 'opponent' => [$oppTeam, $opponentList]] as $side => [$team, $players]): ?>
            <section class="gm-card" aria-labelledby="mk-<?= $side ?>-h">
                <h2 id="mk-<?= $side ?>-h">
                    <?php if ($canEdit): ?><span class="mk-step" aria-hidden="true"><?= $side === 'own' ? 1 : 2 ?></span><?php endif; ?>
                    <?= Html::encode($team->name) ?>
                    <?php if ($canEdit): ?>
                        <span class="meta"><?= $side === 'own' ? Yii::t('app', 'choose who marks') : Yii::t('app', 'choose who is marked') ?></span>
                    <?php endif; ?>
                </h2>
                <div class="marking-pitch" hidden>
                    <div id="marking-<?= $side ?>-canvas" class="marking-scene" role="img" aria-label="<?= Html::encode($team->name) ?>"></div>
                    <div class="mk-attack">
                        <i class="bi bi-arrow-<?= $side === 'own' ? 'up' : 'down' ?>" aria-hidden="true"></i>
                        <?= Yii::t('app', 'ATTACK') ?>
                    </div>
                </div>
                <ul class="mk-list">
                    <?php foreach ($players as $player): ?>
                        <?php $id = (int) ($player['player_id'] ?? 0);
                        $eligible = $canEdit && array_key_exists($id, $side === 'own' ? $markerOptions : $targetOptions);
                        $skill = $side === 'opponent' ? trim((string) ($player['skill'] ?? '')) : ''; ?>
                        <li>
                            <?php if ($eligible): ?>
                                <button type="button" class="marking-player marking-player-label" data-side="<?= $side ?>" data-player-id="<?= $id ?>" aria-pressed="false"><?= $playerLabel($player) ?><?= $skill !== '' ? Html::tag('em', Html::encode($skill)) : '' ?></button>
                            <?php else: ?>
                                <span class="marking-player-label marking-player-unavailable" aria-disabled="true"><?= $playerLabel($player) ?><?= $skill !== '' ? Html::tag('em', Html::encode($skill)) : '' ?></span>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endforeach; ?>
    </div>
</div>
