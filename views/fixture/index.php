<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Fixture[] $fixtures */
/** @var int $round */
/** @var int $totalRounds */
/** @var string $type */
/** @var int|null $myTeamId */
/** @var int|null $selectedSeason */
/** @var int[] $availableSeasons */
/** @var string|null $matchday */
/** @var array $scoreSnapshot */

use app\models\Fixture;
use app\models\Team;
use app\components\FixtureViewHelper;
use yii\helpers\Html;
use yii\helpers\Url;
use yii\helpers\Json;

\app\assets\FixtureIndexAsset::register($this);

$this->title = $type === 'friendly' ? Yii::t('app', 'Friendlies') : Yii::t('app', 'Calendar');
$this->params['breadcrumbs'][] = $this->title;

$urlPrev     = $round > 1 ? Url::to(['/fixture/index', 'type' => $type, 'season' => $selectedSeason, 'round' => $round - 1]) : null;
$urlNext     = $round < $totalRounds ? Url::to(['/fixture/index', 'type' => $type, 'season' => $selectedSeason, 'round' => $round + 1]) : null;

// Compute leg: first half of rounds = andata, second = ritorno
$midRound = (int) ceil($totalRounds / 2);
$legLabel = $round <= $midRound ? Yii::t('app', 'Home leg') : Yii::t('app', 'Return leg');
$legRound = $round <= $midRound ? $round : ($round - $midRound);
?>

