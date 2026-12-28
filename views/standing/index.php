<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Competition $competition */
/** @var app\models\Competition[] $allComps */
/** @var app\models\Standing[] $standings */
/** @var int|null $myTeamId */
/** @var int $selectedSeason */
/** @var int[] $availableSeasons */

use yii\helpers\Html;
use yii\helpers\Url;

\app\assets\StandingIndexAsset::register($this);

$this->title = Yii::t('app', 'Standings') . ': ' . $competition->getLabel();
$this->params['breadcrumbs'][] = $this->title;
$crest = function (?\app\models\Team $club, int $width = 22, int $height = 25): string {
    if ($club === null) {
        return '';
    }

    static $id = 0;
    $id++;
    $clipLeft = 'stdShieldL' . $id;
    $clipRight = 'stdShieldR' . $id;
    $left = \app\models\Team::sanitizeHexColor($club->color_left ?? null, \app\models\Team::DEFAULT_COLOR_LEFT);
    $right = \app\models\Team::sanitizeHexColor($club->color_right ?? null, \app\models\Team::DEFAULT_COLOR_RIGHT);
    $letter = mb_substr($club->name, 0, 1);

    return '<svg width="' . $width . '" height="' . $height . '" viewBox="0 0 36 40" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">'
        . '<defs>'
        . '<clipPath id="' . $clipLeft . '"><rect x="0" y="0" width="18" height="40"/></clipPath>'
        . '<clipPath id="' . $clipRight . '"><rect x="18" y="0" width="18" height="40"/></clipPath>'
        . '</defs>'
        . '<path d="M18 2 L34 8 L34 22 Q34 34 18 39 Q2 34 2 22 L2 8 Z" fill="' . $left . '" clip-path="url(#' . $clipLeft . ')" opacity=".95"/>'
        . '<path d="M18 2 L34 8 L34 22 Q34 34 18 39 Q2 34 2 22 L2 8 Z" fill="' . $right . '" clip-path="url(#' . $clipRight . ')" opacity=".95"/>'
        . '<path d="M18 2 L34 8 L34 22 Q34 34 18 39 Q2 34 2 22 L2 8 Z" fill="none" stroke="rgba(255,255,255,.18)" stroke-width="1.2"/>'
        . '<path d="M18 5 L31 10 L31 22 Q31 32 18 37 Q5 32 5 22 L5 10 Z" fill="rgba(255,255,255,.08)"/>'
        . '<text x="18" y="24" text-anchor="middle" dominant-baseline="middle" fill="#fff" font-weight="900" font-size="13" font-family="system-ui">' . Html::encode($letter) . '</text>'
        . '</svg>';
};
?>

