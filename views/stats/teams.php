<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Standing[] $rows */
/** @var int $season */
/** @var int|null $tier */
/** @var array<int,string> $tierOptions */
/** @var int[] $allSeasons */
/** @var int|null $myTeamId */
/** @var string $country */
/** @var array<int,array<int,array<string,int>>> $teamStatistics */

use app\components\CountryContext;
use yii\helpers\Html;
use yii\helpers\Url;

\app\assets\StatsTeamsAsset::register($this);

$this->title = Yii::t('app', 'Statistics');
$this->params['breadcrumbs'][] = $this->title;

$baseUrl = Url::to(['/stats/teams']);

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

$qp = ['season' => $season, 'tier' => $tier, 'country' => $country];
$selStyle = 'background:rgba(255,255,255,.05);border:1px solid var(--border);color:#fff;border-radius:.6rem;padding:.4rem .75rem;font-size:.82rem';
?>

<div class="stats-team">
    <div class="d-flex align-items-center justify-content-between mb-3 flex-wrap gap-2">
        <div>
            <h1 class="mb-0 fw-black"><?= Yii::t('app', 'Statistics') ?></h1>
            <p class="text-muted-gm mb-0"><?= Yii::t('app', 'Season') ?> <?= $season ?></p>
        </div>
        <div class="d-flex gap-2 align-items-center">
            <select data-gm-nav-param="season" data-gm-nav-url="<?= Html::encode($baseUrl . '?' . http_build_query(['tier' => $tier === null ? '' : (int) $tier])) ?>" aria-label="<?= Html::encode(Yii::t('app', 'Season')) ?>"
                style="background:rgba(255,255,255,.05);border:1px solid var(--border);color:#fff;border-radius:.6rem;padding:.4rem .75rem;font-size:.82rem">
                <?php foreach ($allSeasons as $s): ?>
                    <option value="<?= $s ?>" <?= $s === $season ? 'selected' : '' ?> style="background:#1e293b"><?= Yii::t('app', 'Season') ?> <?= $s ?></option>
                <?php endforeach; ?>
            </select>
            <select data-gm-nav-param="tier" aria-label="<?= Html::encode(Yii::t('app', 'Division')) ?>" data-gm-nav-url="<?= Html::encode($baseUrl . '?' . http_build_query(['season' => $season])) ?>"
                style="background:rgba(255,255,255,.05);border:1px solid var(--border);color:#fff;border-radius:.6rem;padding:.4rem .75rem;font-size:.82rem">
                <option value="" <?= $tier === null ? 'selected' : '' ?> style="background:#1e293b"><?= Yii::t('app', 'All divisions') ?></option>
                <?php foreach ($tierOptions as $k => $label): ?>
                    <option value="<?= $k ?>" <?= $tier === (int) $k ? 'selected' : '' ?> style="background:#1e293b"><?= Html::encode($label) ?></option>
                <?php endforeach; ?>
            </select>
            <select data-gm-nav-param="country" aria-label="<?= Html::encode(Yii::t('app', 'Country')) ?>" data-gm-nav-url="<?= Html::encode($baseUrl . '?' . http_build_query(['season' => $season, 'tier' => $tier === null ? '' : (int) $tier])) ?>" style="<?= $selStyle ?>">
                <option value="ALL" <?= $country === 'ALL' ? 'selected' : '' ?> style="background:#1e293b"><?= Yii::t('app', 'All countries') ?></option>
                <?php foreach (CountryContext::catalog() as $cc => $meta): ?>
                    <option value="<?= $cc ?>" <?= $country === $cc ? 'selected' : '' ?> style="background:#1e293b"><?= Html::encode($meta['label']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
    </div>

    <ul class="nav nav-tabs stats-tabs mb-4">
        <li class="nav-item"><?= Html::a(Yii::t('app', 'Scorers'), ['/stats/scorers'] + $qp, ['class' => 'nav-link']) ?></li>
        <li class="nav-item"><?= Html::a(Yii::t('app', 'Assists'), ['/stats/assists'] + $qp, ['class' => 'nav-link']) ?></li>
        <li class="nav-item"><?= Html::a(Yii::t('app', 'Goalkeepers'), ['/stats/keepers'] + $qp, ['class' => 'nav-link']) ?></li>
        <li class="nav-item"><?= Html::a(Yii::t('app', 'Teams'), ['/stats/teams'] + $qp, ['class' => 'nav-link active']) ?></li>
        <li class="nav-item"><?= Html::a(Yii::t('app', 'Compare'), ['/stats/compare'] + $qp, ['class' => 'nav-link']) ?></li>
    </ul>

    <div class="gm-card p-0 overflow-hidden">
        <div class="table-responsive">
            <table class="table-gm stats-team-table w-100 mb-0">
                <thead>
                    <tr class="stats-group-row">
                        <th class="name-cell st-grp-identity" colspan="2"></th>
                        <th class="st-grp-results" colspan="4"><?= Yii::t('app', 'Results') ?></th>
                        <th class="st-grp-goals" colspan="2"><?= Yii::t('app', 'Goals') ?></th>
                        <th class="st-grp-penalties" colspan="2"><?= Yii::t('app', 'Penalties') ?></th>
                        <th class="st-grp-points" colspan="2"><?= Yii::t('app', 'Clean sheets & points') ?></th>
                    </tr>
                    <tr class="stats-field-row">
                        <th class="text-center name-cell st-grp-identity" style="width: 60px;"><?= Yii::t('app', 'Pos') ?></th>
                        <th class="name-cell st-grp-identity"><?= Yii::t('app', 'Team') ?></th>
                        <th class="text-center st-grp-results" title="<?= Yii::t('app', 'Played') ?>"><?= Yii::t('app', 'Played abbreviation') ?></th>
                        <th class="text-center st-grp-results" title="<?= Yii::t('app', 'Won') ?>"><?= Yii::t('app', 'Won abbreviation') ?></th>
                        <th class="text-center st-grp-results" title="<?= Yii::t('app', 'Drawn') ?>"><?= Yii::t('app', 'Drawn abbreviation') ?></th>
                        <th class="text-center st-grp-results" title="<?= Yii::t('app', 'Lost') ?>"><?= Yii::t('app', 'Lost abbreviation') ?></th>
                        <th class="text-center st-grp-goals" title="<?= Yii::t('app', 'Goals for') ?>"><?= Yii::t('app', 'Goals for abbreviation') ?></th>
                        <th class="text-center st-grp-goals" title="<?= Yii::t('app', 'Goals against') ?>"><?= Yii::t('app', 'Goals against abbreviation') ?></th>
                        <th class="text-center st-grp-penalties" title="<?= Yii::t('app', 'Penalty goals scored') ?>"><?= Yii::t('app', 'Scored') ?></th>
                        <th class="text-center st-grp-penalties" title="<?= Yii::t('app', 'Penalty goals conceded') ?>"><?= Yii::t('app', 'Conceded') ?></th>
                        <th class="text-center st-grp-points" title="<?= Yii::t('app', 'Clean sheets') ?>"><?= Yii::t('app', 'Clean sheets abbreviation') ?></th>
                        <th class="text-center text-gold st-grp-points" title="<?= Yii::t('app', 'Points') ?>"><?= Yii::t('app', 'Points abbreviation') ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($rows)): ?>
                        <tr>
                            <td colspan="12" class="text-center text-muted-gm py-4"><?= Yii::t('app', 'No data available.') ?></td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($rows as $index => $r): ?>
                            <?php
                                $pos = $index + 1;
                                $metrics = $teamStatistics[(int) $r->competition_id][(int) $r->team_id] ?? [];
                                $completeMetrics = (int) ($metrics['played'] ?? 0) === (int) $r->played;
                                $isUserTeam = ($r->team_id === $myTeamId);
                                $rowClass = $isUserTeam ? 'class="stats-user-row"' : '';

                                // Visual zones (example: 1st place promotion, last 3 relegation)
                                $posClass = '';
                                if ($pos === 1) $posClass = 'border-start border-4 border-success';
                            ?>
                            <tr <?= $rowClass ?>>
                                <td class="text-center name-cell st-grp-identity <?= $posClass ?>">
                                    <span class="fw-bold <?= $pos <= 3 ? 'text-gold' : 'text-white' ?>">
                                        <?= $pos ?>
                                    </span>
                                </td>
                                <td class="name-cell st-grp-identity">
                                    <div class="d-flex align-items-center">
                                        <span class="me-2" style="line-height:1"><?= $crest($r->team, 22, 25) ?></span>
                                        <span class="<?= $isUserTeam ? 'fw-bold text-gold' : 'text-white' ?>">
                                            <?= Html::a(Html::encode($r->team->name), ['/team/profile', 'id' => $r->team_id], ['class' => 'text-decoration-none', 'style' => 'color:inherit']) ?>
                                        </span>
                                        <?php if ($isUserTeam): ?>
                                            <span class="stats-you-badge ms-2"><?= Yii::t('app', 'YOU') ?></span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td class="text-center st-grp-results"><?= (int) $r->played ?></td>
                                <td class="text-center st-grp-results"><?= (int) $r->won ?></td>
                                <td class="text-center st-grp-results"><?= (int) $r->drawn ?></td>
                                <td class="text-center st-grp-results"><?= (int) $r->lost ?></td>
                                <td class="text-center st-grp-goals"><?= (int) $r->goals_for ?></td>
                                <td class="text-center st-grp-goals"><?= (int) $r->goals_against ?></td>
                                <td class="text-center st-grp-penalties"><?= $completeMetrics ? (int) ($metrics['penalties_for'] ?? 0) : '-' ?></td>
                                <td class="text-center st-grp-penalties"><?= $completeMetrics ? (int) ($metrics['penalties_against'] ?? 0) : '-' ?></td>
                                <td class="text-center text-gold fw-bold st-grp-points"><?= $completeMetrics ? (int) ($metrics['clean_sheets'] ?? 0) : '-' ?></td>
                                <td class="text-center text-gold fw-bold st-grp-points"><?= (int) $r->points ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
