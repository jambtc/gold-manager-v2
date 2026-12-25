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
use app\components\FixtureViewHelper;
use app\components\ScorerSheetService;
use app\models\Team;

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

// Final score and match stats from events
$homeScore = 0;
$awayScore = 0;
$repSaves = 0;
$repNearMiss = 0;
foreach ($existingEvents as $ev) {
    if ($ev->type === 'goal') {
        $ev->team_side === 'home' ? $homeScore++ : $awayScore++;
    }
    if ($ev->type === 'gk_save') {
        $repSaves++;
    }
    if ($ev->type === 'near_miss') {
        $repNearMiss++;
    }
}
$repMinute = $state ? (int) $state->current_minute : 90;

$eventsSheet = ScorerSheetService::buildEventsFromEvents($existingEvents);

$kitPalette = \app\components\MatchKitService::palette($fixture, $state);
$homeColorLeft = $kitPalette['home']['crest_left'];
$homeColorRight = $kitPalette['home']['crest_right'];
$awayColorLeft = $kitPalette['away']['crest_left'];
$awayColorRight = $kitPalette['away']['crest_right'];
$homeLetter = mb_substr((string)$fixture->homeTeam->name, 0, 1);
$awayLetter = mb_substr((string)$fixture->awayTeam->name, 0, 1);
// SIP-0215 phase 6: this is the live StrengthProfile the match engine scores with,
// not a separate UI estimate — say so on hover.
$strengthBadge = static fn(int $value, string $title): string => Html::tag('span', (string) $value, [
    'class' => 'scoreboard-strength-badge',
    'title' => $title,
]);
$homeStrengthTitle = \app\components\FormationStrengthHelper::strengthTitle($homeStrength);
$awayStrengthTitle = \app\components\FormationStrengthHelper::strengthTitle($awayStrength);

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