<div class="standing-index">
    <div class="d-flex align-items-center justify-content-between mb-4 flex-wrap gap-3">
        <div>
            <h1 class="mb-0 fw-black"><?= Html::encode($competition->getLabel()) ?></h1>
            <p class="text-muted-gm mb-0"><?= Yii::t('app', 'Season') ?> <?= $selectedSeason ?> · <?= count($standings) ?> <?= Yii::t('app', 'teams') ?></p>
        </div>
        <div class="d-flex gap-2 align-items-center flex-wrap">
            <?= Html::a('<i class="bi bi-stars"></i>', ['/hall-of-fame/index', 'kind' => 'league'], ['class' => 'btn btn-outline-gold btn-sm', 'title' => Yii::t('app', 'Hall of Fame')]) ?>
            <!-- Competition switcher -->
            <select data-gm-nav-param="competitionId" data-gm-nav-url="<?= Html::encode(Url::to(['/standing/index'])) ?>" aria-label="<?= Html::encode(Yii::t('app', 'Competition')) ?>"
                    style="background:rgba(255,255,255,.05);border:1px solid var(--border);color:#fff;border-radius:.6rem;padding:.4rem .75rem;font-size:.82rem">
                <?php foreach ($allComps as $c): ?>
                <option value="<?= $c->id ?>" <?= $c->id === $competition->id ? 'selected' : '' ?> style="background:#1e293b">
                    <?= Html::encode($c->getLabel()) ?>
                </option>
                <?php endforeach; ?>
            </select>
            <select data-gm-nav-param="season" data-gm-nav-url="<?= Html::encode(Url::to(['/standing/index', 'competitionId' => $competition->id])) ?>"
                    aria-label="<?= Html::encode(Yii::t('app', 'Season')) ?>"
                    style="background:rgba(255,255,255,.05);border:1px solid var(--border);color:#fff;border-radius:.6rem;padding:.4rem .75rem;font-size:.82rem">
                <?php foreach ($availableSeasons as $season): ?>
                    <option value="<?= $season ?>" <?= $season === $selectedSeason ? 'selected' : '' ?> style="background:#1e293b">
                        <?= Yii::t('app', 'Season') ?> <?= $season ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <?= Html::a('<i class="bi bi-calendar3"></i>', ['/fixture/index', 'season' => $selectedSeason], ['class' => 'btn btn-outline-gold btn-sm', 'encode' => false, 'title' => Yii::t('app', 'Calendar')]) ?>
        </div>
    </div>

    <div class="gm-card p-0 overflow-hidden">
        <div class="table-responsive">
            <table class="table-gm standing-table w-100 mb-0">
                <thead>
                    <tr class="standing-group-row">
                        <th class="name-cell std-grp-identity" colspan="2"></th>
                        <th class="std-grp-results" colspan="4"><?= Yii::t('app', 'Results') ?></th>
                        <th class="std-grp-goals" colspan="3"><?= Yii::t('app', 'Goals') ?></th>
                        <th class="std-grp-points" colspan="2"><?= Yii::t('app', 'Points & form') ?></th>
                    </tr>
                    <tr class="standing-field-row">
                        <th class="text-center name-cell std-pos-cell std-grp-identity"><?= Yii::t('app', 'Pos') ?></th>
                        <th class="name-cell std-team-cell std-grp-identity"><?= Yii::t('app', 'Team') ?></th>
                        <th class="text-center std-grp-results" title="<?= Yii::t('app', 'Played') ?>"><?= Yii::t('app', 'Played abbreviation') ?></th>
                        <th class="text-center std-grp-results" title="<?= Yii::t('app', 'Won') ?>"><?= Yii::t('app', 'Won abbreviation') ?></th>
                        <th class="text-center std-grp-results" title="<?= Yii::t('app', 'Drawn') ?>"><?= Yii::t('app', 'Drawn abbreviation') ?></th>
                        <th class="text-center std-grp-results" title="<?= Yii::t('app', 'Lost') ?>"><?= Yii::t('app', 'Lost abbreviation') ?></th>
                        <th class="text-center std-grp-goals" title="<?= Yii::t('app', 'Goals for') ?>"><?= Yii::t('app', 'Goals for abbreviation') ?></th>
                        <th class="text-center std-grp-goals" title="<?= Yii::t('app', 'Goals against') ?>"><?= Yii::t('app', 'Goals against abbreviation') ?></th>
                        <th class="text-center std-grp-goals" title="<?= Yii::t('app', 'Goal difference') ?>"><?= Yii::t('app', 'Goal difference abbreviation') ?></th>
                        <th class="text-center fw-bold text-gold std-grp-points" title="<?= Yii::t('app', 'Points') ?>"><?= Yii::t('app', 'Points abbreviation') ?></th>
                        <th class="text-center std-grp-points"><?= Yii::t('app', 'Form') ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php $tableStarted = \app\components\StandingsHelper::rowsStarted($standings); ?>
                    <?php foreach ($standings as $index => $row): ?>
                        <?php
                            $pos = $index + 1;
                            $isUserTeam = ($row->team_id === $myTeamId);
                            $rowClass = $isUserTeam ? 'class="standing-user-row"' : '';
                            
                            // Visual zones (example: 1st place promotion, last 3 relegation)
                            // Issue #75: before the first played match there is no position and no zone.
                            $posClass = '';
                            if ($tableStarted && $pos === 1) $posClass = 'border-start border-4 border-success';
                            if ($tableStarted && $pos > count($standings) - 3) $posClass = 'border-start border-4 border-danger';
                        ?>
                        <tr <?= $rowClass ?>>
                            <td class="text-center name-cell std-pos-cell std-grp-identity <?= $posClass ?>">
                                <span class="fw-bold <?= $tableStarted && $pos <= 3 ? 'text-gold' : 'text-white' ?>">
                                    <?= $tableStarted ? $pos : '—' ?>
                                </span>
                            </td>
                            <td class="name-cell std-team-cell std-grp-identity">
                                <div class="d-flex align-items-center">
                                    <span class="me-2" style="line-height:1"><?= $crest($row->team, 22, 25) ?></span>
                                    <span class="<?= $isUserTeam ? 'fw-bold text-gold' : 'text-white' ?>">
                                        <?= Html::a(Html::encode($row->team->name), ['/team/profile', 'id' => $row->team_id], ['class' => 'text-decoration-none', 'style' => 'color:inherit']) ?>
                                    </span>
                                    <?php if ($isUserTeam): ?>
                                        <span class="standing-you-badge ms-2"><?= Yii::t('app', 'YOU') ?></span>
                                    <?php endif; ?>
                                </div>
                            </td>
                            <td class="text-center std-grp-results"><?= $row->played ?></td>
                            <td class="text-center std-grp-results"><?= $row->won ?></td>
                            <td class="text-center std-grp-results"><?= $row->drawn ?></td>
                            <td class="text-center std-grp-results"><?= $row->lost ?></td>
                            <td class="text-center std-grp-goals text-muted-gm"><?= $row->goals_for ?></td>
                            <td class="text-center std-grp-goals text-muted-gm"><?= $row->goals_against ?></td>
                            <?php $gd = $row->goals_for - $row->goals_against; ?>
                            <td class="text-center std-grp-goals <?= $gd > 0 ? 'standing-gd-positive' : ($gd < 0 ? 'standing-gd-negative' : 'text-muted-gm') ?>">
                                <?= ($gd > 0 ? '+' : '') . $gd ?>
                            </td>
                            <td class="text-center fw-bold text-gold fs-5 std-grp-points">
                                <?= $row->points ?>
                            </td>
                            <td class="text-center std-grp-points">
                                <?php $form = $formByTeam[(int) $row->team_id] ?? []; ?>
                                <div class="d-flex gap-1 justify-content-center">
                                    <?php foreach ($form as $r): ?>
                                        <span style="display:inline-block;width:10px;height:10px;border-radius:50%;background:<?= $r === 'W' ? '#22c55e' : ($r === 'D' ? '#94a3b8' : '#ef4444') ?>"></span>
                                    <?php endforeach; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="mt-4 d-flex gap-4 small text-muted-gm">
        <div><span class="badge bg-success me-1" style="width: 10px; height: 10px; padding: 0;">&nbsp;</span> <?= Yii::t('app', 'Promotion / Playoff') ?></div>
        <div><span class="badge bg-danger me-1" style="width: 10px; height: 10px; padding: 0;">&nbsp;</span> <?= Yii::t('app', 'Relegation') ?></div>
    </div>
</div>
