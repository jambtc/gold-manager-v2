<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Fixture $fixture */
/** @var app\models\MatchEvent[] $existingEvents */
/** @var app\models\MatchState|null $state */
/** @var array $homeStrength  po/def/mid/att/ovr */
/** @var array $awayStrength  po/def/mid/att/ovr */

use yii\helpers\Html;
use yii\helpers\Json;
use yii\helpers\Url;
use yii\db\Query;
use app\assets\FixtureReplayAsset;
use app\components\FixtureViewHelper;
use app\components\PitchZoneHelper;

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

$loadLineup = static function (int $teamId): array {
    $rows = (new Query())
        ->select(['p.name'])
        ->from('{{%formation}} f')
        ->innerJoin('{{%formation_slot}} fs', 'fs.formation_id = f.id')
        ->innerJoin('{{%player}} p', 'p.id = fs.player_id')
        ->where(['f.team_id' => $teamId, 'f.is_active' => 1])
        ->andWhere(new \yii\db\Expression(PitchZoneHelper::onPitchSql('fs.zone')))
        ->andWhere(['is not', 'fs.player_id', null])
        ->orderBy(['fs.zone' => SORT_ASC, 'p.id' => SORT_ASC])
        ->limit(11)
        ->column();
    if (!empty($rows)) {
        return array_values($rows);
    }
    return (new Query())
        ->select(['name'])
        ->from('{{%player}}')
        ->where(['team_id' => $teamId])
        ->orderBy(['general_skill' => SORT_DESC, 'id' => SORT_ASC])
        ->limit(11)
        ->column();
};

