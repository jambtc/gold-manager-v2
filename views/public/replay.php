<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Fixture $fixture */
/** @var app\models\MatchEvent[] $existingEvents */
/** @var app\models\MatchState|null $state */
/** @var array $homeStrength  po/def/mid/att/ovr */
/** @var array $awayStrength  po/def/mid/att/ovr */
/** @var array $homeSlots */
/** @var array $awaySlots */

use yii\helpers\Html;
use yii\helpers\Json;
use app\assets\FixtureReplayAsset;
use app\components\ScorerSheetService;

$this->title = Yii::t('app', 'Replay') . ': ' . $fixture->homeTeam->name . ' - ' . $fixture->awayTeam->name;
FixtureReplayAsset::register($this);
$this->registerJsFile('https://cdn.jsdelivr.net/npm/canvas-confetti@1.6.0/dist/confetti.browser.min.js');

$sideLabel = ['L' => Yii::t('app', 'left wing'), 'C' => Yii::t('app', 'centre'), 'R' => Yii::t('app', 'right wing')];

$subInIds = [];
foreach ($existingEvents as $ev) {
    if ($ev->type === 'substitution') {
        $data = $ev->detail ? json_decode($ev->detail, true) : null;
        if (is_array($data) && !empty($data['in'])) {
            $subInIds[] = (int) $data['in'];
        }
    }
}
$subInPlayers = $subInIds
    ? \app\models\Player::find()->select(['id', 'number', 'position'])->where(['id' => array_unique($subInIds)])->indexBy('id')->asArray()->all()
    : [];

// Pre-process events for JS: only meaningful ones + detail as readable string
$jsEvents = [];
foreach ($existingEvents as $ev) {
    $detail = '';
    $d = $ev->detail ? json_decode($ev->detail, true) : null;
    if (is_array($d)) {
        if (isset($d['description'])) {
            $detail = \app\components\CommentaryTemplateService::harmonizeSuspenseDescription(
                (string) ($d['suspense_text'] ?? ''),
                (string) $d['description']
            );
        }
        elseif (isset($d['home_score']))   $detail = "{$d['home_score']}–{$d['away_score']}";
        elseif (isset($d['home']))         $detail = "HT {$d['home']}–{$d['away']}";
        elseif (isset($d['side']))         $detail = $sideLabel[$d['side']] ?? $d['side'];
        elseif (isset($d['tactic']))       $detail = $d['tactic'];
    }
    $subOutId = null;
    $subIn = null;
    if ($ev->type === 'substitution' && is_array($d) && !empty($d['out']) && !empty($d['in'])) {
        $subOutId = (int) $d['out'];
        $inRow = $subInPlayers[(int) $d['in']] ?? null;
        if ($inRow) {
            $subIn = [
                'player_id' => (int) $d['in'],
                'name' => (string) ($d['in_name'] ?? ''),
                'number' => (int) $inRow['number'],
                'position' => (string) $inRow['position'],
            ];
        }
    }
    $jsEvents[] = [
        'minute'    => $ev->minute,
        'added_minute' => (int) $ev->added_minute,
        'type'      => $ev->type,
        'team_side' => $ev->team_side,
        'tactic'    => is_array($d) ? ($d['tactic'] ?? null) : null,
        'sequence_version' => $d['sequence_version'] ?? null,
        'batch_id' => $d['batch_id'] ?? null,
        'pair_index' => $d['pair_index'] ?? null,
        'pairs' => $d['pairs'] ?? null,
        'in' => $d['in'] ?? null,
        'player_id' => $ev->player_id !== null ? (int) $ev->player_id : null,
        'side'      => is_array($d) ? ($d['side'] ?? null) : null,
        // Same persisted spatial signal as the authenticated replay.
        'attack_lane'        => is_array($d) ? ($d['attack_lane'] ?? null) : null,
        'attack_lane_source' => is_array($d) ? ($d['attack_lane_source'] ?? null) : null,
        'attack_side'        => is_array($d) ? ($d['attack_side'] ?? null) : null,
        'ball_position'      => is_array($d) ? ($d['ball_position'] ?? null) : null,
        'detail'    => $detail,
        'suspense_text' => is_array($d) ? ($d['suspense_text'] ?? null) : null,
        'sub_out_id' => $subOutId,
        'sub_in' => $d['sub_in'] ?? $subIn,
    ];
}

