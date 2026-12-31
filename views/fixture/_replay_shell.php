<?php

declare(strict_types=1);

/**
 * SIP-0304 §3: replay page on the approved live/replay layout, shared by the manager replay
 * (fixture/replay) and the public one (public/replay). Compact band, 3D pitch with the replay
 * timeline, one-line commentary, read-only lineup, right panel with statistics and match info.
 * Ids and data attributes are read by bundles/fixture/replay.js, replay-view.js and match-3d.js.
 *
 * @var yii\web\View $this
 * @var app\models\Fixture $fixture
 * @var array $kitPalette
 * @var array $pitch           parameters for _pitch_grid_combined (camera context, weather, slots)
 * @var array<string, array{0:int,1:int}> $strengthRows  label => [home, away]
 * @var array $eventsSheet
 * @var string|null $weatherLabel
 * @var string|null $spectatorsLabel
 * @var string|null $viewerSide  home|away for the manager of one of the teams
 * @var int $homeScore
 * @var int $awayScore
 * @var int $defaultSpeedMs
 * @var array{label:string,icon:string,url:array|string,revealAtEnd?:bool} $panelLink
 * @var string $shieldPrefix
 * @var \app\models\ClubRivalry|null $rivalry
 */

use app\components\FixtureViewHelper;
use app\components\MatchWeather;
use yii\helpers\Html;

