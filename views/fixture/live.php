<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Fixture $fixture */
/** @var app\models\MatchState|null $state */
/** @var app\models\Team|null $userTeam */
/** @var int|null $initialAvgFreshness */
/** @var bool $isAdmin */
/** @var app\models\MatchEvent[] $existingEvents */
/** @var int $lastEventId */
/** @var string|null $userSide 'home'|'away' for the viewer's team, null for spectators */
/** @var array $homeStrength  po/def/mid/att/ovr */
/** @var array $awayStrength  po/def/mid/att/ovr */

use yii\helpers\Html;
use yii\helpers\Url;
use yii\helpers\Json;
use app\assets\FixtureLiveAsset;
use app\components\CommentaryTemplateService;
use app\components\FixtureViewHelper;

$this->title = $fixture->homeTeam->name . ' vs ' . $fixture->awayTeam->name;
$this->params['breadcrumbs'][] = ['label' => Yii::t('app', 'Calendar'), 'url' => ['index']];
$this->params['breadcrumbs'][] = Yii::t('app', 'Live');
$isDevLiveUi = YII_ENV_DEV;
FixtureLiveAsset::register($this);

$this->registerJsFile('https://cdn.jsdelivr.net/npm/canvas-confetti@1.6.0/dist/confetti.browser.min.js');
?>

<?php
$kitPalette = \app\components\MatchKitService::palette($fixture, $state);
$homeColorLeft = $kitPalette['home']['crest_left'];
$homeColorRight = $kitPalette['home']['crest_right'];
$awayColorLeft = $kitPalette['away']['crest_left'];
$awayColorRight = $kitPalette['away']['crest_right'];
$homeLetter = mb_substr($fixture->homeTeam->name, 0, 1);
$awayLetter = mb_substr($fixture->awayTeam->name, 0, 1);
$initialWeather = null;
$initialFieldCondition = null;
$initialSpectators = null;
foreach ($existingEvents as $seedEvent) {
    if ($seedEvent->type !== 'pre_match' || !$seedEvent->detail) {
        continue;
    }
    $seedDetail = json_decode((string) $seedEvent->detail, true) ?: [];
    $initialWeather = isset($seedDetail['weather']) ? (string) $seedDetail['weather'] : null;
    $initialFieldCondition = isset($seedDetail['field_condition']) ? (string) $seedDetail['field_condition'] : null;
    $initialSpectators = isset($seedDetail['spectators']) ? (int) $seedDetail['spectators'] : null;
    break;
}
// SIP-0315: a stored weather code wins over the narrated text and is shown in the viewer's language.
$weatherFromCode = \app\components\MatchWeather::label($fixture->weather);
if ($weatherFromCode !== null) {
    $initialWeather = $weatherFromCode;
    $initialFieldCondition = \app\components\MatchWeather::pitchLabel($fixture->weather);
}
$weatherLabel = $initialWeather ?: Yii::t('app', 'Updating…');
$spectatorsLabel = $initialSpectators !== null ? number_format($initialSpectators, 0, ',', '.') : '—';
$weatherIcon = \app\components\MatchWeather::icon($fixture->weather);
$pitchLabel = \app\components\MatchWeather::pitchLabel($fixture->weather);

// SIP-0215 phase 6: the live StrengthProfile the match engine scores with, not a UI estimate.
$strengthRows = [
    Yii::t('app', 'Overall') => [(int) ($homeStrength['ovr'] ?? 0), (int) ($awayStrength['ovr'] ?? 0)],
    'GK' => [(int) ($homeStrength['po'] ?? 0), (int) ($awayStrength['po'] ?? 0)],
    'DEF' => [(int) ($homeStrength['def'] ?? 0), (int) ($awayStrength['def'] ?? 0)],
    'MID' => [(int) ($homeStrength['mid'] ?? 0), (int) ($awayStrength['mid'] ?? 0)],
    'ATT' => [(int) ($homeStrength['att'] ?? 0), (int) ($awayStrength['att'] ?? 0)],
];

// Timeline marks already played (live.js adds the next ones as they happen).
$markerClasses = ['goal' => 'is-goal', 'yellow_card' => 'is-yellow', 'red_card' => 'is-red', 'substitution' => 'is-sub', 'half_time' => 'is-break'];
$initialMarkers = [];
foreach ($existingEvents as $markEvent) {
    if (isset($markerClasses[$markEvent->type])) {
        $initialMarkers[] = [
            'class' => $markerClasses[$markEvent->type],
            'minute' => $markEvent->type === 'half_time' ? 45 : (int) $markEvent->minute,
            'id' => (int) $markEvent->id,
        ];
    }
}
$liveMinute = $state ? (int) $state->current_minute : 0;
$trackMinutes = $liveMinute > 90 || ($state && str_starts_with((string) $state->phase, 'extra_time')) ? 120 : 90;

