<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Team $team */
/** @var app\models\Competition|null $competition */
/** @var array<string, app\models\Fixture[]> $rounds */
/** @var int $currentRound */
/** @var int $totalRounds */
/** @var app\models\Fixture[] $currentFixtures */

use app\assets\AcademyMatchesAsset;
use app\components\FixtureViewHelper;
use app\models\Fixture;
use app\models\Team;
use yii\helpers\Html;
use yii\helpers\Url;

AcademyMatchesAsset::register($this);

$this->title = Yii::t('app', 'Primavera League');
$this->params['breadcrumbs'][] = $this->title;

$urlPrev = $currentRound > 1 ? Url::to(['/academy/matches', 'round' => $currentRound - 1]) : null;
$urlNext = $currentRound < $totalRounds ? Url::to(['/academy/matches', 'round' => $currentRound + 1]) : null;

$midRound = (int) ceil($totalRounds / 2);
$legLabel = $currentRound <= $midRound ? Yii::t('app', 'Home leg') : Yii::t('app', 'Return leg');
$legRound = $currentRound <= $midRound ? $currentRound : ($currentRound - $midRound);
?>

<div class="fixture-index academy-matches">

    <div class="d-flex align-items-center justify-content-between mb-4 flex-wrap gap-3">
        <div>
            <h1 class="h3 mb-0 fw-black"><?= Yii::t('app', 'Primavera League') ?></h1>
            <p class="text-secondary small mb-0"><?= Yii::t('app', 'Youth matches calendar') ?></p>
        </div>
        <div class="d-flex gap-2">
            <a href="<?= Url::to(['/academy/index']) ?>" class="btn btn-sm btn-outline-secondary">← <?= Yii::t('app', 'Academy') ?></a>
        </div>
    </div>

    <?php if (!$competition): ?>
        <div class="gm-card text-center py-5">
            <div class="mb-2 text-gold" style="font-size:2rem"><i class="bi bi-mortarboard"></i></div>
            <div class="text-secondary"><?= Yii::t('app', 'Primavera competition not ready yet.') ?></div>
        </div>
    <?php else: ?>
        <?php if ($totalRounds > 0): ?>
            <div class="d-flex align-items-center justify-content-between mb-3 gm-card py-2 px-3 am-round-nav">
                <?php if ($urlPrev): ?>
                    <a href="<?= $urlPrev ?>" class="btn btn-outline-secondary btn-sm">
                        <i class="bi bi-chevron-left"></i>
                    </a>
                <?php else: ?>
                    <span class="btn btn-outline-secondary btn-sm disabled opacity-25"><i class="bi bi-chevron-left"></i></span>
                <?php endif; ?>

                <div class="text-center">
                    <div class="am-round-main"><?= $legLabel ?> — <?= Yii::t('app', 'Matchday') ?> <?= $legRound ?></div>
                    <div class="am-round-sub"><?= Yii::t('app', 'Matchday') ?> <?= $currentRound ?> / <?= $totalRounds ?></div>
                </div>

                <?php if ($urlNext): ?>
                    <a href="<?= $urlNext ?>" class="btn btn-outline-secondary btn-sm">
                        <i class="bi bi-chevron-right"></i>
                    </a>
                <?php else: ?>
                    <span class="btn btn-outline-secondary btn-sm disabled opacity-25"><i class="bi bi-chevron-right"></i></span>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if (empty($currentFixtures)): ?>
            <div class="gm-card text-center py-5 text-muted-gm">
                <i class="bi bi-calendar-x d-block fs-1 mb-2 opacity-25"></i>
                <?= Yii::t('app', 'No matches on this matchday.') ?>
            </div>
        <?php else: ?>
            <div class="gm-card am-table-card overflow-hidden">
                <div class="table-responsive">
                    <table class="table-gm table-gm-sm am-table w-100 mb-0">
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
                            <?php foreach ($currentFixtures as $fixture):
                                $isMyHome = (int) $fixture->home_team_id === (int) $team->id;
                                $isMyAway = (int) $fixture->away_team_id === (int) $team->id;
                                $isMyMatch = $isMyHome || $isMyAway;
                                $hcl = Team::sanitizeHexColor($fixture->homeTeam->color_left ?? null, Team::DEFAULT_COLOR_LEFT);
                                $hcr = Team::sanitizeHexColor($fixture->homeTeam->color_right ?? null, Team::DEFAULT_COLOR_RIGHT);
                                $acl = Team::sanitizeHexColor($fixture->awayTeam->color_left ?? null, Team::DEFAULT_COLOR_LEFT);
                                $acr = Team::sanitizeHexColor($fixture->awayTeam->color_right ?? null, Team::DEFAULT_COLOR_RIGHT);
                                $hLetter = mb_substr((string) $fixture->homeTeam->name, 0, 1);
                                $aLetter = mb_substr((string) $fixture->awayTeam->name, 0, 1);
                            ?>
                                <tr class="<?= $isMyMatch ? 'my-match' : '' ?>">
                                    <td class="am-time">
                                        <?= date('d/m H:i', (int) $fixture->match_date) ?>
                                    </td>
                                    <td class="text-end">
                                        <div class="d-flex align-items-center justify-content-end gap-2">
                                            <span class="am-team <?= $isMyHome ? 'text-gold fw-bold' : 'text-white' ?>">
                                                <?= Html::encode((string) $fixture->homeTeam->name) ?>
                                            </span>
                                            <?= FixtureViewHelper::renderShieldSvg($hcl, $hcr, $hLetter, 22, 24, 'idx') ?>
                                        </div>
                                    </td>
                                    <td class="text-center">
                                        <?php if ($fixture->status === Fixture::STATUS_FINISHED): ?>
                                            <span class="am-score"><?= (int) $fixture->home_score ?>–<?= (int) $fixture->away_score ?></span>
                                        <?php elseif ($fixture->status === Fixture::STATUS_PLAYING): ?>
                                            <span class="am-score am-score-live"><?= Yii::t('app', 'LIVE') ?></span>
                                        <?php else: ?>
                                            <span class="am-vs">vs</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="d-flex align-items-center gap-2">
                                            <?= FixtureViewHelper::renderShieldSvg($acl, $acr, $aLetter, 22, 24, 'idx') ?>
                                            <span class="am-team <?= $isMyAway ? 'text-gold fw-bold' : 'text-white' ?>">
                                                <?= Html::encode((string) $fixture->awayTeam->name) ?>
                                            </span>
                                        </div>
                                    </td>
                                    <td class="text-center">
                                        <?php if ($fixture->status === Fixture::STATUS_PLAYING): ?>
                                            <span class="am-status live pulse"><?= Yii::t('app', 'LIVE') ?></span>
                                        <?php elseif ($fixture->status === Fixture::STATUS_FINISHED): ?>
                                            <span class="am-status finished"><?= Yii::t('app', 'FINISHED') ?></span>
                                        <?php else: ?>
                                            <span class="am-status scheduled"><?= Yii::t('app', 'progress abbreviation') ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end">
                                        <?php $matchRoute = FixtureViewHelper::primaryMatchRoute($fixture); ?>
                                        <?php if (FixtureViewHelper::shouldOpenLive($fixture)): ?>
                                            <?= Html::a('<i class="bi bi-broadcast"></i> Live', $matchRoute, ['class' => 'btn btn-danger btn-sm', 'encode' => false]) ?>
                                        <?php elseif ($fixture->status === Fixture::STATUS_FINISHED): ?>
                                            <div class="d-flex gap-1 justify-content-end">
                                                <?= Html::a(Yii::t('app', 'Report'), ['/fixture/view', 'id' => $fixture->id], ['class' => 'btn btn-outline-secondary btn-sm']) ?>
                                            </div>
                                        <?php else: ?>
                                            <?= Html::a(date('H:i', (int) $fixture->match_date), $matchRoute, ['class' => 'am-time-link', 'title' => Yii::t('app', 'Match details')]) ?>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php endif; ?>
    <?php endif; ?>

</div>