$homeName = (string) $fixture->homeTeam->name;
$awayName = (string) $fixture->awayTeam->name;
$viewerSide = in_array($viewerSide ?? null, ['home', 'away'], true) ? $viewerSide : null;
$lineupSide = $viewerSide ?? 'home';
$weatherIcon = MatchWeather::icon($fixture->weather);
$homeLetter = mb_substr($homeName, 0, 1);
$awayLetter = mb_substr($awayName, 0, 1);
$defaultSpeedMs = $defaultSpeedMs > 0 ? $defaultSpeedMs : 1500;
$rivalry = $rivalry ?? null;
?>
<div class="fixture-replay fixture-live gm-replay-shell" id="replay-shell">

    <header class="gm-replay-band">
        <div class="gm-replay-clock">
            <div class="match-clock" id="match-clock">
                <span id="match-minute">0</span>'
            </div>
            <div id="match-phase" class="gm-replay-phase">
                <?= Yii::t('app', 'NOT STARTED') ?>
            </div>
        </div>

        <div class="gm-replay-score">
            <div class="gm-replay-team gm-replay-team-home<?= $viewerSide === 'home' ? ' is-viewer' : '' ?>">
                <?= FixtureViewHelper::renderShieldSvg($kitPalette['home']['crest_left'], $kitPalette['home']['crest_right'], $homeLetter, 26, 29, $shieldPrefix, 'home') ?>
                <span class="gm-replay-team-name"><?= Html::encode($homeName) ?></span>
            </div>
            <div class="gm-replay-scoreline">
                <div class="score-display" id="score-text">
                    <span id="home-score">0</span>:<span id="away-score">0</span>
                </div>
                <?php if ($fixture->home_penalties !== null && $fixture->away_penalties !== null): ?>
                    <div class="gm-replay-penalties" data-replay-reveal hidden><?= Html::encode(Yii::t('app', 'Penalties {home}-{away}', ['home' => (int) $fixture->home_penalties, 'away' => (int) $fixture->away_penalties])) ?></div>
                <?php endif; ?>
            </div>
            <div class="gm-replay-team gm-replay-team-away<?= $viewerSide === 'away' ? ' is-viewer' : '' ?>">
                <span class="gm-replay-team-name"><?= Html::encode($awayName) ?></span>
                <?= FixtureViewHelper::renderShieldSvg($kitPalette['away']['crest_left'], $kitPalette['away']['crest_right'], $awayLetter, 26, 29, $shieldPrefix, 'away') ?>
            </div>
        </div>

        <div class="gm-replay-meta">
            <?php if ($weatherLabel !== null): ?>
                <span class="gm-replay-chip"><?php if ($weatherIcon !== null): ?><i class="bi <?= Html::encode($weatherIcon) ?>" aria-hidden="true"></i><?php endif; ?><?= Html::encode($weatherLabel) ?></span>
            <?php endif; ?>
            <span class="gm-replay-chip gm-replay-final" data-replay-reveal hidden>
                <?= Yii::t('app', 'Final result:') ?>
                <strong><?= $homeScore ?>–<?= $awayScore ?></strong>
            </span>
            <button type="button" class="gm-replay-icon-btn gm-replay-panel-toggle" id="replay-panel-toggle"
                    aria-controls="replay-panel" aria-expanded="true"
                    data-label-close="<?= Html::encode(Yii::t('app', 'Collapse panel')) ?>"
                    data-label-open="<?= Html::encode(Yii::t('app', 'Expand panel')) ?>"
                    aria-label="<?= Html::encode(Yii::t('app', 'Collapse panel')) ?>" title="<?= Html::encode(Yii::t('app', 'Collapse panel')) ?>">
                <i class="bi bi-layout-sidebar-inset-reverse" aria-hidden="true"></i>
            </button>
        </div>
    </header>

    <section class="gm-replay-stage" id="tab-formazioni-panel">
        <?= $this->render('//fixture/_pitch_grid_combined', array_merge($pitch, ['kitPalette' => $kitPalette])) ?>

        <div class="gm-replay-timeline" role="group" aria-label="<?= Html::encode(Yii::t('app', 'Replay controls')) ?>">
            <div class="gm-replay-transport">
                <button type="button" id="btn-play" class="gm-replay-icon-btn gm-replay-play">
                    <i class="bi bi-play-fill" aria-hidden="true"></i><span class="visually-hidden"><?= Yii::t('app', 'Start') ?></span>
                </button>
                <button type="button" id="btn-pause" class="gm-replay-icon-btn" disabled
                        aria-label="<?= Html::encode(Yii::t('app', 'Pause')) ?>" title="<?= Html::encode(Yii::t('app', 'Pause')) ?>">
                    <i class="bi bi-pause-fill" aria-hidden="true"></i>
                </button>
                <button type="button" id="btn-reset" class="gm-replay-icon-btn"
                        aria-label="<?= Html::encode(Yii::t('app', 'Restart')) ?>" title="<?= Html::encode(Yii::t('app', 'Restart')) ?>">
                    <i class="bi bi-skip-start-fill" aria-hidden="true"></i>
                </button>
            </div>

            <div class="gm-replay-track-wrap" id="replay-track-wrap">
                <div class="gm-replay-track" id="replay-track" role="slider" tabindex="0"
                     aria-label="<?= Html::encode(Yii::t('app', 'Go to minute')) ?>"
                     aria-valuemin="0" aria-valuemax="90" aria-valuenow="0" aria-valuetext="0'">
                    <div class="gm-replay-fill" id="match-progress-bar"></div>
                </div>
                <ol class="gm-replay-markers" id="replay-markers" aria-label="<?= Html::encode(Yii::t('app', 'Match timeline')) ?>"></ol>
            </div>

            <div class="gm-replay-speed" role="group" aria-label="<?= Html::encode(Yii::t('app', 'Speed')) ?>">
                <?php foreach ([['1×', $defaultSpeedMs], ['2×', 500], ['5×', 200], ['10×', 100]] as [$lbl, $ms]): ?>
                    <button type="button"
                        class="speed-btn <?= $ms === $defaultSpeedMs ? 'btn-gold' : 'btn-outline-secondary' ?>"
                        data-speed-ms="<?= $ms ?>"><?= $lbl ?></button>
                <?php endforeach; ?>
            </div>
        </div>
    </section>

    <section class="gm-replay-ticker" id="replay-ticker" aria-label="<?= Html::encode(Yii::t('app', 'Commentary')) ?>">
        <div class="event-log" id="event-log">
            <div id="no-events-msg" class="gm-replay-empty">
                <i class="bi bi-play-circle" aria-hidden="true"></i><?= Yii::t('app', 'Press Start to begin the replay') ?>
            </div>
        </div>
        <button type="button" class="gm-replay-ticker-toggle" id="replay-ticker-toggle"
                aria-controls="event-log" aria-expanded="false"
                data-label-more="<?= Html::encode(Yii::t('app', 'Full history')) ?>"
                data-label-less="<?= Html::encode(Yii::t('app', 'Show less')) ?>">
            <span><?= Yii::t('app', 'Full history') ?></span><i class="bi bi-chevron-down" aria-hidden="true"></i>
        </button>
    </section>

    <section class="gm-replay-lineup" aria-labelledby="replay-lineup-title">
        <div class="gm-replay-lineup-head">
            <h2 class="gm-replay-label" id="replay-lineup-title"><?= Yii::t('app', 'On the pitch') ?></h2>
            <div class="gm-replay-team-switch" role="group" aria-label="<?= Html::encode(Yii::t('app', 'Lineups')) ?>">
                <?php foreach (['home' => $homeName, 'away' => $awayName] as $side => $teamName): ?>
                    <button type="button" data-lineup-side="<?= $side ?>" aria-pressed="<?= $side === $lineupSide ? 'true' : 'false' ?>"><?= Html::encode($teamName) ?></button>
                <?php endforeach; ?>
            </div>
        </div>
        <ol class="gm-replay-lineup-row" id="replay-lineup-field"></ol>
        <h3 class="gm-replay-label" id="replay-lineup-out-title" hidden><?= Yii::t('app', 'Substituted') ?></h3>
        <ol class="gm-replay-lineup-row gm-replay-lineup-out" id="replay-lineup-out" aria-labelledby="replay-lineup-out-title" hidden></ol>
    </section>

    <aside class="gm-replay-panel" id="replay-panel">
        <div class="gm-replay-tabs" role="tablist">
            <button type="button" role="tab" id="replay-tab-stats" aria-controls="replay-view-stats" aria-selected="true"><?= Yii::t('app', 'Statistics') ?></button>
            <button type="button" role="tab" id="replay-tab-match" aria-controls="replay-view-match" aria-selected="false" tabindex="-1"><?= Yii::t('app', 'Match') ?></button>
        </div>
        <div class="gm-replay-panel-body">
            <div role="tabpanel" id="replay-view-stats" aria-labelledby="replay-tab-stats" tabindex="0">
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
                            <th scope="row"><?= Yii::t('app', 'Goals') ?></th>
                            <td><span id="stat-home-goals" class="gm-replay-stat">0</span></td>
                            <td><span id="stat-away-goals" class="gm-replay-stat">0</span></td>
                        </tr>
                        <tr>
                            <th scope="row"><?= Yii::t('app', 'Saves') ?></th>
                            <td><span id="stat-home-saves" class="gm-replay-stat">0</span></td>
                            <td><span id="stat-away-saves" class="gm-replay-stat">0</span></td>
                        </tr>
                        <tr>
                            <th scope="row"><?= Yii::t('app', 'Shots off target') ?></th>
                            <td><span id="stat-home-near" class="gm-replay-stat">0</span></td>
                            <td><span id="stat-away-near" class="gm-replay-stat">0</span></td>
                        </tr>
                    </tbody>
                    <tbody>
                        <tr>
                            <th scope="colgroup" colspan="3" class="gm-replay-stats-group"><?= Yii::t('app', 'Team strength') ?></th>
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
                <dl class="gm-replay-totals">
                    <div><dt><?= Yii::t('app', 'Minute') ?></dt><dd><span id="stat-minute" class="text-muted-gm">—</span></dd></div>
                </dl>
                <?php $reportLink = Html::a('<i class="bi ' . Html::encode($panelLink['icon']) . '" aria-hidden="true"></i>' . Html::encode($panelLink['label']), $panelLink['url'], ['class' => 'btn btn-outline-gold w-100 gm-replay-report', 'encode' => false]); ?>
                <?php if (!empty($panelLink['revealAtEnd'])): ?>
                <div data-replay-reveal hidden><?= $reportLink ?></div>
                <?php else: ?>
                <?= $reportLink ?>
                <?php endif; ?>
            </div>
            <div role="tabpanel" id="replay-view-match" aria-labelledby="replay-tab-match" tabindex="0" hidden>
                <?= $this->render('//fixture/_match_info_card', [
                    'fixture' => $fixture,
                    'weatherLabel' => $weatherLabel,
                    'spectatorsLabel' => $spectatorsLabel,
                    'showLiveDebugControls' => false,
                    'rivalry' => $rivalry,
                    'bare' => true,
                ]) ?>
                <div class="replay-events-slot" data-replay-reveal hidden>
                    <?= $this->render('//fixture/_match_events_card', [
                        'eventsSheet' => $eventsSheet,
                        'userSide'    => $viewerSide,
                        'bare'        => true,
                    ]) ?>
                </div>
            </div>
        </div>
    </aside>
</div>