<div class="fixture-index" data-matchday-config="<?= Html::encode(Json::encode([
    'url' => Url::to(['/fixture/matchday-scores', 'type' => $type, 'season' => $selectedSeason, 'day' => $matchday]),
    'snapshot' => $scoreSnapshot,
    'labels' => ['live' => Yii::t('app', 'LIVE'), 'finished' => Yii::t('app', 'FINISHED'),
        'scheduled' => Yii::t('app', 'progress abbreviation'), 'report' => Yii::t('app', 'Report'),
        'details' => Yii::t('app', 'Details'), 'replay' => Yii::t('app', 'Replay')],
])) ?>">
    <span class="visually-hidden matchday-announcement" aria-live="polite" aria-atomic="true"></span>

    <!-- Header + tabs -->
    <div class="d-flex align-items-center justify-content-between mb-4 flex-wrap gap-3">
        <h1 class="mb-0 fw-black"><?= Html::encode($this->title) ?></h1>
        <?php if ($type === 'league' && count($availableSeasons) > 1): ?>
            <select data-season-url="<?= Html::encode(Url::to(['/fixture/index'])) ?>"
                    aria-label="<?= Html::encode(Yii::t('app', 'Season')) ?>"
                    style="background:rgba(255,255,255,.05);border:1px solid var(--border);color:#fff;border-radius:.6rem;padding:.4rem .75rem;font-size:.82rem">
                <?php foreach ($availableSeasons as $season): ?>
                    <option value="<?= $season ?>" <?= $season === $selectedSeason ? 'selected' : '' ?> style="background:#1e293b">
                        <?= Yii::t('app', 'Season') ?> <?= $season ?>
                    </option>
                <?php endforeach; ?>
            </select>
        <?php elseif ($type === 'friendly'): ?>
            <?= Html::a('<i class="bi bi-arrow-left me-1"></i>' . Yii::t('app', 'Friendlies'), ['/friendly/index'], ['class' => 'btn btn-outline-secondary btn-sm', 'encode' => false]) ?>
        <?php endif; ?>
    </div>

    <?php if ($totalRounds > 0): ?>
    <div class="d-flex align-items-center justify-content-between mb-3 gm-card py-2 px-3">
        <?php if ($urlPrev): ?>
            <a href="<?= $urlPrev ?>" class="btn btn-outline-secondary btn-sm" aria-label="<?= Html::encode(Yii::t('app', 'Previous matchday')) ?>">
                <i class="bi bi-chevron-left" aria-hidden="true"></i>
            </a>
        <?php else: ?>
            <span class="btn btn-outline-secondary btn-sm disabled opacity-25" aria-hidden="true"><i class="bi bi-chevron-left"></i></span>
        <?php endif; ?>

        <div class="text-center">
            <?php if ($type === 'league'): ?>
                <div class="fw-bold text-white"><?= $legLabel ?> — <?= Yii::t('app', 'Matchday') ?> <?= $legRound ?></div>
                <div class="text-muted-gm" style="font-size:.72rem"><?= Yii::t('app', 'Matchday') ?> <?= $round ?> / <?= $totalRounds ?></div>
            <?php else: ?>
                <?php
                $dateLabel = $matchday ? date('d/m/Y', strtotime($matchday)) : '—';
                ?>
                <div class="fw-bold text-white"><?= $dateLabel ?></div>
                <div class="text-muted-gm" style="font-size:.72rem"><?= $round ?> / <?= $totalRounds ?></div>
            <?php endif; ?>
        </div>

        <?php if ($urlNext): ?>
            <a href="<?= $urlNext ?>" class="btn btn-outline-secondary btn-sm" aria-label="<?= Html::encode(Yii::t('app', 'Next matchday')) ?>">
                <i class="bi bi-chevron-right" aria-hidden="true"></i>
            </a>
        <?php else: ?>
            <span class="btn btn-outline-secondary btn-sm disabled opacity-25" aria-hidden="true"><i class="bi bi-chevron-right"></i></span>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if (empty($fixtures)): ?>
        <div class="gm-card text-center py-5 text-muted-gm">
            <i class="bi bi-calendar-x d-block fs-1 mb-2 opacity-25"></i>
            <?= Yii::t('app', 'No matches on this matchday.') ?>
        </div>
    <?php else: ?>
    <div class="gm-card p-0 overflow-hidden">
        <div class="table-responsive">
            <table class="table-gm table-gm-sm w-100 mb-0">
                <thead>
                    <tr>
                        <th style="width:110px"><?= Yii::t('app', 'Time') ?></th>
                        <th class="text-end"><?= Yii::t('app', 'Home') ?></th>
                        <th class="text-center" style="width:90px"><?= Yii::t('app', 'Result') ?></th>
                        <th><?= Yii::t('app', 'Away') ?></th>
                        <th class="text-center" style="width:90px"><?= Yii::t('app', 'Status') ?></th>
                        <th class="text-end" style="width:110px"></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($fixtures as $f):
                        $isMyHome = $myTeamId && $f->home_team_id === $myTeamId;
                        $isMyAway = $myTeamId && $f->away_team_id === $myTeamId;
                        $isMyMatch = $isMyHome || $isMyAway;
                        $rowClass = $isMyMatch ? 'matchday-my-match' : '';
                        $hcl = Team::sanitizeHexColor($f->homeTeam->color_left  ?? null, Team::DEFAULT_COLOR_LEFT);
                        $hcr = Team::sanitizeHexColor($f->homeTeam->color_right ?? null, Team::DEFAULT_COLOR_RIGHT);
                        $acl = Team::sanitizeHexColor($f->awayTeam->color_left  ?? null, Team::DEFAULT_COLOR_LEFT);
                        $acr = Team::sanitizeHexColor($f->awayTeam->color_right ?? null, Team::DEFAULT_COLOR_RIGHT);
                        $hLetter = mb_substr((string) $f->homeTeam->name, 0, 1);
                        $aLetter = mb_substr((string) $f->awayTeam->name, 0, 1);
                        ?>
                        <?php
                        $rowRoute = FixtureViewHelper::primaryMatchRoute($f);
                        $rowLink = Url::to($rowRoute);
                        ?>
                    <tr data-fixture-id="<?= (int) $f->id ?>" data-home-name="<?= Html::encode($f->homeTeam->name) ?>" data-away-name="<?= Html::encode($f->awayTeam->name) ?>" class="<?= $rowClass ?>" style="<?= $rowLink ? 'cursor:pointer' : '' ?>" <?= $rowLink ? 'data-row-href="' . Html::encode($rowLink) . '"' : '' ?>>
                        <td class="text-muted-gm text-nowrap" style="font-size:.8rem">
                            <?= date('d/m H:i', $f->match_date) ?>
                            <?php if (($weatherIcon = \app\components\MatchWeather::icon($f->weather)) !== null):
                                $weatherName = (string) \app\components\MatchWeather::label($f->weather); ?>
                                <span class="matchday-weather" title="<?= Html::encode($weatherName) ?>">
                                    <i class="bi <?= Html::encode($weatherIcon) ?>" aria-hidden="true"></i><span class="visually-hidden"><?= Html::encode(Yii::t('app', 'Weather') . ': ' . $weatherName) ?></span>
                                </span>
                            <?php endif; ?>
                        </td>
                        <td class="text-end">
                            <div class="d-flex align-items-center justify-content-end gap-2">
                                <span class="<?= $isMyHome ? 'text-gold fw-bold' : 'text-white' ?>" style="font-size:.88rem">
                                    <?= Html::encode($f->homeTeam->name) ?>
                                </span>
                                <?= FixtureViewHelper::renderShieldSvg($hcl, $hcr, $hLetter, 22, 24, 'idx') ?>
                            </div>
                        </td>
                        <td class="text-center matchday-result">
                            <?php if ($f->status === Fixture::STATUS_FINISHED): ?>
                                <span class="matchday-score"><?= $f->home_score ?>–<?= $f->away_score ?></span>
                                <?php if ($f->home_penalties !== null && $f->away_penalties !== null): ?>
                                    <span class="matchday-penalties"><?= Html::encode(Yii::t('app', 'Penalties {home}-{away}', ['home' => (int) $f->home_penalties, 'away' => (int) $f->away_penalties])) ?></span>
                                <?php endif; ?>
                            <?php elseif ($f->status === Fixture::STATUS_PLAYING): ?>
                                <span class="matchday-score"><?= (int) $f->home_score ?>–<?= (int) $f->away_score ?></span>
                            <?php else: ?>
                                <span class="text-muted-gm" style="font-size:.9rem">vs</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div class="d-flex align-items-center gap-2">
                                <?= FixtureViewHelper::renderShieldSvg($acl, $acr, $aLetter, 22, 24, 'idx') ?>
                                <span class="<?= $isMyAway ? 'text-gold fw-bold' : 'text-white' ?>" style="font-size:.88rem">
                                    <?= Html::encode($f->awayTeam->name) ?>
                                </span>
                            </div>
                        </td>
                        <td class="text-center matchday-status">
                            <?php if ($f->status === Fixture::STATUS_PLAYING): ?>
                                <span class="badge bg-danger pulse"><?= Yii::t('app', 'LIVE') ?></span>
                            <?php elseif ($f->status === Fixture::STATUS_FINISHED): ?>
                                <span class="badge bg-secondary"><?= Yii::t('app', 'FINISHED') ?></span>
                            <?php else: ?>
                                <span class="text-muted-gm"><?= Yii::t('app', 'progress abbreviation') ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="text-end matchday-actions">
                            <?php if (FixtureViewHelper::shouldOpenLive($f)): ?>
                                <?= Html::a('<i class="bi bi-broadcast"></i> Live', $rowRoute, ['class' => 'btn btn-danger btn-sm', 'encode' => false]) ?>
                            <?php elseif ($f->status === Fixture::STATUS_FINISHED): ?>
                                <div class="d-flex gap-1 justify-content-end">
                                    <?= Html::a(Yii::t('app', 'Report'), ['view', 'id' => $f->id], ['class' => 'btn btn-outline-secondary btn-sm']) ?>
                                    <?= Html::a('<i class="bi bi-play-circle"></i>', ['replay', 'id' => $f->id], ['class' => 'btn btn-outline-gold btn-sm', 'encode' => false, 'title' => Yii::t('app', 'Replay')]) ?>
                                </div>
                            <?php else: ?>
                                <?= Html::a(Yii::t('app', 'Details'), $rowRoute, ['class' => 'btn btn-outline-secondary btn-sm']) ?>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>

</div>
