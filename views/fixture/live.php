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
$fieldLabel = $initialFieldCondition ?: Yii::t('app', 'Updating…');
$spectatorsLabel = $initialSpectators !== null ? number_format($initialSpectators, 0, ',', '.') : '—';
// SIP-0215 phase 6: this is the live StrengthProfile the match engine scores with,
// not a separate UI estimate — say so on hover.
$strengthBadge = static fn(int $value): string => Html::tag('span', (string) $value, [
    'class' => 'scoreboard-strength-badge',
    'title' => Yii::t('app', 'Effective strength (live) — match engine value'),
]);

?>

<div class="fixture-live">

    <!-- ── Row 1: scoreboard + info ───────────────────────── -->
    <div class="row g-3 mb-3 align-items-stretch">

        <!-- Scoreboard col-9 -->
        <div class="col-md-9">
            <div class="scoreboard text-center animate__animated animate__fadeInDown" style="margin-bottom:0">
                <div class="scoreboard-mobile-crests">
                    <div class="scoreboard-side-crest">
                        <?= FixtureViewHelper::renderShieldSvg($homeColorLeft, $homeColorRight, $homeLetter, 58, 64, 'liveShield', 'home') ?>
                        <?= $strengthBadge((int) ($homeStrength['ovr'] ?? 0)) ?>
                    </div>
                    <div class="scoreboard-side-crest">
                        <?= FixtureViewHelper::renderShieldSvg($awayColorLeft, $awayColorRight, $awayLetter, 58, 64, 'liveShield', 'away') ?>
                        <?= $strengthBadge((int) ($awayStrength['ovr'] ?? 0)) ?>
                    </div>
                </div>
                <div class="row align-items-center gx-3">
                    <div class="col-md-2 d-none d-md-flex justify-content-start">
                        <div class="scoreboard-side-crest">
                            <?= FixtureViewHelper::renderShieldSvg($homeColorLeft, $homeColorRight, $homeLetter, 96, 108, 'liveShield', 'home') ?>
                            <?= $strengthBadge((int) ($homeStrength['ovr'] ?? 0)) ?>
                        </div>
                    </div>
                    <div class="col-12 col-md-8">
                        <div class="row align-items-center">
                            <div class="col-6 col-md-5 order-1 order-md-0 scoreboard-team-col scoreboard-home-col">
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
                                    <span id="home-score"><?= $state ? $state->home_score : 0 ?></span>:<span id="away-score"><?= $state ? $state->away_score : 0 ?></span>
                                </div>
                                <?php $showPenaltyScore = $fixture->home_penalties !== null && $fixture->away_penalties !== null; ?>
                                <div id="penalty-score-wrap" class="penalty-score-live<?= $showPenaltyScore ? '' : ' d-none' ?>">
                                    <span><?= Yii::t('app', 'Penalties') ?></span>
                                    <strong><span id="home-penalties"><?= (int) ($fixture->home_penalties ?? 0) ?></span>:<span id="away-penalties"><?= (int) ($fixture->away_penalties ?? 0) ?></span></strong>
                                </div>
                                <div class="match-clock mb-2" id="match-clock">
                                    <span id="match-minute"><?= $state ? (int) $state->current_minute . ((int) $state->added_minute > 0 ? '+' . (int) $state->added_minute : '') : 0 ?></span>'
                                </div>
                                <div id="match-phase" class="text-gold small fw-bold text-uppercase">
                                    <?= $state ? str_replace('_', ' ', $state->phase) : Yii::t('app', 'WAITING') ?>
                                </div>
                            </div>
                            <div class="col-6 col-md-5 order-2 order-md-0 scoreboard-team-col scoreboard-away-col">
                                <div class="text-start">
                                    <div class="team-name-live text-white mb-1"><?= Html::encode($fixture->awayTeam->name) ?></div>
                                    <div class="mt-1 team-dept-stats">
                                        <?= FixtureViewHelper::renderStrengthBar('PO', (int)$awayStrength['po']) ?>
                                        <?= FixtureViewHelper::renderStrengthBar('DIF', (int)$awayStrength['def']) ?>
                                        <?= FixtureViewHelper::renderStrengthBar('CEN', (int)$awayStrength['mid']) ?>
                                        <?= FixtureViewHelper::renderStrengthBar('ATT', (int)$awayStrength['att']) ?>
                                    </div>
                                </div>
                            </div>

                        </div>
                        <!-- Match report CTA (revealed at full time) -->
                        <div id="match-report-cta" class="text-center mt-3" style="display:<?= ($state && strtolower((string) $state->phase) === 'finished') ? 'block' : 'none' ?>">
                            <?= Html::a('<i class="bi bi-file-earmark-text me-1"></i>' . Yii::t('app', 'Match report'), [$fixture->competition->type === \app\models\Competition::TYPE_YOUTH ? '/fixture/view' : '/fixture/replay', 'id' => $fixture->id], ['class' => 'btn btn-gold', 'encode' => false]) ?>
                        </div>

                        <!-- SIP-0064 Attack Indicator / SIP-0137 possession -->
                        <div class="ai-wrap">
                            <div class="ai-track">
                                <div class="ai-fill-home" id="ai-fill-home"></div>
                                <div class="ai-fill-away" id="ai-fill-away"></div>
                                <div class="ai-center"></div>
                                <div class="ai-dot" id="ai-dot">
                                    <svg viewBox="0 0 18 18" xmlns="http://www.w3.org/2000/svg" width="18" height="18" aria-hidden="true">
                                        <circle cx="9" cy="9" r="8.5" fill="white" stroke="#555" stroke-width=".6" />
                                        <polygon points="9,2.5 11.2,6.8 9,7.8 6.8,6.8" fill="#333" />
                                        <polygon points="9,15.5 11.2,11.2 9,10.2 6.8,11.2" fill="#333" />
                                        <polygon points="2.5,9 6.8,6.8 7.8,9 6.8,11.2" fill="#333" />
                                        <polygon points="15.5,9 11.2,6.8 10.2,9 11.2,11.2" fill="#333" />
                                    </svg>
                                </div>
                            </div>
                            <!-- SIP-0137: possession row -->
                            <div class="ai-possession-row" id="ai-possession-row">
                                <span id="ai-poss-home">50%</span>
                                <span class="ai-poss-label"><?= Yii::t('app', 'Possession') ?></span>
                                <span id="ai-poss-away">50%</span>
                            </div>
                        </div>
                        <div id="match-progress-bar" style="display:none"></div>
                    </div>
                    <div class="col-md-2 d-none d-md-flex justify-content-end">
                        <div class="scoreboard-side-crest">
                            <?= FixtureViewHelper::renderShieldSvg($awayColorLeft, $awayColorRight, $awayLetter, 96, 108, 'liveShield', 'away') ?>
                            <?= $strengthBadge((int) ($awayStrength['ovr'] ?? 0)) ?>
                        </div>
                    </div>
                </div>

            </div><!-- /scoreboard -->

        </div><!-- /col-md-9 -->

        <!-- Info + Marcatori col-3 -->
        <div class="col-md-3 d-none d-md-flex flex-column gap-3">
            <?= $this->render('_match_info_card', [
                'fixture' => $fixture,
                'weatherLabel' => $weatherLabel,
                'weatherFixed' => $weatherFromCode !== null,
                'spectatorsLabel' => $spectatorsLabel,
                'showLiveDebugControls' => $isDevLiveUi,
                'rivalry' => $rivalry ?? null,
            ]) ?>
        </div><!-- /col-md-4 -->
    </div><!-- /row 1 -->

    <!-- ── Row 2: cronaca + formazioni ───────────────────── -->

    <div class="live-main-layout">
        <div class="live-commentary-panel" id="tab-cronaca-panel">
            <div class="gm-card">
                <div class="d-flex align-items-center justify-content-between gap-2 mb-4">
                    <h3 class="h5 mb-0 text-white"><i class="bi bi-chat-left-text"></i> <?= Yii::t('app', 'Live Commentary') ?></h3>
                    <?php if (!$isAdmin && $userTeam): ?>
                        <a href="#live-bench" class="live-bench-jump d-none d-lg-inline-flex" title="<?= Html::encode(Yii::t('app', 'Bench')) ?>" aria-label="<?= Html::encode(Yii::t('app', 'Bench')) ?>">
                            <i class="bi bi-gear" aria-hidden="true"></i>
                        </a>
                    <?php endif; ?>
                </div>
                <div class="event-log" id="event-log">
                    <?php if (empty($existingEvents)): ?>
                        <div class="text-center py-5 text-muted-gm" id="no-events-msg">
                            <i class="bi bi-broadcast fs-1 d-block mb-2 pulse"></i>
                            <?= (!$state || $state->current_minute === 0) ? Yii::t('app', 'Awaiting pre-match commentary...') : Yii::t('app', 'Awaiting events from the pitch...') ?>
                        </div>
                    <?php else: ?>
                        <?php
                        $sideLabels = ['L' => Yii::t('app', 'left wing'), 'C' => Yii::t('app', 'centre'), 'R' => Yii::t('app', 'right wing')];
                        $iconMap = [
                            'pre_match' => '🏟️',
                            'goal' => '⚽',
                            'gk_save' => '🧤',
                            'near_miss' => '💨',
                            'substitution' => '🔄',
                            'tactic_change' => '📋',
                            'half_time' => '🔔',
                            'half_time_analysis' => '📊',
                            'full_time' => '🏁',
                            'full_time_analysis' => '📋',
                            'kickoff' => '🎯',
                            'goal_restart' => '▶️',
                            'second_half_start' => '▶️',
                        ];
                        $myTeam   = \app\models\Team::findOne(['user_id' => Yii::$app->user->id]);
                        $homeSide = ($myTeam && $myTeam->id === $fixture->home_team_id) ? 'home' : (($myTeam && $myTeam->id === $fixture->away_team_id) ? 'away' : null);
                        ?>
                        <?php foreach ($existingEvents as $ev): ?>
                            <?= $this->render('_live_event_item', [
                                'ev' => $ev,
                                'fixture' => $fixture,
                                'homeSide' => $homeSide,
                                'iconMap' => $iconMap,
                            ]) ?>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="live-pitch-region">
            <?= $this->render('_formations_and_scorers', [
                'panelColumnClass' => 'live-pitch-panel',
                'pitchMaxWidth' => 680,
                'cameraContext' => 'live',
                'kitPalette' => $kitPalette,
                'showEvents' => false,
                'weather' => $fixture->weather,
                'heatedPitch' => \app\components\MatchWeather::teamHasHeatedPitch((int) $fixture->home_team_id),
            ]) ?>
            <?php if (!$isAdmin && $userTeam): ?>
                <div class="d-lg-none live-mobile-bench-jump">
                    <a href="#live-bench" class="live-bench-jump" title="<?= Html::encode(Yii::t('app', 'Bench')) ?>" aria-label="<?= Html::encode(Yii::t('app', 'Bench')) ?>">
                        <i class="bi bi-gear" aria-hidden="true"></i>
                    </a>
                </div>
            <?php endif; ?>
        </div>

        <div class="live-bench-slot" id="live-bench" tabindex="-1">
            <?php if ($isAdmin): ?>
                <!-- Admin panel: simulate button -->
                <div class="gm-card live-bench-panel">
                    <h3 class="h5 mb-3 text-white">
                        <i class="bi bi-sliders text-gold me-2"></i><?= Yii::t('app', 'Admin Panel') ?>
                    </h3>
                    <p class="text-muted-gm small mb-3">
                        <?= Yii::t('app', 'Simulate this match instantly via the PHP engine.') ?>
                        <?= Yii::t('app', 'The result will be available in') ?> <a href="<?= Url::to(['/fixture/view', 'id' => $fixture->id]) ?>" class="text-gold"><?= Yii::t('app', 'Report') ?></a>.
                    </p>
                    <form id="admin-simulate-form" method="post" action="<?= Url::to(['/admin/simulate-fixture']) ?>">
                        <input type="hidden" name="<?= Yii::$app->request->csrfParam ?>" value="<?= Yii::$app->request->getCsrfToken() ?>">
                        <input type="hidden" name="fixture_id" value="<?= $fixture->id ?>">
                        <button type="submit" class="btn btn-gold w-100 fw-bold">
                            <i class="bi bi-play-fill me-1"></i><?= Yii::t('app', 'Simulate now') ?>
                        </button>
                    </form>
                    <div class="mt-2 text-center" style="font-size:.7rem;color:var(--text-secondary)">
                        <?= Yii::t('app', 'or via console:') ?>
                        <code style="color:var(--accent-blue);display:block;margin-top:.25rem">./yii game/simulate-fixture <?= $fixture->id ?></code>
                    </div>
                </div>
            <?php elseif ($userTeam): ?>
                <!-- Manager panel: tactics -->
                <div class="gm-card">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h3 class="h5 mb-0 text-white"><i class="bi bi-gear text-gold me-2"></i><?= Yii::t('app', 'Bench') ?></h3>
                        <a href="#pitch-3d-canvas" class="live-bench-jump" title="<?= Html::encode(Yii::t('app', 'Back to match')) ?>" aria-label="<?= Html::encode(Yii::t('app', 'Back to match')) ?>">
                            <i class="bi bi-arrow-up" aria-hidden="true"></i>
                        </a>
                    </div>
                    <?php
                    // Show current formation starters count
                    $liveFormationId = null;
                    $isPreKickoff = !$state || (string) $state->phase === \app\models\MatchState::PHASE_NOT_STARTED;
                    if (!$isPreKickoff && $userSide === 'home') {
                        $liveFormationId = (int) ($state->home_formation_id ?? 0);
                    } elseif (!$isPreKickoff && $userSide === 'away') {
                        $liveFormationId = (int) ($state->away_formation_id ?? 0);
                    }
                    $myFormation = $liveFormationId > 0
                        ? \app\models\Formation::findOne($liveFormationId)
                        : \app\models\Formation::findOne(['team_id' => $userTeam->id, 'is_active' => 1]);
                    $startersCount = $myFormation
                        ? \app\models\FormationSlot::find()->where(['formation_id' => $myFormation->id])->count()
                        : 0;
                    $tacticTraining = Yii::$app->db->createCommand(
                        'SELECT pressing, contropiede, possesso, palla_bassa, lancio_lungo, catenaccio, fuorigioco
                     FROM {{%training_tactic}}
                     WHERE team_id = :teamId
                     ORDER BY season DESC
                     LIMIT 1',
                        [':teamId' => $userTeam->id]
                    )->queryOne() ?: [];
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
                    ?>
                    <div class="live-formation-card p-2 mb-3">
                        <div class="d-flex justify-content-between align-items-center">
                            <span class="text-muted-gm small"><?= Yii::t('app', 'Active lineup') ?></span>
                            <span class="text-gold fw-bold"><?= $startersCount ?>/11</span>
                        </div>
                        <!-- SIP-0137: freshness bar -->
                        <div id="live-freshness-wrap" class="mt-2 d-none">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <span class="text-muted-gm" style="font-size:.65rem;letter-spacing:.04em;text-transform:uppercase"><?= Yii::t('app', 'Avg freshness') ?></span>
                                <span id="live-freshness-pct" class="fw-bold" style="font-size:.75rem;color:var(--accent-green)">—</span>
                            </div>
                            <div style="height:4px;background:rgba(255,255,255,.1);border-radius:2px;overflow:hidden">
                                <div id="live-freshness-bar" style="height:100%;width:0%;background:var(--accent-green);border-radius:2px;transition:width .6s ease"></div>
                            </div>
                        </div>
                    </div>

                    <div class="live-asset-panel mb-3">
                        <div class="text-muted-gm small fw-bold text-uppercase mb-2" style="letter-spacing:.06em"><?= Yii::t('app', 'Live setup') ?></div>
                        <div class="live-badge-grid">
                            <span id="live-badge-focus" style="font-size:.64rem;border:1px solid rgba(255,255,255,.2);padding:.1rem .38rem;border-radius:.35rem"></span>
                            <span id="live-badge-style" style="font-size:.64rem;border:1px solid rgba(255,255,255,.2);padding:.1rem .38rem;border-radius:.35rem"></span>
                            <span id="live-badge-marking" style="font-size:.64rem;border:1px solid rgba(255,255,255,.2);padding:.1rem .38rem;border-radius:.35rem"></span>
                            <span id="live-badge-offside" style="font-size:.64rem;border:1px solid rgba(255,255,255,.2);padding:.1rem .38rem;border-radius:.35rem"></span>
                        </div>
                        <div class="row mb-2">
                            <label class="live-section-label" for="live-style-slider">
                                <?= Yii::t('app', 'Match style') ?>
                                <span id="live-style-label" class="text-gold ms-1 fw-bold"></span>
                            </label>
                            <div class="mt-2">
                                <input type="range" id="live-style-slider"
                                    class="form-range" min="0" max="6" step="1"
                                    style="accent-color:var(--gold)">
                                <div class="d-flex justify-content-between" style="font-size:.60rem;color:var(--text-secondary);margin-top:.1rem">
                                    <span><?= Yii::t('app', 'UD') ?></span>
                                    <span><?= Yii::t('app', 'VD') ?></span>
                                    <span><?= Yii::t('app', 'D') ?></span>
                                    <span><?= Yii::t('app', 'BAL') ?></span>
                                    <span><?= Yii::t('app', 'O') ?></span>
                                    <span><?= Yii::t('app', 'VO') ?></span>
                                    <span><?= Yii::t('app', 'UO') ?></span>
                                </div>
                            </div>
                        </div>
                        <!-- ── Impegno (SIP-0083) ─────────────────────── -->
                        <?php
                        $effortField   = ($userSide === 'home') ? 'home_effort_level' : 'away_effort_level';
                        $effortFromFormation = $myFormation ? (int)($myFormation->effort_level ?? 50) : 50;
                        $initialEffort = (!$isPreKickoff && isset($state->$effortField))
                            ? (int) $state->$effortField
                            : $effortFromFormation;
                        ?>
                        <div class="row mb-2">
                            <label class="live-section-label" for="live-effort-slider">
                                <?= Yii::t('app', 'Effort') ?>
                                <span id="live-effort-label" class="text-gold ms-1 fw-bold"><?= $initialEffort ?>%</span>
                            </label>
                            <div class="mt-2">
                                <input type="range" id="live-effort-slider"
                                    class="form-range" min="0" max="100" step="25" value="<?= $initialEffort ?>"
                                    style="accent-color:var(--gold)">
                                <div class="d-flex justify-content-between" style="font-size:.60rem;color:var(--text-secondary);margin-top:.1rem">
                                    <span>0%</span><span>25%</span><span>50%</span><span>75%</span><span>100%</span>
                                </div>
                            </div>
                        </div>
                        <div class="row mb-2">
                            <label class="live-section-label"><?= Yii::t('app', 'Marking') ?></label>
                            <div class="btn-group w-100 mt-2" role="group" aria-label="<?= Html::encode(Yii::t('app', 'Marking')) ?>">
                                <button id="btn-mark-man" type="button" class="btn btn-sm py-1 btn-outline-gold" style="font-size:.72rem" data-marking="man"><?= Yii::t('app', 'Man') ?></button>
                                <button id="btn-mark-zone" type="button" class="btn btn-sm py-1 btn-outline-gold" style="font-size:.72rem" data-marking="zone"><?= Yii::t('app', 'Zone') ?></button>
                            </div>
                        </div>
                        <div class="row mb-2">
                            <label class="live-section-label"><?= Yii::t('app', 'Offside trap') ?></label>
                            <div class="btn-group w-100 mt-2" role="group" aria-label="<?= Html::encode(Yii::t('app', 'Offside trap')) ?>">
                                <button id="btn-offside-yes" type="button" class="btn btn-sm py-1 btn-outline-gold" style="font-size:.72rem" data-offside="1"><?= Yii::t('app', 'Yes') ?></button>
                                <button id="btn-offside-no" type="button" class="btn btn-sm py-1 btn-outline-gold" style="font-size:.72rem" data-offside="0"><?= Yii::t('app', 'No') ?></button>
                            </div>
                        </div>

                    </div>



                    <!-- ── Sostituzioni ─────────────────────────────── -->
                    <div class="pt-2" style="border-top:1px solid var(--border)">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <span class="text-muted-gm small fw-bold text-uppercase" style="letter-spacing:.06em"><?= Yii::t('app', 'Substitutions') ?></span>
                            <span id="subs-counter" style="font-size:.75rem;color:var(--gold);font-weight:700">0/5</span>
                        </div>
                        <button id="sub-btn" class="btn btn-outline-gold w-100 btn-sm">
                            <i class="bi bi-arrow-left-right me-1"></i><?= Yii::t('app', 'Make substitution') ?>
                        </button>
                        <div id="sub-msg" class="small mt-2" style="display:none;color:var(--accent-green)"></div>
                    </div>

                    <div id="live-action-status" class="small mt-2 text-gold live-action-status" style="display:none"></div>
                </div>
            <?php else: ?>
                <div class="gm-card text-center py-4">
                    <i class="bi bi-eye text-muted-gm d-block mb-2 fs-2 opacity-25"></i>
                    <p class="text-muted-gm small mb-0"><?= Yii::t('app', 'You are watching as a spectator.') ?></p>
                </div>
            <?php endif; ?>
        </div>

        <div class="live-events-slot">
            <?= $this->render('_match_events_card', ['eventsSheet' => []]) ?>
        </div>
    </div>

    <div class="d-md-none mt-3">
        <?= $this->render('_match_info_card', [
            'fixture' => $fixture,
            'weatherLabel' => $weatherLabel,
            'weatherFixed' => $weatherFromCode !== null,
            'spectatorsLabel' => $spectatorsLabel,
            'showLiveDebugControls' => $isDevLiveUi,
            'rivalry' => $rivalry ?? null,
        ]) ?>
    </div>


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