<div class="fixture-replay fixture-live">

    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
        <div>
            <span class="badge bg-secondary"><i class="bi bi-arrow-repeat"></i> <?= Yii::t('app', 'Replay') ?></span>
            <span class="text-muted-gm ms-2" style="font-size:.75rem;letter-spacing:.06em;text-transform:uppercase">
                <?= Yii::t('app', 'Serie A') ?> &middot; <?= Yii::t('app', 'League leader') ?>
            </span>
        </div>
        <?= Html::a('<i class="bi bi-arrow-left me-1"></i>' . Yii::t('app', 'Back to home'), ['/site/index'], ['class' => 'btn btn-sm btn-outline-gold']) ?>
    </div>

    <!-- Controls -->
    <div class="gm-card py-3 px-4 mb-4 d-flex align-items-center justify-content-between flex-wrap gap-3">
        <div class="d-flex align-items-center gap-3">
            <button type="button" id="btn-play" class="btn btn-gold fw-bold px-4">
                <i class="bi bi-play-fill me-1" aria-hidden="true"></i><?= Yii::t('app', 'Start') ?>
            </button>
            <button type="button" id="btn-pause" class="btn btn-outline-secondary px-3" disabled
                    aria-label="<?= Html::encode(Yii::t('app', 'Pause')) ?>" title="<?= Html::encode(Yii::t('app', 'Pause')) ?>">
                <i class="bi bi-pause-fill" aria-hidden="true"></i>
            </button>
            <button type="button" id="btn-reset" class="btn btn-outline-secondary px-3"
                    aria-label="<?= Html::encode(Yii::t('app', 'Restart')) ?>" title="<?= Html::encode(Yii::t('app', 'Restart')) ?>">
                <i class="bi bi-skip-start-fill" aria-hidden="true"></i>
            </button>
        </div>

        <div class="d-flex align-items-center gap-2">
            <span class="text-muted-gm small"><?= Yii::t('app', 'Speed:') ?></span>
            <?php foreach ([['1×', 1000], ['2×', 500], ['5×', 200], ['10×', 100]] as [$lbl, $ms]): ?>
                <button
                    class="btn btn-sm speed-btn <?= $ms === 1000 ? 'btn-gold' : 'btn-outline-secondary' ?>"
                    data-speed-ms="<?= $ms ?>"><?= $lbl ?></button>
            <?php endforeach; ?>
        </div>

        <div class="text-muted-gm small" data-replay-reveal hidden>
            <?= Yii::t('app', 'Final result:') ?>
            <strong class="text-gold"><?= $homeScore ?>–<?= $awayScore ?></strong>
        </div>
    </div>

    <!-- Row 1: scoreboard + info -->
    <div class="row g-3 mb-3 align-items-stretch">
        <div class="col-md-9">
            <div class="scoreboard text-center animate__animated animate__fadeInDown" style="margin-bottom:0">
                <div class="scoreboard-mobile-crests">
                    <div class="scoreboard-side-crest">
                        <?= FixtureViewHelper::renderShieldSvg($homeColorLeft, $homeColorRight, $homeLetter, 58, 64, 'pubReplayShield', 'home') ?>
                        <?= $strengthBadge((int) ($homeStrength['ovr'] ?? 0), $homeStrengthTitle) ?>
                    </div>
                    <div class="scoreboard-side-crest">
                        <?= FixtureViewHelper::renderShieldSvg($awayColorLeft, $awayColorRight, $awayLetter, 58, 64, 'pubReplayShield', 'away') ?>
                        <?= $strengthBadge((int) ($awayStrength['ovr'] ?? 0), $awayStrengthTitle) ?>
                    </div>
                </div>
                <div class="row align-items-center gx-3">
                    <div class="col-md-2 d-none d-md-flex justify-content-start">
                        <div class="scoreboard-side-crest">
                            <?= FixtureViewHelper::renderShieldSvg($homeColorLeft, $homeColorRight, $homeLetter, 96, 108, 'pubReplayShield', 'home') ?>
                            <?= $strengthBadge((int) ($homeStrength['ovr'] ?? 0), $homeStrengthTitle) ?>
                        </div>
                    </div>
                    <div class="col-12 col-md-8">
                        <div class="row align-items-center">
                            <div class="col-6 col-md-5 order-1 order-md-0">
                                <div class="text-end">
                                    <div class="team-name-live text-white mb-1"><?= Html::encode($fixture->homeTeam->name) ?></div>
                                    <div class="mt-1 team-dept-stats" style="margin-left:auto">
                                        <?= FixtureViewHelper::renderStrengthBar('PO', (int)$homeStrength['po']) ?>
                                        <?= FixtureViewHelper::renderStrengthBar('DIF', (int)$homeStrength['def']) ?>
                                        <?= FixtureViewHelper::renderStrengthBar('CEN', (int)$homeStrength['mid']) ?>
                                        <?= FixtureViewHelper::renderStrengthBar('ATT', (int)$homeStrength['att']) ?>
                                    </div>
                                </div>
                            </div>
                            <div class="col-12 col-md-2 order-3 order-md-0 mt-2 mt-md-0 scoreboard-score-col">
                                <div class="score-display" id="score-text">
                                    <span id="home-score">0</span>:<span id="away-score">0</span>
                                </div>
                                <div class="match-clock mb-2" id="match-clock">0'</div>
                                <div id="match-phase" class="text-gold small fw-bold text-uppercase">
                                    <?= Yii::t('app', 'NOT STARTED') ?>
                                </div>
                            </div>
                            <div class="col-6 col-md-5 order-2 order-md-0">
                                <div class="text-start">
                                    <div class="team-name-live text-white mb-1" style="white-space: nowrap;overflow: hidden;text-overflow: ellipsis;"><?= Html::encode($fixture->awayTeam->name) ?></div>
                                    <div class="mt-1 team-dept-stats">
                                        <?= FixtureViewHelper::renderStrengthBar('PO', (int)$awayStrength['po']) ?>
                                        <?= FixtureViewHelper::renderStrengthBar('DIF', (int)$awayStrength['def']) ?>
                                        <?= FixtureViewHelper::renderStrengthBar('CEN', (int)$awayStrength['mid']) ?>
                                        <?= FixtureViewHelper::renderStrengthBar('ATT', (int)$awayStrength['att']) ?>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="ai-wrap">
                            <div class="ai-track">
                                <div class="ai-fill-home" id="ai-fill-home"></div>
                                <div class="ai-fill-away" id="ai-fill-away"></div>
                                <div class="ai-center"></div>
                                <div class="ai-dot" id="ai-dot"></div>
                            </div>
                        </div>
                        <div id="match-progress-bar" style="display:none"></div>
                    </div>
                    <div class="col-md-2 d-none d-md-flex justify-content-end">
                        <div class="scoreboard-side-crest">
                            <?= FixtureViewHelper::renderShieldSvg($awayColorLeft, $awayColorRight, $awayLetter, 96, 108, 'pubReplayShield', 'away') ?>
                            <?= $strengthBadge((int) ($awayStrength['ovr'] ?? 0), $awayStrengthTitle) ?>
                        </div>
                    </div>
                </div>
            </div><!-- /scoreboard -->
        </div><!-- /col-md-9 -->
        <div class="col-md-3 d-none d-md-flex flex-column gap-3">
            <?= $this->render('//fixture/_match_info_card', [
                'fixture' => $fixture,
                'weatherLabel' => $weatherLabel,
                'spectatorsLabel' => $spectatorsLabel,
                'showLiveDebugControls' => false,
            ]) ?>
        </div>
    </div>

    <!-- Row 2: cronaca + formazioni + stats -->
    <div class="row g-4 public-replay-main-layout">
        <div class="col-lg-4 public-replay-commentary">
            <div class="gm-card h-100">
                <h3 class="h5 mb-3 text-white">
                    <i class="bi bi-chat-left-text text-gold me-2"></i><?= Yii::t('app', 'Commentary') ?>
                </h3>
                <div class="event-log" id="event-log" style="min-height:300px">
                    <div id="no-events-msg" class="text-center py-5 text-muted-gm">
                        <i class="bi bi-play-circle d-block fs-1 mb-2 opacity-25"></i>
                        <?= Yii::t('app', 'Press Start to begin the replay') ?>
                    </div>
                </div>
            </div>
        </div>

        <div class="col-lg-5" id="tab-formazioni-panel">
            <div class="gm-card">
                <div style="max-width:460px;margin:0 auto">
                    <?= $this->render('//fixture/_pitch_grid_combined', [
                        'homeSlots'    => $homeSlots,
                        'cameraContext' => 'replay',
                        'kitPalette' => $kitPalette,
                        'awaySlots'    => $awaySlots,
                        'homeName'     => $fixture->homeTeam->name,
                        'awayName'     => $fixture->awayTeam->name,
                        'weather'      => $fixture->weather,
                        'heatedPitch'  => \app\components\MatchWeather::teamHasHeatedPitch((int) $fixture->home_team_id),
                    ]) ?>
                </div>
            </div>

            <div class="row g-3 mt-3 public-replay-events" data-replay-reveal hidden>
                <div class="col-12">
                    <?= $this->render('//fixture/_match_events_card', [
                        'eventsSheet' => $eventsSheet,
                        'userSide'    => null,
                    ]) ?>
                </div>
            </div>
        </div>

        <div class="col-lg-3 d-flex flex-column gap-3 public-replay-stats">
            <div class="gm-card">
                <h3 class="h5 mb-3 text-white"><i class="bi bi-pie-chart text-gold me-2"></i><?= Yii::t('app', 'Statistics') ?></h3>
                <ul class="attribute-list">
                    <li><span class="text-muted-gm"><?= Yii::t('app', 'Home goals') ?></span> <span id="stat-home-goals" class="text-white fw-bold">0</span></li>
                    <li><span class="text-muted-gm"><?= Yii::t('app', 'Away goals') ?></span> <span id="stat-away-goals" class="text-white fw-bold">0</span></li>
                    <li><span class="text-muted-gm"><?= Yii::t('app', 'Saves') ?></span> <span id="stat-saves" class="text-white">0</span></li>
                    <li><span class="text-muted-gm"><?= Yii::t('app', 'Shots off target') ?></span> <span id="stat-near" class="text-white">0</span></li>
                    <li><span class="text-muted-gm"><?= Yii::t('app', 'Minute') ?></span> <span id="stat-minute" class="text-muted-gm">—</span></li>
                </ul>
            </div>
            <div>
                <?= Html::a('<i class="bi bi-arrow-left me-1"></i>' . Yii::t('app', 'Back to home'), ['/site/index'], ['class' => 'btn btn-outline-gold w-100', 'encode' => false]) ?>
            </div>
        </div>
    </div>

    <div class="d-md-none mt-3">
        <?= $this->render('//fixture/_match_info_card', [
            'fixture' => $fixture,
            'weatherLabel' => $weatherLabel,
            'spectatorsLabel' => $spectatorsLabel,
            'showLiveDebugControls' => false,
        ]) ?>
    </div>
</div>

<script type="application/json" id="gm-public-replay-config" data-gm-global="GM_REPLAY_CONFIG"><?= Json::htmlEncode([
        'fixtureId' => (int)$fixture->id,
        'events' => $jsEvents,
        'formationsUrl' => '',
        'viewerSide' => null,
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