$homeLineup = $loadLineup((int)$fixture->home_team_id);
$awayLineup = $loadLineup((int)$fixture->away_team_id);
$kitPalette = \app\components\MatchKitService::palette($fixture, $state);
$homeColorLeft = $kitPalette['home']['crest_left'];
$homeColorRight = $kitPalette['home']['crest_right'];
$awayColorLeft = $kitPalette['away']['crest_left'];
$awayColorRight = $kitPalette['away']['crest_right'];
$homeLetter = mb_substr((string)$fixture->homeTeam->name, 0, 1);
$awayLetter = mb_substr((string)$fixture->awayTeam->name, 0, 1);
$homeStrength = \app\components\FormationStrengthHelper::forFixtureSide($fixture, $state, 'home');
$awayStrength = \app\components\FormationStrengthHelper::forFixtureSide($fixture, $state, 'away');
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
            <?php foreach ([['1×', 1500], ['2×', 500], ['5×', 200], ['10×', 100]] as [$lbl, $ms]): ?>
                <button type="button"
                    class="btn btn-sm speed-btn <?= $ms === 1500 ? 'btn-gold' : 'btn-outline-secondary' ?>"
                    data-speed-ms="<?= $ms ?>"><?= $lbl ?></button>
            <?php endforeach; ?>
        </div>

        <div class="text-muted-gm small" data-replay-reveal hidden>
            <?= Yii::t('app', 'Final result:') ?>
            <strong class="text-gold"><?= $homeScore ?>–<?= $awayScore ?></strong>
        </div>
    </div>

    <!-- Row 1: scoreboard + info/marcatori -->
    <div class="row g-3 mb-3 align-items-stretch">
        <!-- Scoreboard col-9 -->
        <div class="col-md-9">
            <div class="scoreboard text-center animate__animated animate__fadeInDown" style="margin-bottom:0">
                <div class="scoreboard-mobile-crests">
                    <div class="scoreboard-side-crest">
                        <?= FixtureViewHelper::renderShieldSvg($homeColorLeft, $homeColorRight, $homeLetter, 58, 64, 'replayShield', 'home') ?>
                        <?= $strengthBadge((int) $homeStrength['overall'], $homeStrengthTitle) ?>
                    </div>
                    <div class="scoreboard-side-crest">
                        <?= FixtureViewHelper::renderShieldSvg($awayColorLeft, $awayColorRight, $awayLetter, 58, 64, 'replayShield', 'away') ?>
                        <?= $strengthBadge((int) $awayStrength['overall'], $awayStrengthTitle) ?>
                    </div>
                </div>
                <div class="row align-items-center gx-3">
                    <div class="col-md-2 d-none d-md-flex justify-content-start">
                        <div class="scoreboard-side-crest">
                            <?= FixtureViewHelper::renderShieldSvg($homeColorLeft, $homeColorRight, $homeLetter, 96, 108, 'replayShield', 'home') ?>
                            <?= $strengthBadge((int) $homeStrength['overall'], $homeStrengthTitle) ?>
                        </div>
                    </div>
                    <div class="col-12 col-md-8">
                        <div class="row align-items-center">
                            <div class="col-6 col-md-5 order-1 order-md-0 scoreboard-team-col scoreboard-home-col">
                                <div class="text-end">
                                    <div class="team-name-live text-white mb-1"><?= Html::encode($fixture->homeTeam->name) ?></div>
                                    <div class="mt-1 team-dept-stats" style="margin-left:auto">
                                        <?= FixtureViewHelper::renderStrengthBar('GK', (int)($homeStrength['dept']['GK'] ?? 0)) ?>
                                        <?= FixtureViewHelper::renderStrengthBar('DEF', (int)($homeStrength['dept']['DF'] ?? 0)) ?>
                                        <?= FixtureViewHelper::renderStrengthBar('MID', (int)($homeStrength['dept']['MF'] ?? 0)) ?>
                                        <?= FixtureViewHelper::renderStrengthBar('ATT', (int)($homeStrength['dept']['FW'] ?? 0)) ?>
                                    </div>
                                </div>
                            </div>
                            <div class="col-12 col-md-2 order-3 order-md-0 mt-2 mt-md-0 scoreboard-score-col">
                                <div class="score-display" id="score-text">
                                    <span id="home-score">0</span>:<span id="away-score">0</span>
                                </div>
                                <?php if ($fixture->home_penalties !== null && $fixture->away_penalties !== null): ?>
                                    <div class="text-muted-gm" style="font-size:.66rem" data-replay-reveal hidden><?= Html::encode(Yii::t('app', 'Penalties {home}-{away}', ['home' => (int) $fixture->home_penalties, 'away' => (int) $fixture->away_penalties])) ?></div>
                                <?php endif; ?>
                                <div class="match-clock mb-2" id="match-clock">
                                    <span id="match-minute">0</span>'
                                </div>
                                <div id="match-phase" class="text-gold small fw-bold text-uppercase">
                                    <?= Yii::t('app', 'NOT STARTED') ?>
                                </div>
                            </div>
                            <div class="col-6 col-md-5 order-2 order-md-0 scoreboard-team-col scoreboard-away-col">
                                <div class="text-start">
                                    <div class="team-name-live text-white mb-1"><?= Html::encode($fixture->awayTeam->name) ?></div>
                                    <div class="mt-1 team-dept-stats">
                                        <?= FixtureViewHelper::renderStrengthBar('GK', (int)($awayStrength['dept']['GK'] ?? 0)) ?>
                                        <?= FixtureViewHelper::renderStrengthBar('DEF', (int)($awayStrength['dept']['DF'] ?? 0)) ?>
                                        <?= FixtureViewHelper::renderStrengthBar('MID', (int)($awayStrength['dept']['MF'] ?? 0)) ?>
                                        <?= FixtureViewHelper::renderStrengthBar('ATT', (int)($awayStrength['dept']['FW'] ?? 0)) ?>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- SIP-0064 Attack Indicator -->
                        <div class="ai-wrap">
                            <div class="ai-track">
                                <div class="ai-fill-home" id="ai-fill-home"></div>
                                <div class="ai-fill-away" id="ai-fill-away"></div>
                                <div class="ai-center"></div>
                                <div class="ai-dot" id="ai-dot"></div>
                            </div>
                        </div>
                        <div id="match-progress-bar" style="display:none"></div>
                        <?php if (!$state || $state->phase === 'not_started'): ?>
                            <div style="text-align:center;font-size:.7rem;color:var(--text-secondary);margin-top:.3rem;letter-spacing:.04em">
                                <i class="bi bi-clock me-1"></i><?= date('H:i', $fixture->match_date) ?>
                                <?php if ($fixture->match_date > time()): ?>
                                    — <?= Yii::t('app', 'in') ?> <?= max(0, (int)(($fixture->match_date - time()) / 60)) ?> <?= Yii::t('app', 'min') ?>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                    <div class="col-md-2 d-none d-md-flex justify-content-end">
                        <div class="scoreboard-side-crest">
                            <?= FixtureViewHelper::renderShieldSvg($awayColorLeft, $awayColorRight, $awayLetter, 96, 108, 'replayShield', 'away') ?>
                            <?= $strengthBadge((int) $awayStrength['overall'], $awayStrengthTitle) ?>
                        </div>
                    </div>
                </div>

            </div><!-- /scoreboard -->
        </div><!-- /col-md-9 -->
        <div class="col-md-3 d-none d-md-flex flex-column gap-3">
            <?= $this->render('_match_info_card', [
                'fixture' => $fixture,
                'weatherLabel' => $weatherLabel,
                'spectatorsLabel' => $spectatorsLabel,
                'showLiveDebugControls' => false,
                'rivalry' => $rivalry ?? null,
            ]) ?>
        </div>
    </div>



    <!-- Replay: the pitch shares the wide live layout with commentary beside it. -->
    <div class="replay-main-layout">
        <div class="replay-commentary-panel">
            <div class="gm-card replay-commentary-card">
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

        <div class="replay-pitch-region" id="tab-formazioni-panel">
            <div class="gm-card">
                <div class="replay-pitch-content">
                    <?= $this->render('_pitch_grid_combined', [
                        'kitPalette' => $kitPalette,
                        'cameraContext' => 'replay',
                        'weather' => $fixture->weather,
                        'heatedPitch' => \app\components\MatchWeather::teamHasHeatedPitch((int) $fixture->home_team_id),
                    ]) ?>
                </div>
            </div>
        </div>

        <div class="replay-stats-slot d-flex flex-column gap-3">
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
                <?= Html::a('<i class="bi bi-file-earmark-text me-1"></i>' . Yii::t('app', 'Go to report'), ['/fixture/view', 'id' => $fixture->id], ['class' => 'btn btn-outline-gold w-100', 'encode' => false]) ?>
            </div>
        </div>

        <div class="replay-events-slot" data-replay-reveal hidden>
            <?= $this->render('_match_events_card', [
                'eventsSheet' => $eventsSheet,
                'userSide'    => $userSide ?? null,
            ]) ?>
        </div>
    </div>

    <div class="d-md-none mt-3">
        <?= $this->render('_match_info_card', [
            'fixture' => $fixture,
            'weatherLabel' => $weatherLabel,
            'spectatorsLabel' => $spectatorsLabel,
            'showLiveDebugControls' => false,
            'rivalry' => $rivalry ?? null,
        ]) ?>
    </div>
</div>

<?php
$viewerSide = $userSide ?? null;
$formationsUrl = Url::to(['fixture/formations', 'fixtureId' => $fixture->id]);
?>
<script type="application/json" id="gm-replay-config" data-gm-global="GM_REPLAY_CONFIG"><?= Json::htmlEncode([
        'fixtureId' => (int)$fixture->id,
        'events' => $jsEvents,
        'formationsUrl' => $formationsUrl,
        'viewerSide' => $viewerSide,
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