$homeName = (string) $fixture->homeTeam->name;
$awayName = (string) $fixture->awayTeam->name;
$isManager = !$isAdmin && $userTeam !== null && in_array($userSide, ['home', 'away'], true);
$isFinishedPhase = $state && strtolower((string) $state->phase) === \app\models\MatchState::PHASE_FINISHED;
$eventIcon = static function (string $type): string {
    if ($type === 'yellow_card' || $type === 'red_card') {
        return '<span class="gm-ev-card gm-ev-card-' . ($type === 'red_card' ? 'red' : 'yellow') . '" aria-hidden="true"></span>';
    }
    $classes = [
        'pre_match' => 'bi-info-circle', 'goal' => 'bi-record-circle-fill gm-ev-goal', 'gk_save' => 'bi-shield-check',
        'near_miss' => 'bi-wind', 'substitution' => 'bi-arrow-left-right gm-ev-sub', 'tactic_change' => 'bi-clipboard',
        'half_time' => 'bi-pause-circle', 'half_time_analysis' => 'bi-bar-chart', 'full_time' => 'bi-flag-fill',
        'full_time_analysis' => 'bi-clipboard-data', 'kickoff' => 'bi-play-circle', 'goal_restart' => 'bi-play-circle',
        'second_half_start' => 'bi-play-circle', 'injury' => 'bi-bandaid', 'corner' => 'bi-flag', 'freekick' => 'bi-bullseye',
    ];
    return '<i class="bi ' . ($classes[$type] ?? 'bi-dot') . ' gm-ev-icon" aria-hidden="true"></i>';
};

if ($isManager) {
    $liveFormationId = null;
    $isPreKickoff = !$state || (string) $state->phase === \app\models\MatchState::PHASE_NOT_STARTED;
    if (!$isPreKickoff) {
        $liveFormationId = (int) ($userSide === 'home' ? ($state->home_formation_id ?? 0) : ($state->away_formation_id ?? 0));
    }
    $myFormation = $liveFormationId > 0
        ? \app\models\Formation::findOne($liveFormationId)
        : \app\models\Formation::findOne(['team_id' => $userTeam->id, 'is_active' => 1]);
    $startersCount = $myFormation
        ? \app\models\FormationSlot::find()->where(['formation_id' => $myFormation->id])->count()
        : 0;
    $trainedTacticMap = [
        'pressing' => Yii::t('app', 'Pressing'),
        'contropiede' => Yii::t('app', 'Counter-attack'),
        'possesso' => Yii::t('app', 'Ball Possession'),
        'palla_bassa' => Yii::t('app', 'Low Ball'),
        'lancio_lungo' => Yii::t('app', 'Long Ball'),
        'catenaccio' => Yii::t('app', 'Catenaccio'),
        'fuorigioco' => Yii::t('app', 'Offside Trap'),
    ];
    $validTactics = \app\components\FormationAutoHelper::tacticOptions();
    $initialStyle = $myFormation && in_array((string) $myFormation->tactic, $validTactics, true)
        ? (string) $myFormation->tactic : 'balanced';
    $initialMarking = $myFormation && in_array((string) $myFormation->marking, ['zone', 'man'], true)
        ? (string) $myFormation->marking : 'zone';
    $initialOffside = $myFormation ? (((int) ($myFormation->offside_trap ?? 1)) > 0 ? 1 : 0) : 1;
    $initialFocus = (string) ($myFormation->trained_tactic ?? '');
    if ($initialFocus === '' || !array_key_exists($initialFocus, $trainedTacticMap)) {
        $initialFocus = (string) array_key_first($trainedTacticMap);
    }
    $effortField = ($userSide === 'home') ? 'home_effort_level' : 'away_effort_level';
    $effortFromFormation = $myFormation ? (int) ($myFormation->effort_level ?? 50) : 50;
    $initialEffort = (!$isPreKickoff && isset($state->$effortField)) ? (int) $state->$effortField : $effortFromFormation;
}
$panelTabs = $isManager
    ? ['tactics' => Yii::t('app', 'Tactic'), 'stats' => Yii::t('app', 'Statistics'), 'match' => Yii::t('app', 'Match')]
    : ['stats' => Yii::t('app', 'Statistics'), 'match' => Yii::t('app', 'Match')];
$firstTab = (string) array_key_first($panelTabs);
?>

