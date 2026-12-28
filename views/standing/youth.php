<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Competition $competition */
/** @var app\models\Competition[] $allComps */
/** @var app\models\Standing[] $standings */
/** @var int|null $myTeamId */

use app\assets\StandingYouthAsset;
use yii\helpers\Html;
use yii\helpers\Url;

StandingYouthAsset::register($this);

$this->title = Yii::t('app', 'Standings') . ': ' . $competition->getYouthLabel();
$tableStarted = \app\components\StandingsHelper::rowsStarted($standings);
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

<div class="standing-index standing-youth">
    <div class="d-flex align-items-center justify-content-between mb-4 flex-wrap gap-3">
        <div>
            <h1 class="h3 mb-0 fw-black"><?= Html::encode($competition->getYouthLabel()) ?></h1>
            <p class="text-muted-gm mb-0"><?= Yii::t('app', 'Season') ?> <?= $competition->season ?> · <?= count($standings) ?> <?= Yii::t('app', 'teams') ?></p>
        </div>
        <div class="d-flex gap-2 align-items-center flex-wrap">
                <a href="<?= Url::to(['/academy/index']) ?>" class="btn btn-sm btn-outline-secondary">← <?= Yii::t('app', 'Academy') ?></a>
                <!-- Competition switcher -->
                <select class="sy-comp-select" aria-label="<?= Yii::t('app', 'Competition') ?>" data-gm-nav-param="competitionId" data-gm-nav-url="<?= Html::encode(Url::to(['/standing/youth'])) ?>">
                    <?php foreach ($allComps as $c): ?>
                        <option value="<?= $c->id ?>" <?= $c->id === $competition->id ? 'selected' : '' ?>>
                            <?= Html::encode($c->getYouthLabel()) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <?= Html::a('<i class="bi bi-trophy"></i>', ['/academy/matches'], ['class' => 'btn btn-outline-gold btn-sm', 'encode' => false, 'title' => Yii::t('app', 'Primavera League')]) ?>
            </div>
        </div>


    <div class="gm-card sy-table-card overflow-hidden">
        <div class="table-responsive">
            <table class="table-gm sy-table w-100 mb-0">
                <thead>
                    <tr class="sy-group-row d-none d-md-table-row">
                        <th colspan="2"></th>
                        <th colspan="4"><?= Yii::t('app', 'Results') ?></th>
                        <th colspan="3"><?= Yii::t('app', 'Goals') ?></th>
                        <th><?= Yii::t('app', 'Points') ?></th>
                    </tr>
                    <tr>
                        <th class="text-center" style="width: 60px;"><?= Yii::t('app', 'Pos') ?></th>
                        <th><?= Yii::t('app', 'Team') ?></th>
                        <th class="text-center" title="<?= Yii::t('app', 'Played') ?>"><?= Yii::t('app', 'Played abbreviation') ?></th>
                        <th class="text-center" title="<?= Yii::t('app', 'Won') ?>"><?= Yii::t('app', 'Won abbreviation') ?></th>
                        <th class="text-center" title="<?= Yii::t('app', 'Drawn') ?>"><?= Yii::t('app', 'Drawn abbreviation') ?></th>
                        <th class="text-center" title="<?= Yii::t('app', 'Lost') ?>"><?= Yii::t('app', 'Lost abbreviation') ?></th>
                        <th class="text-center d-none d-md-table-cell" title="<?= Yii::t('app', 'Goals for') ?>"><?= Yii::t('app', 'Goals for abbreviation') ?></th>
                        <th class="text-center d-none d-md-table-cell" title="<?= Yii::t('app', 'Goals against') ?>"><?= Yii::t('app', 'Goals against abbreviation') ?></th>
                        <th class="text-center" title="<?= Yii::t('app', 'Goal difference') ?>"><?= Yii::t('app', 'Goal difference abbreviation') ?></th>
                        <th class="text-center fw-bold text-gold" title="<?= Yii::t('app', 'Points') ?>"><?= Yii::t('app', 'Points abbreviation') ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($standings as $index => $row): ?>
                        <?php
                        $pos = $index + 1;
                        $isUserTeam = ($row->team_id === $myTeamId);
                        ?>
                        <tr class="<?= $isUserTeam ? 'my-team' : '' ?>">
                            <td class="text-center">
                                <span class="fw-bold <?= $tableStarted && $pos <= 3 ? 'text-gold' : 'text-white' ?>">
                                    <?= $tableStarted ? $pos : '—' ?>
                                </span>
                            </td>
                            <td>
                                <div class="d-flex align-items-center">
                                    <span class="me-2" style="line-height:1"><?= $crest($row->team, 22, 25) ?></span>
                                    <span class="<?= $isUserTeam ? 'fw-bold text-gold' : 'text-white' ?>">
                                        <?= Html::a(Html::encode($row->team->name), ['/team/profile', 'id' => $row->team_id], ['class' => 'text-decoration-none', 'style' => 'color:inherit']) ?>
                                    </span>
                                    <?php if ($isUserTeam): ?>
                                        <span class="sy-you ms-2"><?= Yii::t('app', 'YOU') ?></span>
                                    <?php endif; ?>
                                </div>
                            </td>
                            <td class="text-center"><?= $row->played ?></td>
                            <td class="text-center"><?= $row->won ?></td>
                            <td class="text-center"><?= $row->drawn ?></td>
                            <td class="text-center"><?= $row->lost ?></td>
                            <td class="text-center d-none d-md-table-cell text-muted-gm"><?= $row->goals_for ?></td>
                            <td class="text-center d-none d-md-table-cell text-muted-gm"><?= $row->goals_against ?></td>
                            <?php $gd = $row->goals_for - $row->goals_against; ?>
                            <td class="text-center <?= $gd > 0 ? 'text-success' : ($gd < 0 ? 'text-danger' : 'text-muted-gm') ?>">
                                <?= ($gd > 0 ? '+' : '') . $gd ?>
                            </td>
                            <td class="text-center fw-bold text-gold sy-points">
                                <?= $row->points ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
