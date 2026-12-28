<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var array<int,array<string,mixed>> $rows */
/** @var int $season */
/** @var int|null $tier */
/** @var array<int,string> $tierOptions */
/** @var int[] $allSeasons */
/** @var string $country */

use app\components\CountryContext;
use app\components\UiIconHelper;
use yii\helpers\Html;
use yii\helpers\Url;

\app\assets\StatsRankingAsset::register($this);

$this->title = Yii::t('app', 'Goalkeeper Statistics');
$this->params['breadcrumbs'][] = $this->title;

$baseUrl = Url::to(['/stats/keepers']);
?>

<div class="stats-keepers stats-ranking">
    <?php $selStyle = 'background:rgba(255,255,255,.05);border:1px solid var(--border);color:#fff;border-radius:.6rem;padding:.4rem .75rem;font-size:.82rem';
    $qp = ['season' => $season, 'tier' => $tier, 'country' => $country]; ?>
    <div class="d-flex align-items-center justify-content-between mb-3 flex-wrap gap-2">
        <div>
            <h1 class="mb-0 fw-black"><?= Yii::t('app', 'Statistics') ?></h1>
            <p class="text-muted-gm mb-0"><?= Yii::t('app', 'Season') ?> <?= $season ?></p>
        </div>
        <div class="d-flex gap-2 align-items-center flex-wrap">
            <select data-gm-nav-param="season" data-gm-nav-url="<?= Html::encode($baseUrl . '?' . http_build_query(['tier' => $tier === null ? '' : (int) $tier, 'country' => $country])) ?>" aria-label="<?= Html::encode(Yii::t('app', 'Season')) ?>" style="<?= $selStyle ?>">
                <?php foreach ($allSeasons as $s): ?>
                    <option value="<?= $s ?>" <?= $s === $season ? 'selected' : '' ?> style="background:#1e293b"><?= Yii::t('app', 'Season') ?> <?= $s ?></option>
                <?php endforeach; ?>
            </select>
            <select data-gm-nav-param="tier" aria-label="<?= Html::encode(Yii::t('app', 'Division')) ?>" data-gm-nav-url="<?= Html::encode($baseUrl . '?' . http_build_query(['season' => $season, 'country' => $country])) ?>" style="<?= $selStyle ?>">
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
        <li class="nav-item"><?= Html::a(Yii::t('app', 'Goalkeepers'), ['/stats/keepers'] + $qp, ['class' => 'nav-link active']) ?></li>
        <li class="nav-item"><?= Html::a(Yii::t('app', 'Teams'), ['/stats/teams'] + $qp, ['class' => 'nav-link']) ?></li>
        <li class="nav-item"><?= Html::a(Yii::t('app', 'Compare'), ['/stats/compare'] + $qp, ['class' => 'nav-link']) ?></li>
    </ul>

    <div class="gm-card p-0 overflow-hidden">
        <div class="table-responsive">
            <table class="table-gm stats-ranking-table w-100 mb-0">
                <thead>
                    <tr>
                        <th class="text-center" style="width:56px">#</th>
                        <th><?= Yii::t('app', 'Goalkeeper') ?></th>
                        <th><?= Yii::t('app', 'Team') ?></th>
                        <th class="text-center"><?= Yii::t('app', 'Matches') ?></th>
                        <th class="text-center"><?= Yii::t('app', 'Min') ?></th>
                        <th class="text-center"><?= Yii::t('app', 'Sub goals') ?></th>
                        <th class="text-center"><?= Yii::t('app', 'Saves') ?></th>
                        <th class="text-center">CS</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($rows)): ?>
                        <tr>
                            <td colspan="8" class="text-center text-muted-gm py-4"><?= Yii::t('app', 'No data available.') ?></td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($rows as $i => $r): ?>
                            <tr>
                                <td class="text-center fw-bold <?= $i < 3 ? 'text-gold' : 'text-white' ?>"><?= $i + 1 ?></td>
                                <td>
                                    <?= UiIconHelper::renderPositionBadge((string) 'GK', true, 10, 'font-size:.7rem;padding:.14rem .34rem;margin-right:.35rem') ?>
                                    <?= Html::a(Html::encode((string) $r['player_name']), ['/player/view', 'id' => (int) $r['player_id'], 'back' => Url::current()], ['class' => 'text-white fw-semibold']) ?>
                                </td>
                                <td class="text-muted-gm"><?= Html::encode((string) $r['team_name']) ?></td>
                                <td class="text-center"><?= (int) $r['matches'] ?></td>
                                <td class="text-center"><?= (int) $r['minutes_played'] ?></td>
                                <td class="text-center"><?= (int) $r['goals_conceded'] ?></td>
                                <td class="text-center text-gold fw-bold"><?= (int) $r['saves'] ?></td>
                                <td class="text-center text-gold fw-bold"><?= (int) $r['clean_sheets'] ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>