<div class="fixture-live gm-replay-shell gm-live-shell<?= $isManager ? ' is-manager' : ' is-spectator' ?>" id="live-shell">

    <header class="gm-replay-band">
        <div class="gm-replay-clock">
            <div class="match-clock" id="match-clock">
                <span id="match-minute"><?= $state ? (int) $state->current_minute . ((int) $state->added_minute > 0 ? '+' . (int) $state->added_minute : '') : 0 ?></span>'
            </div>
            <div id="match-phase" class="gm-replay-phase">
                <?= $state ? Html::encode(strtoupper(str_replace('_', ' ', (string) $state->phase))) : Yii::t('app', 'WAITING') ?>
            </div>
        </div>

        <div class="gm-replay-score">
            <div class="gm-replay-team gm-replay-team-home<?= $userSide === 'home' ? ' is-viewer' : '' ?>">
                <?= FixtureViewHelper::renderShieldSvg($homeColorLeft, $homeColorRight, $homeLetter, 26, 29, 'liveShield', 'home') ?>
                <span class="gm-replay-team-name"><?= Html::encode($homeName) ?></span>
            </div>
            <div class="gm-replay-scoreline">
                <div class="score-display" id="score-text">
                    <span id="home-score"><?= $state ? (int) $state->home_score : 0 ?></span>:<span id="away-score"><?= $state ? (int) $state->away_score : 0 ?></span>
                </div>
                <?php $showPenaltyScore = $fixture->home_penalties !== null && $fixture->away_penalties !== null; ?>
                <div id="penalty-score-wrap" class="gm-replay-penalties<?= $showPenaltyScore ? '' : ' d-none' ?>">
                    <?= Yii::t('app', 'Penalties') ?>
                    <strong><span id="home-penalties"><?= (int) ($fixture->home_penalties ?? 0) ?></span>:<span id="away-penalties"><?= (int) ($fixture->away_penalties ?? 0) ?></span></strong>
                </div>
            </div>
            <div class="gm-replay-team gm-replay-team-away<?= $userSide === 'away' ? ' is-viewer' : '' ?>">
                <span class="gm-replay-team-name"><?= Html::encode($awayName) ?></span>
                <?= FixtureViewHelper::renderShieldSvg($awayColorLeft, $awayColorRight, $awayLetter, 26, 29, 'liveShield', 'away') ?>
            </div>
        </div>

        <div class="gm-replay-meta">
            <?php if ($weatherFromCode !== null): ?>
                <span class="gm-replay-chip" title="<?= Html::encode((string) $pitchLabel) ?>"><?php if ($weatherIcon !== null): ?><i class="bi <?= Html::encode($weatherIcon) ?>" aria-hidden="true"></i><?php endif; ?><?= Html::encode($weatherFromCode) ?></span>
            <?php endif; ?>
            <?= Html::a('<i class="bi bi-file-earmark-text" aria-hidden="true"></i>' . Yii::t('app', 'Match report'), [$fixture->competition->type === \app\models\Competition::TYPE_YOUTH ? '/fixture/view' : '/fixture/replay', 'id' => $fixture->id], [
                'id' => 'match-report-cta',
                'class' => 'gm-replay-chip gm-live-report-link',
                'style' => 'display:' . ($isFinishedPhase ? 'block' : 'none'),
                'encode' => false,
            ]) ?>
            <button type="button" class="gm-replay-icon-btn gm-replay-panel-toggle" id="live-panel-toggle"
                    aria-controls="live-panel" aria-expanded="true"
                    data-label-close="<?= Html::encode(Yii::t('app', 'Collapse panel')) ?>"
                    data-label-open="<?= Html::encode(Yii::t('app', 'Expand panel')) ?>"
                    aria-label="<?= Html::encode(Yii::t('app', 'Collapse panel')) ?>" title="<?= Html::encode(Yii::t('app', 'Collapse panel')) ?>">
                <i class="bi bi-layout-sidebar-inset-reverse" aria-hidden="true"></i>
            </button>
        </div>
    </header>

    <section class="gm-replay-stage" id="tab-formazioni-panel">
        <?= $this->render('_pitch_grid_combined', [
            'kitPalette' => $kitPalette,
            'cameraContext' => 'live',
            'weather' => $fixture->weather,
            'heatedPitch' => \app\components\MatchWeather::teamHasHeatedPitch((int) $fixture->home_team_id),
        ]) ?>
        <div class="gm-replay-timeline gm-live-timeline">
            <div class="gm-replay-track-wrap">
                <div class="gm-replay-track">
                    <div class="gm-replay-fill" id="match-progress-bar" style="width:<?= min(100, round($liveMinute / $trackMinutes * 100, 2)) ?>%"></div>
                </div>
                <ol class="gm-replay-markers" id="live-markers" data-duration="<?= $trackMinutes ?>" aria-label="<?= Html::encode(Yii::t('app', 'Match timeline')) ?>">
                    <?php foreach ($initialMarkers as $marker): ?>
                        <li class="gm-replay-marker <?= $marker['class'] ?>" data-minute="<?= $marker['minute'] ?>" data-event-id="<?= $marker['id'] ?>" style="left:<?= min(100, round($marker['minute'] / $trackMinutes * 100, 2)) ?>%"></li>
                    <?php endforeach; ?>
                </ol>
            </div>
        </div>
    </section>

    <section class="gm-replay-ticker" id="tab-cronaca-panel" aria-label="<?= Html::encode(Yii::t('app', 'Commentary')) ?>">
        <div class="event-log" id="event-log" aria-live="polite">
            <?php if (empty($existingEvents)): ?>
                <div class="gm-replay-empty" id="no-events-msg">
                    <i class="bi bi-broadcast" aria-hidden="true"></i>
                    <?= (!$state || $state->current_minute === 0) ? Yii::t('app', 'Awaiting pre-match commentary...') : Yii::t('app', 'Awaiting events from the pitch...') ?>
                </div>
            <?php else: ?>
                <?php foreach ($existingEvents as $ev): ?>
                    <?= $this->render('_live_event_item', [
                        'ev' => $ev,
                        'fixture' => $fixture,
                        'homeSide' => $userSide,
                        'eventIcon' => $eventIcon,
                    ]) ?>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
        <button type="button" class="gm-replay-ticker-toggle" id="live-ticker-toggle"
                aria-controls="event-log" aria-expanded="false"
                data-label-more="<?= Html::encode(Yii::t('app', 'Full history')) ?>"
                data-label-less="<?= Html::encode(Yii::t('app', 'Show less')) ?>">
            <span><?= Yii::t('app', 'Full history') ?></span><i class="bi bi-chevron-down" aria-hidden="true"></i>
        </button>
    </section>

    <?php if ($isManager): ?>
    <section class="gm-replay-lineup gm-live-lineup" id="live-bench" aria-labelledby="live-lineup-title">
        <div class="gm-replay-lineup-head">
            <h2 class="gm-replay-label" id="live-lineup-title"><?= Yii::t('app', 'On the pitch') ?></h2>
            <span class="gm-live-subs-count"><?= Yii::t('app', 'Substitutions') ?> <strong id="subs-counter">0/5</strong></span>
        </div>
        <ol class="gm-replay-lineup-row gm-live-lineup-row" id="starters-list" aria-labelledby="live-lineup-title">
            <li class="gm-replay-lineup-empty"><?= Yii::t('app', 'Loading...') ?></li>
        </ol>
        <h3 class="gm-replay-label gm-live-bench-title" id="live-bench-title"><?= Yii::t('app', 'Bench') ?></h3>
        <ol class="gm-replay-lineup-row gm-live-lineup-row" id="bench-list" aria-labelledby="live-bench-title"></ol>

        <div class="gm-live-sub-strip" id="sub-strip" hidden>
            <div class="gm-live-sub-draft">
                <div id="sub-selection-info" class="gm-live-sub-hint" aria-live="polite"></div>
                <ol id="sub-pairs" class="gm-live-sub-pairs" aria-live="polite"></ol>
                <ol id="sub-pending-pairs" class="gm-live-sub-pairs is-pending"></ol>
            </div>
            <div class="gm-live-sub-actions">
                <button type="button" id="sub-cancel-btn" class="btn btn-outline-secondary btn-sm"><?= Yii::t('app', 'Cancel') ?></button>
                <button type="button" id="sub-confirm-btn" class="btn btn-gold btn-sm fw-bold" disabled><?= Yii::t('app', 'Confirm substitution') ?></button>
            </div>
        </div>
        <div id="sub-message" class="gm-live-sub-message" role="status" aria-live="polite"></div>
    </section>
    <?php endif; ?>

    <aside class="gm-replay-panel" id="live-panel">
        <div class="gm-replay-tabs" role="tablist">
            <?php foreach ($panelTabs as $tabKey => $tabLabel): ?>
                <button type="button" role="tab" id="live-tab-<?= $tabKey ?>" aria-controls="live-view-<?= $tabKey ?>"
                        aria-selected="<?= $tabKey === $firstTab ? 'true' : 'false' ?>"<?= $tabKey === $firstTab ? '' : ' tabindex="-1"' ?>><?= Html::encode($tabLabel) ?></button>
            <?php endforeach; ?>
        </div>
        <div class="gm-replay-panel-body">
            <?php if ($isManager): ?>
            <div role="tabpanel" id="live-view-tactics" aria-labelledby="live-tab-tactics" tabindex="0" class="gm-live-tactics">
                <div class="gm-live-field">
                    <div class="gm-live-field-head">
                        <span class="gm-live-field-label"><?= Yii::t('app', 'Active lineup') ?></span>
                        <span class="gm-live-field-value"><?= (int) $startersCount ?>/11</span>
                    </div>
                    <div id="live-freshness-wrap" class="d-none">
                        <div class="gm-live-field-head">
                            <span class="gm-live-field-label"><?= Yii::t('app', 'Avg freshness') ?></span>
                            <span id="live-freshness-pct" class="gm-live-field-value">—</span>
                        </div>
                        <div class="gm-live-meter"><div id="live-freshness-bar"></div></div>
                    </div>
                </div>

                <div class="gm-live-field">
                    <label class="gm-live-field-label" for="live-style-slider"><?= Yii::t('app', 'Match style') ?></label>
                    <div class="gm-live-stepper">
                        <button type="button" class="gm-replay-icon-btn" id="live-style-down" data-step-target="live-style-slider" data-step="-1"
                                aria-label="<?= Html::encode(Yii::t('app', 'More defensive')) ?>" title="<?= Html::encode(Yii::t('app', 'More defensive')) ?>"><i class="bi bi-dash-lg" aria-hidden="true"></i></button>
                        <output id="live-style-label" for="live-style-slider" class="gm-live-stepper-value"></output>
                        <button type="button" class="gm-replay-icon-btn" id="live-style-up" data-step-target="live-style-slider" data-step="1"
                                aria-label="<?= Html::encode(Yii::t('app', 'More offensive')) ?>" title="<?= Html::encode(Yii::t('app', 'More offensive')) ?>"><i class="bi bi-plus-lg" aria-hidden="true"></i></button>
                    </div>
                    <input type="range" id="live-style-slider" class="visually-hidden" min="0" max="6" step="1" tabindex="-1">
                </div>

                <div class="gm-live-field">
                    <label class="gm-live-field-label" for="live-effort-slider"><?= Yii::t('app', 'Effort') ?></label>
                    <div class="gm-live-stepper">
                        <button type="button" class="gm-replay-icon-btn" id="live-effort-down" data-step-target="live-effort-slider" data-step="-25"
                                aria-label="<?= Html::encode(Yii::t('app', 'Lower effort')) ?>" title="<?= Html::encode(Yii::t('app', 'Lower effort')) ?>"><i class="bi bi-dash-lg" aria-hidden="true"></i></button>
                        <output id="live-effort-label" for="live-effort-slider" class="gm-live-stepper-value"><?= (int) $initialEffort ?>%</output>
                        <button type="button" class="gm-replay-icon-btn" id="live-effort-up" data-step-target="live-effort-slider" data-step="25"
                                aria-label="<?= Html::encode(Yii::t('app', 'Raise effort')) ?>" title="<?= Html::encode(Yii::t('app', 'Raise effort')) ?>"><i class="bi bi-plus-lg" aria-hidden="true"></i></button>
                    </div>
                    <input type="range" id="live-effort-slider" class="visually-hidden" min="0" max="100" step="25" value="<?= (int) $initialEffort ?>" tabindex="-1">
                </div>

                <div class="gm-live-field">
                    <span class="gm-live-field-label" id="live-marking-label"><?= Yii::t('app', 'Marking') ?></span>
                    <div class="gm-live-pills" role="group" aria-labelledby="live-marking-label">
                        <button id="btn-mark-zone" type="button" class="gm-live-pill" data-marking="zone"><?= Yii::t('app', 'Zone') ?></button>
                        <button id="btn-mark-man" type="button" class="gm-live-pill" data-marking="man"><?= Yii::t('app', 'Man') ?></button>
                    </div>
                </div>

                <div class="gm-live-field">
                    <span class="gm-live-field-label" id="live-offside-label"><?= Yii::t('app', 'Offside trap') ?></span>
                    <div class="gm-live-pills" role="group" aria-labelledby="live-offside-label">
                        <button id="btn-offside-yes" type="button" class="gm-live-pill" data-offside="1"><?= Yii::t('app', 'Yes') ?></button>
                        <button id="btn-offside-no" type="button" class="gm-live-pill" data-offside="0"><?= Yii::t('app', 'No') ?></button>
                    </div>
                </div>

                <div class="gm-live-field">
                    <div class="gm-live-field-head">
                        <span class="gm-live-field-label"><?= Yii::t('app', 'Trained tactic') ?></span>
                        <span id="live-badge-focus-value" class="gm-live-field-value"><?= Html::encode($trainedTacticMap[$initialFocus]) ?></span>
                    </div>
                </div>

                <div id="live-action-status" class="gm-live-action-status" role="status" aria-live="polite" style="display:none"></div>
            </div>
            <?php endif; ?>

            <div role="tabpanel" id="live-view-stats" aria-labelledby="live-tab-stats" tabindex="0"<?= $firstTab === 'stats' ? '' : ' hidden' ?>>
                <table class="gm-replay-stats">
                    <thead>
                        <tr>
                            <th scope="col"><span class="visually-hidden"><?= Yii::t('app', 'Statistics') ?></span></th>
                            <th scope="col"><?= Html::encode($homeName) ?></th>
                            <th scope="col"><?= Html::encode($awayName) ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <th scope="row"><?= Yii::t('app', 'Possession') ?></th>
                            <td><span id="ai-poss-home">50%</span></td>
                            <td><span id="ai-poss-away">50%</span></td>
                        </tr>
                    </tbody>
                    <tbody>
                        <tr>
                            <th scope="colgroup" colspan="3" class="gm-replay-stats-group" title="<?= Html::encode(Yii::t('app', 'Effective strength (live) — match engine value')) ?>"><?= Yii::t('app', 'Team strength') ?></th>
                        </tr>
                        <?php foreach ($strengthRows as $label => [$homeValue, $awayValue]): ?>
                            <tr>
                                <th scope="row"><?= Html::encode($label) ?></th>
                                <td><?= $homeValue ?></td>
                                <td><?= $awayValue ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <?php if (!$isManager && !$isAdmin): ?>
                    <p class="gm-live-spectator"><i class="bi bi-eye" aria-hidden="true"></i><?= Yii::t('app', 'You are watching as a spectator.') ?></p>
                <?php endif; ?>
            </div>

            <div role="tabpanel" id="live-view-match" aria-labelledby="live-tab-match" tabindex="0" hidden>
                <?= $this->render('_match_info_card', [
                    'fixture' => $fixture,
                    'weatherLabel' => $weatherLabel,
                    'weatherFixed' => $weatherFromCode !== null,
                    'spectatorsLabel' => $spectatorsLabel,
                    'showLiveDebugControls' => $isDevLiveUi,
                    'rivalry' => $rivalry ?? null,
                    'bare' => true,
                ]) ?>
                <?= $this->render('_match_events_card', ['eventsSheet' => [], 'userSide' => $userSide, 'bare' => true]) ?>
                <?php if ($isAdmin): ?>
                    <div class="gm-live-admin">
                        <h3 class="gm-replay-label"><?= Yii::t('app', 'Admin Panel') ?></h3>
                        <p class="text-muted-gm small mb-2">
                            <?= Yii::t('app', 'Simulate this match instantly via the PHP engine.') ?>
                            <?= Yii::t('app', 'The result will be available in') ?> <a href="<?= Url::to(['/fixture/view', 'id' => $fixture->id]) ?>" class="text-gold"><?= Yii::t('app', 'Report') ?></a>.
                        </p>
                        <form id="admin-simulate-form" method="post" action="<?= Url::to(['/admin/simulate-fixture']) ?>">
                            <input type="hidden" name="<?= Html::encode(Yii::$app->request->csrfParam) ?>" value="<?= Html::encode(Yii::$app->request->getCsrfToken()) ?>">
                            <input type="hidden" name="fixture_id" value="<?= (int) $fixture->id ?>">
                            <button type="submit" class="btn btn-gold w-100 fw-bold">
                                <i class="bi bi-play-fill me-1" aria-hidden="true"></i><?= Yii::t('app', 'Simulate now') ?>
                            </button>
                        </form>
                        <div class="gm-live-admin-console">
                            <?= Yii::t('app', 'or via console:') ?>
                            <code>./yii game/simulate-fixture <?= (int) $fixture->id ?></code>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </aside>