<!-- ── Substitution Modal ───────────────────────────────────────── -->
<div class="modal fade" id="subModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content" style="background:var(--bg-dark);border:1px solid var(--border)">
            <div class="modal-header" style="border-color:var(--border)">
                <h5 class="modal-title text-white">
                    <i class="bi bi-arrow-left-right text-gold me-2"></i><?= Yii::t('app', 'Substitution') ?>
                    <span id="sub-modal-counter" class="text-muted-gm ms-2" style="font-size:.75rem"></span>
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-3">
                <div class="row g-3 sub-lists-wrap" id="sub-lists">
                    <div class="col-6">
                        <div class="text-muted-gm small fw-bold text-uppercase mb-2" style="letter-spacing:.06em">
                            <i class="bi bi-person-dash me-1"></i><?= Yii::t('app', 'Coming off') ?>
                        </div>
                        <div id="starters-list" style="max-height:320px;overflow-y:auto;scrollbar-width:thin;scrollbar-color:var(--gold) transparent"></div>
                    </div>
                    <div class="col-6">
                        <div class="text-muted-gm small fw-bold text-uppercase mb-2" style="letter-spacing:.06em">
                            <i class="bi bi-person-plus me-1"></i><?= Yii::t('app', 'Coming on') ?>
                        </div>
                        <div id="bench-list" style="max-height:320px;overflow-y:auto;scrollbar-width:thin;scrollbar-color:var(--gold) transparent"></div>
                    </div>
                </div>
                <div id="sub-selection-info" class="mt-3 text-center text-muted-gm small" style="min-height:1.5rem" aria-live="polite"></div>
                <div id="sub-pairs" class="sub-pairs" aria-live="polite"></div>
                <div id="sub-pending-pairs" class="sub-pairs sub-pending-pairs"></div>
                <div id="sub-modal-message" class="small mt-2" role="status" aria-live="polite"></div>
            </div>
            <div class="modal-footer" style="border-color:var(--border)">
                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal"><?= Yii::t('app', 'Cancel') ?></button>
                <button type="button" id="sub-confirm-btn" class="btn btn-gold btn-sm fw-bold" disabled>
                    <i class="bi bi-check-lg me-1"></i><?= Yii::t('app', 'Confirm substitution') ?>
                </button>
            </div>
        </div>
    </div>
</div>