// Final score for the reveal at the end of the replay (issue #40: no spoiler before then).
$homeScore = 0;
$awayScore = 0;
foreach ($existingEvents as $ev) {
    if ($ev->type === 'goal') {
        $ev->team_side === 'home' ? $homeScore++ : $awayScore++;
    }
}

$eventsSheet = ScorerSheetService::buildEventsFromEvents($existingEvents);

$kitPalette = \app\components\MatchKitService::palette($fixture, $state);
// SIP-0215 phase 6: the StrengthProfile the match engine scored with (po/def/mid/att/ovr here).
$strengthRows = [
    Yii::t('app', 'Overall') => [(int) ($homeStrength['ovr'] ?? 0), (int) ($awayStrength['ovr'] ?? 0)],
    'GK' => [(int) ($homeStrength['po'] ?? 0), (int) ($awayStrength['po'] ?? 0)],
    'DEF' => [(int) ($homeStrength['def'] ?? 0), (int) ($awayStrength['def'] ?? 0)],
    'MID' => [(int) ($homeStrength['mid'] ?? 0), (int) ($awayStrength['mid'] ?? 0)],
    'ATT' => [(int) ($homeStrength['att'] ?? 0), (int) ($awayStrength['att'] ?? 0)],
];

$initialWeather = null;
$initialSpectators = null;
foreach ($existingEvents as $seedEvent) {
    if ($seedEvent->type !== 'pre_match' || !$seedEvent->detail) {
        continue;
    }
    $seedDetail = json_decode((string) $seedEvent->detail, true) ?: [];
    $initialWeather = isset($seedDetail['weather']) ? (string) $seedDetail['weather'] : null;
    $initialSpectators = isset($seedDetail['spectators']) ? (int) $seedDetail['spectators'] : null;
    break;
}
// SIP-0315: a stored weather code wins over the narrated text and is shown in the viewer's language.
$initialWeather = \app\components\MatchWeather::label($fixture->weather) ?? $initialWeather;
// A finished match never updates these again: without pre-match data the rows are omitted (null).
$weatherLabel = $initialWeather ?: null;
$spectatorsLabel = $initialSpectators !== null ? number_format($initialSpectators, 0, ',', '.') : null;
?>

<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <div>
        <span class="badge bg-secondary"><i class="bi bi-arrow-repeat"></i> <?= Yii::t('app', 'Replay') ?></span>
        <span class="text-muted-gm ms-2" style="font-size:.75rem;letter-spacing:.06em;text-transform:uppercase">
            <?= Yii::t('app', 'Serie A') ?> &middot; <?= Yii::t('app', 'League leader') ?>
        </span>
    </div>
    <?= Html::a('<i class="bi bi-arrow-left me-1"></i>' . Yii::t('app', 'Back to home'), ['/site/index'], ['class' => 'btn btn-sm btn-outline-gold']) ?>
</div>

<?= $this->render('//fixture/_replay_shell', [
    'fixture' => $fixture,
    'kitPalette' => $kitPalette,
    'pitch' => [
        'homeSlots' => $homeSlots,
        'awaySlots' => $awaySlots,
        'homeName' => $fixture->homeTeam->name,
        'awayName' => $fixture->awayTeam->name,
        'cameraContext' => 'replay',
        'weather' => $fixture->weather,
        'heatedPitch' => \app\components\MatchWeather::teamHasHeatedPitch((int) $fixture->home_team_id),
    ],
    'strengthRows' => $strengthRows,
    'eventsSheet' => $eventsSheet,
    'weatherLabel' => $weatherLabel,
    'spectatorsLabel' => $spectatorsLabel,
    'viewerSide' => null,
    'homeScore' => $homeScore,
    'awayScore' => $awayScore,
    'defaultSpeedMs' => 1000,
    'panelLink' => ['label' => Yii::t('app', 'Back to home'), 'icon' => 'bi-arrow-left', 'url' => ['/site/index']],
    'shieldPrefix' => 'pubReplayShield',
    'rivalry' => null,
]) ?>