</div>

<?php
$pollUrl     = '/fixture/get-events?fixtureId=' . (int)$fixture->id;
$updatesUrl  = '/fixture/get-event-updates?fixtureId=' . (int)$fixture->id;
$streamUrl   = Json::htmlEncode('/stream/' . (int)$fixture->id);
$tacticUrl   = Url::to(['live-action/tactic',        'fixtureId' => $fixture->id]);
$scorersUrl     = Url::to(['fixture/get-scorers',   'fixtureId' => $fixture->id]);
$formationsUrl  = Url::to(['fixture/formations',    'fixtureId' => $fixture->id]);
$rosterUrl   = Url::to(['live-action/roster',        'fixtureId' => $fixture->id]);
$subUrl      = Url::to(['live-action/substitution',  'fixtureId' => $fixture->id]);
$effortUrl   = Url::to(['live-action/effort',        'fixtureId' => $fixture->id]);
$csrfToken   = Yii::$app->request->getCsrfToken();
$csrfParam   = Yii::$app->request->csrfParam;
$isFinished  = $state && strtolower($state->phase) === \app\models\MatchState::PHASE_FINISHED ? 'true' : 'false';
$initialMinute = $state ? $state->current_minute : 0;
$fixtureStatus = (int)$fixture->status;
$jsIsDevLiveUi = $isDevLiveUi ? 'true' : 'false';
$jsUserSide   = Json::htmlEncode($userSide);
$homeTeamName = Json::htmlEncode($fixture->homeTeam->name);
$awayTeamName = Json::htmlEncode($fixture->awayTeam->name);
$jsInitialStyle = Json::htmlEncode($initialStyle ?? 'balanced');
$jsInitialMarking = Json::htmlEncode($initialMarking ?? 'zone');
$jsInitialOffside = (int) ($initialOffside ?? 1);
$jsInitialFocus = Json::htmlEncode($initialFocus ?? 'pressing');
$jsTrainedLabels = Json::htmlEncode($trainedTacticMap ?? [
    'pressing' => 'Pressing',
    'contropiede' => 'Contropiede',
    'possesso' => 'Possesso',
    'palla_bassa' => 'Palla bassa',
    'lancio_lungo' => 'Lancio lungo',
    'catenaccio' => 'Catenaccio',
    'fuorigioco' => 'Fuorigioco',
]);
$jsSuspenseEnabled = CommentaryTemplateService::suspenseEnabled() ? 'true' : 'false';
$jsSuspenseDelayMs = CommentaryTemplateService::suspenseDelayMs();
$jsCommentaryStreamEnabled = CommentaryTemplateService::commentaryStreamEnabled() ? 'true' : 'false';
?>
<script type="application/json" id="gm-live-config" data-gm-global="GM_LIVE_CONFIG"><?= Json::htmlEncode([
    'pollUrl' => $pollUrl,
    'updatesUrl' => $updatesUrl,
    'fixtureId' => (int)$fixture->id,
    'streamUrl' => '/stream/' . (int)$fixture->id,
    'scorersUrl' => $scorersUrl,
    'formationsUrl' => $formationsUrl,
    'userSide' => $userSide,
    'initialAvgFreshness' => $initialAvgFreshness ?? null,
    'homeName' => $fixture->homeTeam->name,
    'awayName' => $fixture->awayTeam->name,
    'locale' => Yii::$app->language,
    'initialStyle' => $initialStyle ?? 'balanced',
    'initialMarking' => $initialMarking ?? 'zone',
    'initialOffside' => (int)($initialOffside ?? 1),
    'initialFocus' => $initialFocus ?? '',
    'trainedLabels' => $trainedTacticMap ?? [],
    'labels' => [
        'stylePrefix' => Yii::t('app', 'Style'),
        'markingPrefix' => Yii::t('app', 'Marking'),
        'offsidePrefix' => Yii::t('app', 'Offside trap'),
        'tacticPrefix' => Yii::t('app', 'Tactic'),
        'ultra_defensive' => Yii::t('app', 'Ultra Defensive'),
        'very_defensive'  => Yii::t('app', 'Very Defensive'),
        'defensive'       => Yii::t('app', 'Defensive'),
        'balanced'        => Yii::t('app', 'Balanced'),
        'offensive'       => Yii::t('app', 'Offensive'),
        'very_offensive'  => Yii::t('app', 'Very Offensive'),
        'ultra_offensive' => Yii::t('app', 'Ultra Offensive'),
        'manMarking' => Yii::t('app', 'Man marking'),
        'zonalMarking' => Yii::t('app', 'Zonal marking'),
        'manMarkingShort' => Yii::t('app', 'Man'),
        'zonalMarkingShort' => Yii::t('app', 'Zone'),
        'yes' => Yii::t('app', 'Yes'),
        'no' => Yii::t('app', 'No'),
        'na' => Yii::t('app', 'N/A'),
        'livePrefix' => Yii::t('app', 'LIVE'),
        'debugOn' => Yii::t('app', 'DBG ON'),
        'debugOff' => Yii::t('app', 'DBG OFF'),
        'phaseNotStarted' => Yii::t('app', 'WAITING'),
        'phaseFirstHalf' => Yii::t('app', 'FIRST HALF'),
        'phaseHalfTime' => Yii::t('app', 'HALF TIME'),
        'phaseSecondHalf' => Yii::t('app', 'SECOND HALF'),
        'phaseExtraTime' => Yii::t('app', 'EXTRA TIME'),
        'phaseShootout' => Yii::t('app', 'PENALTY SHOOTOUT'),
        'phaseFinished' => Yii::t('app', 'FULL TIME'),
        'pre' => Yii::t('app', 'PRE'),
        'preMatch' => Yii::t('app', 'Pre-match'),
        'preMatchDefault' => Yii::t('app', 'The players enter the pitch to the roar of the crowd.'),
        'firstHalfAnalysis' => Yii::t('app', 'First-half analysis'),
        'summaryLoading' => Yii::t('app', 'Summary being prepared...'),
        'matchSummary' => Yii::t('app', 'Match summary'),
        'finalAnalysisLoading' => Yii::t('app', 'Final analysis being prepared...'),
        'fallbackMidfieldDuel' => Yii::t('app', 'A tactical midfield phase: both teams seek an opening without losing their shape.'),
        'fallbackAttackAttempt' => Yii::t('app', 'The team raises the tempo and builds a new attacking move.'),
        'fallbackCounterAttack' => Yii::t('app', 'A quick transition forces the defence back, but the move is stopped before the shot.'),
        'fallbackPossessionControl' => Yii::t('app', 'Patient possession as the team moves the ball and waits for the right moment.'),
        'fallbackLongShot' => Yii::t('app', 'A sudden attempt from distance, but it does not produce a decisive outcome.'),
        'talentReflex' => Yii::t('app', 'Reflexes'),
        'talentFinishing' => Yii::t('app', 'Finishing'),
        'talentComposure' => Yii::t('app', 'Composure'),
        'talentHeading' => Yii::t('app', 'Heading'),
        'talentDribbling' => Yii::t('app', 'Dribbling'),
        'talentMarking' => Yii::t('app', 'Marking'),
        'talentSpeed' => Yii::t('app', 'Speed'),
        'talentVision' => Yii::t('app', 'Vision'),
        'talentCreativity' => Yii::t('app', 'Creativity'),
        'talentSetPiece' => Yii::t('app', 'Set Pieces'),
        'noEvents' => Yii::t('app', 'No events'),
        'goalTitle' => Yii::t('app', 'GOAL!'),
        'goalSubtitle' => Yii::t('app', 'Goal! The match comes alive!'),
        'penaltyScored' => Yii::t('app', 'PENALTY SCORED'),
        'updatingLiveSetup' => Yii::t('app', 'Updating live setup...'),
        'sent' => Yii::t('app', 'Sent!'),
        'error' => Yii::t('app', 'Error'),
        'commandError' => Yii::t('app', 'The command could not be sent.'),
        'effortZeroConfirm' => Yii::t('app', 'At 0% effort the team will be almost stationary. Continue?'),
        'simulating' => Yii::t('app', 'Simulating...'),
        'freshnessShort' => Yii::t('app', 'Fresh.'),
        'conditionShort' => Yii::t('app', 'Cond.'),
        'conditionLabel' => Yii::t('app', 'Condition'),
        'formShort' => Yii::t('app', 'Form'),
        'injured' => Yii::t('app', 'Injured'),
        'yellowCard' => Yii::t('app', 'Yellow card'),
        'redCard' => Yii::t('app', 'Red card'),
        'loading' => Yii::t('app', 'Loading...'),
        'selectSubPlayers' => Yii::t('app', 'Select the player coming off (left) and the player coming on (right)'),
        'substitutionsCount' => Yii::t('app', 'Substitutions: {used}/5'),
        'halfTimeSubNotice' => Yii::t('app', 'Half time: substitutions will be made at the start of the second half'),
        'noStarters' => Yii::t('app', 'No starters found'),
        'noAvailablePlayers' => Yii::t('app', 'No players available'),
        'substitutionsExhausted' => Yii::t('app', 'No substitutions left'),
        'rosterLoadError' => Yii::t('app', 'Could not load the squad.'),
        'selectIncoming' => Yii::t('app', 'Now select the player coming on'),
        'selectOutgoing' => Yii::t('app', 'Now select the player coming off'),
        'sending' => Yii::t('app', 'Sending...'),
        'substitutionScheduled' => Yii::t('app', 'Substitution scheduled!'),
        'confirmSubstitution' => Yii::t('app', 'Confirm substitution'),
        'confirmSubstitutions' => Yii::t('app', 'Confirm substitutions ({count})'),
        'substitutionsStatus' => Yii::t('app', 'Used {used}/{max} - Queued {pending} - Prepared {prepared}'),
        'removeSubPair' => Yii::t('app', 'Remove substitution: {out} / {in}'),
        'queuedSubs' => Yii::t('app', 'Queued substitutions'),
        'substitutionRetry' => Yii::t('app', 'Request status unknown. Retry with the same selection.'),
        'substitutionCancelled' => Yii::t('app', 'Substitution cancelled: a selected player is no longer available.'),
    ],
    'transportLabels' => [
        'SSE' => Yii::t('app', 'SSE'),
        'CONNECTING' => Yii::t('app', 'CONNECTING'),
        'WAIT' => Yii::t('app', 'WAITING'),
        'POLL' => Yii::t('app', 'POLLING'),
        'HALF_TIME' => Yii::t('app', 'HALF TIME'),
        'RETRY' => Yii::t('app', 'RETRY'),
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
        'injury' => Yii::t('app', 'INJURY'),
        'corner' => Yii::t('app', 'CORNER'),
        'freekick' => Yii::t('app', 'FREE KICK'),
        'penalty_awarded' => Yii::t('app', 'PENALTY'),
        'penalty_miss' => Yii::t('app', 'PENALTY MISSED'),
        'setpiece_setup' => Yii::t('app', 'SETUP'),
        'midfield_duel' => Yii::t('app', 'MIDFIELD DUEL'),
        'attack_attempt' => Yii::t('app', 'ATTACK'),
        'counter_attack' => Yii::t('app', 'COUNTER-ATTACK'),
        'possession_control' => Yii::t('app', 'POSSESSION'),
        'long_shot' => Yii::t('app', 'LONG SHOT'),
        'woodwork' => Yii::t('app', 'WOODWORK'),
        'post' => Yii::t('app', 'POST'),
        'crossbar' => Yii::t('app', 'CROSSBAR'),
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
    'fixtureStatus' => (int)$fixtureStatus,
    'suspenseEnabled' => CommentaryTemplateService::suspenseEnabled(),
    'commentaryStreamEnabled' => CommentaryTemplateService::commentaryStreamEnabled(),
    'suspenseDelayMs' => CommentaryTemplateService::suspenseDelayMs(),
    'lastEventId' => (int)$lastEventId,
    'isFinished' => (bool)($state && strtolower($state->phase) === \app\models\MatchState::PHASE_FINISHED),
    'initialMinute' => (int)$initialMinute,
    'initialAddedMinute' => (int) ($state->added_minute ?? 0),
    'initialPhase' => $state ? (string) $state->phase : 'not_started',
    'isDevLiveUi' => (bool)$isDevLiveUi,
    'tacticUrl' => $tacticUrl,
    'rosterUrl' => $rosterUrl,
    'subUrl' => $subUrl,
    'effortUrl' => $effortUrl,
    'csrfParam' => $csrfParam,
    'csrfToken' => $csrfToken,
]) ?></script>
