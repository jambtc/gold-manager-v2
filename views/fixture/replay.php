<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Fixture $fixture */
/** @var app\models\MatchEvent[] $existingEvents */
/** @var app\models\MatchState|null $state */
/** @var array $homeStrength  po/def/mid/att/ovr */
/** @var array $awayStrength  po/def/mid/att/ovr */

use yii\helpers\Json;
use yii\helpers\Url;
use app\assets\FixtureReplayAsset;
use app\components\MatchWeather;

$this->title = $fixture->homeTeam->name . ' vs ' . $fixture->awayTeam->name . ' — Replay';
$this->params['breadcrumbs'][] = ['label' => Yii::t('app', 'Calendar'), 'url' => ['index']];
$this->params['breadcrumbs'][] = Yii::t('app', 'Replay');
FixtureReplayAsset::register($this);

$this->registerJsFile('https://cdn.jsdelivr.net/npm/canvas-confetti@1.6.0/dist/confetti.browser.min.js');

$sideLabel = ['L' => Yii::t('app', 'left wing'), 'C' => Yii::t('app', 'centre'), 'R' => Yii::t('app', 'right wing')];

// SIP-0267 (2026-09-29): the pitch now starts on the kickoff XI (see FixtureViewHelper::
// kickoffSubstitutionMap), so replay playback needs the incoming player's own number/position to
// actually show the swap when it reaches each substitution's minute — batch-fetch once, not per event.
$subInIds = [];
foreach ($existingEvents as $ev) {
    if ($ev->type === 'substitution') {
        $d = $ev->detail ? json_decode($ev->detail, true) : null;
        if (is_array($d) && !empty($d['in'])) {
            $subInIds[] = (int) $d['in'];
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
                'name'      => $d['in_name'] ?? '',
                'number'    => (int) $inRow['number'],
                'position'  => (string) $inRow['position'],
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
        // SIP-0270 step 3: the spatial signal persisted at kickoff/tick time (steps 1-2), read by
        // the replay before falling back to the legacy `side`/BALL_DEPTH heuristics.
        'attack_lane'        => is_array($d) ? ($d['attack_lane'] ?? null) : null,
        'attack_lane_source' => is_array($d) ? ($d['attack_lane_source'] ?? null) : null,
        'attack_side'        => is_array($d) ? ($d['attack_side'] ?? null) : null,
        'ball_position'      => is_array($d) ? ($d['ball_position'] ?? null) : null,
        'detail'    => $detail,
        'suspense_text' => is_array($d) ? ($d['suspense_text'] ?? null) : null,
        'talent'    => is_array($d) ? ($d['talent'] ?? null) : null,
        'talent_level' => is_array($d) && isset($d['talent_level']) ? (int) $d['talent_level'] : null,
        'player_name' => is_array($d) ? ($d['player_name'] ?? $d['talent_player_name'] ?? null) : null,
        'sub_out_id' => $subOutId,
        'sub_in'     => $d['sub_in'] ?? $subIn,
    ];
}

// Final score for the reveal at the end of the replay (issue #40: hidden until then, no spoiler).
$homeScore = 0;
$awayScore = 0;
foreach ($existingEvents as $ev) {
    if ($ev->type === 'goal') {
        $ev->team_side === 'home' ? $homeScore++ : $awayScore++;
    }
}

$eventsSheet = \app\components\ScorerSheetService::buildEventsFromEvents($existingEvents);

$kitPalette = \app\components\MatchKitService::palette($fixture, $state);
// SIP-0215 phase 6: this is the live StrengthProfile the match engine scores with.
$homeStrength = \app\components\FormationStrengthHelper::forFixtureSide($fixture, $state, 'home');
$awayStrength = \app\components\FormationStrengthHelper::forFixtureSide($fixture, $state, 'away');
$strengthRows = [
    Yii::t('app', 'Overall') => [(int) ($homeStrength['overall'] ?? 0), (int) ($awayStrength['overall'] ?? 0)],
    'GK' => [(int) ($homeStrength['dept']['GK'] ?? 0), (int) ($awayStrength['dept']['GK'] ?? 0)],
    'DEF' => [(int) ($homeStrength['dept']['DF'] ?? 0), (int) ($awayStrength['dept']['DF'] ?? 0)],
    'MID' => [(int) ($homeStrength['dept']['MF'] ?? 0), (int) ($awayStrength['dept']['MF'] ?? 0)],
    'ATT' => [(int) ($homeStrength['dept']['FW'] ?? 0), (int) ($awayStrength['dept']['FW'] ?? 0)],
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
$viewerSide = in_array($userSide ?? null, ['home', 'away'], true) ? $userSide : null;
?>

<?= $this->render('_replay_shell', [
    'fixture' => $fixture,
    'kitPalette' => $kitPalette,
    'pitch' => [
        'cameraContext' => 'replay',
        'weather' => $fixture->weather,
        'heatedPitch' => MatchWeather::teamHasHeatedPitch((int) $fixture->home_team_id),
    ],
    'strengthRows' => $strengthRows,
    'eventsSheet' => $eventsSheet,
    'weatherLabel' => $weatherLabel,
    'spectatorsLabel' => $spectatorsLabel,
    'viewerSide' => $viewerSide,
    'homeScore' => $homeScore,
    'awayScore' => $awayScore,
    'defaultSpeedMs' => 1500,
    'panelLink' => ['label' => Yii::t('app', 'Go to report'), 'icon' => 'bi-file-earmark-text', 'url' => ['/fixture/view', 'id' => $fixture->id], 'revealAtEnd' => true],
    'shieldPrefix' => 'replayShield',
    'rivalry' => $rivalry ?? null,
]) ?>

<?php
$formationsUrl = Url::to(['fixture/formations', 'fixtureId' => $fixture->id]);
?>
<script type="application/json" id="gm-replay-config" data-gm-global="GM_REPLAY_CONFIG"><?= Json::htmlEncode([
        'fixtureId' => (int)$fixture->id,
        'events' => $jsEvents,
        'formationsUrl' => $formationsUrl,
        'viewerSide' => $viewerSide,
        'teams' => ['home' => (string) $fixture->homeTeam->name, 'away' => (string) $fixture->awayTeam->name],
        'playerUrl' => Url::to(['/player/view', 'id' => '__ID__']),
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
            'openPlayer' => Yii::t('app', 'Open player profile'),
        ],
        'eventLabels' => [
            'pre_match' => Yii::t('app', 'PRE-MATCH'),
            'goal' => Yii::t('app', 'GOAL'),
            'gk_save' => Yii::t('app', 'SAVE'),
            'near_miss' => Yii::t('app', 'NEAR MISS'),
            'substitution' => Yii::t('app', 'SUBSTITUTION'),
            'tactic_change' => Yii::t('app', 'TACTIC CHANGE'),
            'half_time' => Yii::t('app', 'HALF TIME'),
            'half_time_analysis' => Yii::t('app', 'HALF-TIME ANALYSIS'),
            'full_time' => Yii::t('app', 'FULL TIME'),
            'full_time_analysis' => Yii::t('app', 'FINAL ANALYSIS'),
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
            'setpiece_setup' => Yii::t('app', 'SETUP'),
            'offside' => Yii::t('app', 'OFFSIDE'),
            'offside_trap_success' => Yii::t('app', 'OFFSIDE TRAP'),
            'offside_trap_fail' => Yii::t('app', 'OFFSIDE TRAP BEATEN'),
            'talent_dribbling_success' => Yii::t('app', 'DRIBBLING TALENT'),
            'talent_marking_stop' => Yii::t('app', 'MARKING TALENT'),
            'talent_speed_break' => Yii::t('app', 'SPEED TALENT'),
            'talent_heading_open_play' => Yii::t('app', 'HEADING TALENT'),
            'talent_heading_goal' => Yii::t('app', 'HEADING TALENT'),
            'talent_vision' => Yii::t('app', 'VISION TALENT'),
            'talent_creativity' => Yii::t('app', 'CREATIVITY TALENT'),
            'talent_finishing' => Yii::t('app', 'FINISHING TALENT'),
            'talent_reflex_save' => Yii::t('app', 'REFLEX TALENT'),
            'talent_composure' => Yii::t('app', 'COMPOSURE TALENT'),
            'talent_set_piece' => Yii::t('app', 'SET-PIECE TALENT'),
        ],
        'goalChants' => [
            Yii::t('app', 'COME ON!'),
            Yii::t('app', 'GOAL!'),
            Yii::t('app', 'WE ARE THE TEAM!'),
            Yii::t('app', 'LET\'S GO!'),
            Yii::t('app', 'IN THE NET!'),
        ],
]) ?></script>