<script type="application/json" id="gm-public-replay-config" data-gm-global="GM_REPLAY_CONFIG"><?= Json::htmlEncode([
        'fixtureId' => (int)$fixture->id,
        'events' => $jsEvents,
        'formationsUrl' => '',
        'viewerSide' => null,
        'teams' => ['home' => (string) $fixture->homeTeam->name, 'away' => (string) $fixture->awayTeam->name],
        // Guests do not open player profiles: lineup slots stay plain.
        'playerUrl' => '',
        'labels' => [
            'phaseFirstHalf' => Yii::t('app', 'FIRST HALF'),
            'phaseHalfTime' => Yii::t('app', 'HALF TIME'),
            'phaseSecondHalf' => Yii::t('app', 'SECOND HALF'),
            'phaseExtraTime' => Yii::t('app', 'EXTRA TIME'),
            'phaseShootout' => Yii::t('app', 'PENALTY SHOOTOUT'),
            'phaseFinished' => Yii::t('app', 'FULL TIME'),
            'goalTitle' => Yii::t('app', 'GOAL!'),
            'goalSubtitle' => Yii::t('app', 'Goal! An extraordinary move!'),
            'startReplayPrompt' => Yii::t('app', 'Press Start to begin the replay'),
            'ready' => Yii::t('app', 'READY'),
            'start' => Yii::t('app', 'Start'),
            'resume' => Yii::t('app', 'Resume'),
            'goalBy' => Yii::t('app', 'Goal'),
            'yellowCard' => Yii::t('app', 'Yellow card'),
            'redCard' => Yii::t('app', 'Red card'),
            'substitutedAt' => Yii::t('app', 'Subbed off'),
        ],
        'eventLabels' => [
            'pre_match' => Yii::t('app', 'PRE-MATCH'),
            'goal' => Yii::t('app', 'GOAL'),
            'gk_save' => Yii::t('app', 'SAVE'),
            'near_miss' => Yii::t('app', 'NEAR MISS'),
            'substitution' => Yii::t('app', 'SUBSTITUTION'),
            'tactic_change' => Yii::t('app', 'TACTIC CHANGE'),
            'half_time' => Yii::t('app', 'HALF TIME'),
            'full_time' => Yii::t('app', 'FULL TIME'),
            'kickoff' => Yii::t('app', 'KICK-OFF'),
            'goal_restart' => Yii::t('app', 'PLAY RESTARTS'),
            'second_half_start' => Yii::t('app', 'SECOND HALF'),
            'extra_time_interval' => Yii::t('app', 'EXTRA TIME PREPARATION'),
            'extra_time_start' => Yii::t('app', 'EXTRA TIME'),
            'extra_time_half_time' => Yii::t('app', 'EXTRA-TIME INTERVAL'),
            'extra_time_second_half_start' => Yii::t('app', 'SECOND EXTRA-TIME PERIOD'),
            'penalty_shootout_wait' => Yii::t('app', 'PENALTY SHOOTOUT PREPARATION'),
            'penalty_shootout_start' => Yii::t('app', 'PENALTY SHOOTOUT'),
            'penalty_shootout_taker' => Yii::t('app', 'PENALTY TAKER'),
            'penalty_shootout_goal' => Yii::t('app', 'PENALTY SCORED'),
            'penalty_shootout_saved' => Yii::t('app', 'PENALTY SAVED'),
            'penalty_shootout_miss' => Yii::t('app', 'PENALTY MISSED'),
            'penalty_shootout' => Yii::t('app', 'PENALTY SHOOTOUT'),
            'yellow_card' => Yii::t('app', 'YELLOW CARD'),
            'red_card' => Yii::t('app', 'RED CARD'),
            'midfield_duel' => Yii::t('app', 'MIDFIELD DUEL'),
            'attack_attempt' => Yii::t('app', 'ATTACK'),
            'corner' => Yii::t('app', 'CORNER'),
            'freekick' => Yii::t('app', 'FREE KICK'),
            'penalty_awarded' => Yii::t('app', 'PENALTY'),
            'penalty_miss' => Yii::t('app', 'PENALTY MISSED'),
        ],
        'goalChants' => [
            Yii::t('app', 'COME ON!'),
            Yii::t('app', 'GOAL!'),
            Yii::t('app', 'WE ARE THE TEAM!'),
            Yii::t('app', 'LET\'S GO!'),
            Yii::t('app', 'IN THE NET!'),
        ],
]) ?></script>
