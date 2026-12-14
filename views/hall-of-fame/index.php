<?php
declare(strict_types=1);

use app\assets\HallOfFameAsset;
use app\models\Team;
use yii\helpers\Html;
use yii\widgets\LinkPager;

/** @var yii\web\View $this */
/** @var app\models\HallOfFameSearch $filter */
/** @var array $series */
/** @var array|null $latest */
/** @var array $seasons */
/** @var yii\data\ActiveDataProvider $provider */
/** @var array $clubs */
/** @var array $countries */
$asset = HallOfFameAsset::register($this);
$this->title = Yii::t('app', 'Hall of Fame');
$this->params['breadcrumbs'][] = $this->title;
$kinds = ['league' => Yii::t('app', 'Leagues'), 'national' => Yii::t('app', 'National Cup'), 'champions' => Yii::t('app', 'Champions Cup')];
$options = [];
foreach ($series as $key => $item) { $options[$key] = $item['country_code'] . ' - ' . $item['competition_name']; }
$crest = static function (array $row): string {
    $left = Team::sanitizeHexColor($row['color_left'], Team::DEFAULT_COLOR_LEFT);
    $right = Team::sanitizeHexColor($row['color_right'], Team::DEFAULT_COLOR_RIGHT);
    return Html::tag('span', Html::encode(mb_substr($row['winner_name'], 0, 1)), ['class' => 'honour-crest',
        'style' => 'background:linear-gradient(90deg,' . $left . ' 50%,' . $right . ' 50%)', 'aria-hidden' => 'true']);
};
$clubName = static function (array $row): string {
    return $row['winner_team_id'] ? Html::a(Html::encode($row['winner_name']), ['/team/profile', 'id' => $row['winner_team_id']]) : Html::encode($row['winner_name']);
};
?>
<div class="honour-page">
    <h1><?= Html::encode($this->title) ?></h1>
    <nav class="honour-tabs" aria-label="<?= Html::encode(Yii::t('app', 'Competition')) ?>">
        <?php foreach ($kinds as $kind => $label): ?>
            <?= Html::a(Html::encode($label), ['/hall-of-fame/index', 'kind' => $kind], ['class' => $filter->kind === $kind ? 'active' : '', 'aria-current' => $filter->kind === $kind ? 'page' : null]) ?>
        <?php endforeach; ?>
    </nav>
    <?= Html::beginForm(['/hall-of-fame/index'], 'get', ['class' => 'honour-filters']) ?>
    <?= Html::hiddenInput('kind', $filter->kind) ?>
    <label><?= Yii::t('app', 'Country') ?><?= Html::dropDownList('country', $filter->country, array_combine($countries, $countries), ['prompt' => Yii::t('app', 'All'), 'class' => 'form-select']) ?></label>
    <?php if ($filter->kind === 'league'): ?>
        <label><?= Yii::t('app', 'Division') ?><?= Html::dropDownList('tier', $filter->tier, [1 => 'Serie A', 2 => 'Serie B', 3 => 'Serie C'], ['prompt' => Yii::t('app', 'All'), 'class' => 'form-select']) ?></label>
        <label><?= Yii::t('app', 'Group') ?><?= Html::input('number', 'group', $filter->group, ['class' => 'form-control', 'min' => 1, 'max' => 999]) ?></label>
    <?php endif; ?>
    <label><?= Yii::t('app', 'Competition') ?><?= Html::dropDownList('series', $filter->series, $options, ['prompt' => Yii::t('app', 'Choose competition'), 'class' => 'form-select']) ?></label>
    <?= Html::submitButton('<i class="bi bi-funnel"></i>', ['class' => 'btn btn-outline-gold', 'title' => Yii::t('app', 'Filter'), 'aria-label' => Yii::t('app', 'Filter')]) ?>
    <?= Html::endForm() ?>
    <?php if ($latest): ?>
    <section class="honour-gallery" aria-labelledby="champion-title">
        <div class="honour-stage" id="honour-stage" data-kind="<?= Html::encode($latest['source_kind']) ?>" data-tier="<?= (int) $latest['tier'] ?>">
            <img class="honour-fallback" src="<?= Html::encode($asset->baseUrl . '/trophy.png') ?>" alt="<?= Html::encode(Yii::t('app', 'Trophy')) ?>">
            <div class="honour-tools">
                <button type="button" id="trophy-motion" class="btn btn-outline-secondary" data-pause="<?= Html::encode(Yii::t('app', 'Pause rotation')) ?>" data-play="<?= Html::encode(Yii::t('app', 'Resume rotation')) ?>" title="<?= Html::encode(Yii::t('app', 'Pause rotation')) ?>" aria-label="<?= Html::encode(Yii::t('app', 'Pause rotation')) ?>" aria-pressed="false"><i class="bi bi-pause"></i></button>
                <button type="button" id="trophy-reset" class="btn btn-outline-secondary" title="<?= Html::encode(Yii::t('app', 'Reset view')) ?>" aria-label="<?= Html::encode(Yii::t('app', 'Reset view')) ?>"><i class="bi bi-arrow-counterclockwise"></i></button>
            </div>
        </div>
        <div class="honour-champion">
            <div class="text-muted-gm"><?= Yii::t('app', 'Latest champion') ?></div>
            <h2 id="champion-title"><?= Html::encode($latest['competition_name']) ?></h2>
            <div class="honour-winner"><?= $crest($latest) ?><strong><?= $clubName($latest) ?></strong></div>
            <div class="honour-season"><?= Yii::t('app', 'Season') ?> <?= (int) $latest['season'] ?> <span><?= Html::encode($latest['country_code']) ?></span></div>
            <div class="honour-result"><?= $latest['points'] !== null ? (int) $latest['points'] . ' ' . Yii::t('app', 'Points') : Html::encode($latest['final_result']) ?></div>
        </div>
    </section>
    <section class="honour-history">
        <h2><?= Yii::t('app', 'Roll of honour') ?></h2>
        <?= Html::beginForm(['/hall-of-fame/index'], 'get', ['class' => 'honour-filters']) ?>
        <?php foreach (['kind', 'country', 'tier', 'group', 'series'] as $key): ?><?= Html::hiddenInput($key, $filter->$key) ?><?php endforeach; ?>
        <label><?= Yii::t('app', 'Season') ?><?= Html::dropDownList('season', $filter->season, array_combine($seasons, $seasons), ['prompt' => Yii::t('app', 'All'), 'class' => 'form-select']) ?></label>
        <label><?= Yii::t('app', 'Club') ?><?= Html::textInput('q', $filter->q, ['class' => 'form-control', 'maxlength' => 60]) ?></label>
        <label><?= Yii::t('app', 'Order') ?><?= Html::dropDownList('order', $filter->order, ['desc' => Yii::t('app', 'Newest first'), 'asc' => Yii::t('app', 'Oldest first')], ['class' => 'form-select']) ?></label>
        <?= Html::submitButton('<i class="bi bi-search"></i>', ['class' => 'btn btn-outline-gold', 'title' => Yii::t('app', 'Search'), 'aria-label' => Yii::t('app', 'Search')]) ?>
        <?= Html::endForm() ?>
        <div class="table-responsive"><table class="table honour-table"><thead><tr>
            <th><?= Yii::t('app', 'Season') ?></th><th><?= Yii::t('app', 'Winner') ?></th><th><?= Yii::t('app', 'Manager') ?></th><th><?= Yii::t('app', 'Points / final') ?></th>
        </tr></thead><tbody>
        <?php foreach ($provider->getModels() as $model): $row = $model->attributes; ?>
        <tr data-honour-id="<?= (int) $row['id'] ?>"><td><?= (int) $row['season'] ?></td>
            <td><?= $crest($row) ?> <?= $clubName($row) ?></td>
            <td class="text-muted-gm"><?= Html::encode($row['manager_name'] ?? Yii::t('app', 'Not recorded')) ?></td>
            <td><?= $row['points'] !== null ? (int) $row['points'] : Html::encode($row['final_result']) ?>
            <?php if ($row['source_kind'] === 'league' && $row['competition_id'] && \app\models\StandingArchive::find()->where(['competition_id' => $row['competition_id'], 'season' => $row['season']])->exists()): ?>
                <?= Html::a('<i class="bi bi-list-ol"></i>', ['/standing/index', 'competitionId' => $row['competition_id'], 'season' => $row['season']], ['title' => Yii::t('app', 'Standings')]) ?>
            <?php elseif ($row['fixture_id']): ?>
                <?= Html::a('<i class="bi bi-play-circle"></i>', ['/fixture/replay', 'id' => $row['fixture_id']], ['title' => Yii::t('app', 'Final')]) ?>
            <?php endif; ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$provider->getCount()): ?><tr><td colspan="4"><?= Yii::t('app', 'No results.') ?></td></tr><?php endif; ?>
        </tbody></table></div>
        <?= LinkPager::widget(['pagination' => $provider->pagination]) ?>
    </section>
    <section class="honour-clubs"><h2><?= Yii::t('app', 'Club titles') ?></h2>
        <?php foreach ($clubs as $club): ?><div><span><?= Html::encode($club['winner_name']) ?></span><strong><?= (int) $club['titles'] ?></strong></div><?php endforeach; ?>
    </section>
    <?php else: ?>
        <p class="honour-empty"><?= Yii::t('app', 'No verified completed competitions yet.') ?></p>
    <?php endif; ?>
    <p class="text-muted-gm small mt-4"><?= Yii::t('app', 'Historical records without verifiable final results are not included. Older names and crests are captured at import time.') ?></p>
</div>
