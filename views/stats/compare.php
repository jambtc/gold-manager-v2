<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var int $season */
/** @var int|null $tier */
/** @var array<int,string> $tierOptions */
/** @var int[] $allSeasons */
/** @var string $country */
/** @var string $window */
/** @var string $venue */
/** @var app\models\Team|null $teamA */
/** @var app\models\Team|null $teamB */
/** @var array<int,array{id:int,name:string}> $teamOptions */
/** @var array|null $comparisonA */
/** @var array|null $comparisonB */

use app\components\CountryContext;
use app\components\TeamComparisonStatsService;
use app\models\Team;
use yii\helpers\Html;
use yii\helpers\Url;

\app\assets\StatsCompareAsset::register($this);

$this->title = Yii::t('app', 'Statistics');
$this->params['breadcrumbs'][] = $this->title;

$baseUrl = Url::to(['/stats/teams']);
$selStyle = 'background:rgba(255,255,255,.05);border:1px solid var(--border);color:#fff;border-radius:.6rem;padding:.4rem .75rem;font-size:.82rem';

$qp = ['season' => $season, 'tier' => $tier, 'country' => $country];

$windowLabels = [
    TeamComparisonStatsService::WINDOW_LAST_5 => Yii::t('app', 'Last 5'),
    TeamComparisonStatsService::WINDOW_LAST_10 => Yii::t('app', 'Last 10'),
    TeamComparisonStatsService::WINDOW_LAST_20 => Yii::t('app', 'Last 20'),
    TeamComparisonStatsService::WINDOW_SEASON => Yii::t('app', 'Full season'),
];
$venueLabels = [
    TeamComparisonStatsService::VENUE_BOTH => Yii::t('app', 'Home & Away'),
    TeamComparisonStatsService::VENUE_HOME => Yii::t('app', 'Home only'),
    TeamComparisonStatsService::VENUE_AWAY => Yii::t('app', 'Away only'),
];

// Resolve opponent names for the raw fixture rows of both panels in one batch.
$opponentIds = [];
foreach ([$comparisonA, $comparisonB] as $comparison) {
    if ($comparison === null) {
        continue;
    }
    foreach ($comparison['fixtures'] as $row) {
        $opponentIds[] = $row['opponent_id'];
    }
}
$opponentNames = $opponentIds !== []
    ? Team::find()->where(['id' => array_unique($opponentIds)])->select(['id', 'name'])->indexBy('id')->column()
    : [];

$renderPanel = function (?\app\models\Team $team, ?array $comparison) use ($opponentNames): string {
    if ($team === null) {
        return '<div class="gm-card text-center text-muted-gm py-5">' . Html::encode(Yii::t('app', 'No team selected.')) . '</div>';
    }

    $sample = $comparison['sample'];
    $results = $comparison['results'];
    $shots = $comparison['shots'];

    $out = '<div class="gm-card">';
    $out .= '<h3 class="h6 text-white fw-bold mb-1">' . Html::encode($team->name) . '</h3>';
    $out .= '<p class="text-muted-gm small mb-3">'
        . Html::encode(Yii::t('app', '{used} of {requested} requested fixtures used', [
            'used' => $sample['used'],
            'requested' => $sample['requested'],
        ]))
        . ($sample['label'] === 'limited' ? ' &middot; <span class="text-warning">' . Html::encode(Yii::t('app', 'Limited sample')) . '</span>' : '')
        . ($sample['label'] === 'extended' ? ' &middot; <span class="text-success">' . Html::encode(Yii::t('app', 'Extended sample')) . '</span>' : '')
        . '</p>';

    if (!$sample['reliable']) {
        $out .= '<div class="alert alert-warning py-2 px-3 small mb-3">'
            . Html::encode(Yii::t('app', 'Fewer than 3 fixtures: no aggregate rate is published. Raw fixtures are listed below.'))
            . '</div>';
    } else {
        $out .= '<h4 class="h6 text-gold mb-2">' . Html::encode(Yii::t('app', 'Results')) . '</h4>';
        $out .= '<ul class="attribute-list mb-3">';
        $out .= '<li><span class="text-muted-gm">' . Html::encode(Yii::t('app', 'Points per game')) . '</span><span class="text-white fw-bold">' . $results['points_per_game'] . '</span></li>';
        $out .= '<li><span class="text-muted-gm">' . Html::encode(Yii::t('app', 'Goals for / game')) . '</span><span class="text-white fw-bold">' . $results['goals_for_per_game'] . ' (' . $results['goals_for'] . ')</span></li>';
        $out .= '<li><span class="text-muted-gm">' . Html::encode(Yii::t('app', 'Goals against / game')) . '</span><span class="text-white fw-bold">' . $results['goals_against_per_game'] . ' (' . $results['goals_against'] . ')</span></li>';
        $out .= '<li><span class="text-muted-gm">' . Html::encode(Yii::t('app', 'Clean sheets')) . '</span><span class="text-white fw-bold">' . $results['clean_sheets'] . '/' . $results['played'] . ' (' . round($results['clean_sheet_rate'] * 100) . '%)</span></li>';
        $out .= '<li><span class="text-muted-gm">' . Html::encode(Yii::t('app', 'Games without scoring')) . '</span><span class="text-white fw-bold">' . $results['scoreless_games'] . '/' . $results['played'] . ' (' . round($results['scoreless_rate'] * 100) . '%)</span></li>';
        $out .= '</ul>';

        $out .= '<h4 class="h6 text-gold mb-2">' . Html::encode(Yii::t('app', 'Shots')) . '</h4>';
        if ($shots['coverage']['covered'] === 0) {
            $out .= '<p class="small text-muted-gm mb-3">' . Html::encode(Yii::t('app', 'No shot event data logged for these fixtures.')) . '</p>';
        } else {
            $covNote = $shots['coverage']['covered'] < $shots['coverage']['total']
                ? ' &middot; <span class="text-warning">' . Html::encode(Yii::t('app', 'Event data covers {covered}/{total} fixtures', [
                    'covered' => $shots['coverage']['covered'],
                    'total' => $shots['coverage']['total'],
                ])) . '</span>'
                : '';
            $out .= '<p class="small text-muted-gm mb-2">' . Html::encode(Yii::t('app', 'Based on {covered} covered fixtures', ['covered' => $shots['coverage']['covered']])) . $covNote . '</p>';
            $out .= '<ul class="attribute-list mb-3">';
            $out .= '<li><span class="text-muted-gm">' . Html::encode(Yii::t('app', 'Shots')) . '</span><span class="text-white fw-bold">' . $shots['attempts'] . '</span></li>';
            $out .= '<li><span class="text-muted-gm">' . Html::encode(Yii::t('app', 'On target')) . '</span><span class="text-white fw-bold">' . $shots['on_target'] . '</span></li>';
            $out .= '<li><span class="text-muted-gm">' . Html::encode(Yii::t('app', 'Near misses')) . '</span><span class="text-white fw-bold">' . $shots['near_misses'] . '</span></li>';
            $out .= '<li><span class="text-muted-gm">' . Html::encode(Yii::t('app', 'Precision')) . '</span><span class="text-white fw-bold">' . ($shots['precision'] !== null ? round($shots['precision'] * 100) . '%' : Html::encode(Yii::t('app', 'N/A'))) . '</span></li>';
            $out .= '<li><span class="text-muted-gm">' . Html::encode(Yii::t('app', 'Conversion')) . '</span><span class="text-white fw-bold">' . ($shots['conversion'] !== null ? round($shots['conversion'] * 100) . '%' : Html::encode(Yii::t('app', 'N/A'))) . '</span></li>';
            $out .= '</ul>';
        }
    }

    $out .= '<h4 class="h6 text-gold mb-2">' . Html::encode(Yii::t('app', 'Fixtures in sample')) . '</h4>';
    $out .= '<div class="scouting-simple-list">';
    foreach ($comparison['fixtures'] as $row) {
        $opponent = $opponentNames[$row['opponent_id']] ?? ('#' . $row['opponent_id']);
        $venueLabel = $row['venue'] === 'home' ? Yii::t('app', 'Home') : Yii::t('app', 'Away');
        $out .= '<div><span>' . Html::encode(date('Y-m-d', $row['match_date'])) . ' (' . Html::encode((string) $venueLabel) . ') ' . Html::encode($opponent) . '</span>'
            . '<span class="text-muted-gm">' . $row['goals_for'] . '-' . $row['goals_against'] . '</span></div>';
    }
    $out .= '</div></div>';

    return $out;
};
?>

<div class="stats-team stats-compare">
    <div class="d-flex align-items-center justify-content-between mb-3 flex-wrap gap-2">
        <div>
            <h1 class="mb-0 fw-black"><?= Yii::t('app', 'Statistics') ?></h1>
            <p class="text-muted-gm mb-0"><?= Yii::t('app', 'Season') ?> <?= $season ?></p>
        </div>
        <div class="d-flex gap-2 align-items-center">
            <select data-gm-nav-param="season" data-gm-nav-url="<?= Html::encode($baseUrl . '?' . http_build_query(['tier' => $tier === null ? '' : (int) $tier])) ?>" aria-label="<?= Html::encode(Yii::t('app', 'Season')) ?>" style="<?= $selStyle ?>">
                <?php foreach ($allSeasons as $s): ?>
                    <option value="<?= $s ?>" <?= $s === $season ? 'selected' : '' ?> style="background:#1e293b"><?= Yii::t('app', 'Season') ?> <?= $s ?></option>
                <?php endforeach; ?>
            </select>
            <select data-gm-nav-param="tier" aria-label="<?= Html::encode(Yii::t('app', 'Division')) ?>" data-gm-nav-url="<?= Html::encode($baseUrl . '?' . http_build_query(['season' => $season])) ?>" style="<?= $selStyle ?>">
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
        <li class="nav-item"><?= Html::a(Yii::t('app', 'Teams'), ['/stats/teams'] + $qp, ['class' => 'nav-link']) ?></li>
        <li class="nav-item"><?= Html::a(Yii::t('app', 'Compare'), ['/stats/compare'] + $qp, ['class' => 'nav-link active']) ?></li>
    </ul>

    <form method="get" class="stats-compare-bar mb-4">
        <input type="hidden" name="season" value="<?= $season ?>">
        <input type="hidden" name="tier" value="<?= $tier === null ? '' : (int) $tier ?>">
        <input type="hidden" name="country" value="<?= Html::encode($country) ?>">
        <div class="stats-compare-field">
            <label for="stats-compare-team-a"><?= Yii::t('app', 'Team A') ?></label>
            <select id="stats-compare-team-a" name="team_a" data-gm-autosubmit style="<?= $selStyle ?>">
                <?php foreach ($teamOptions as $opt): ?>
                    <option value="<?= $opt['id'] ?>" <?= $teamA !== null && (int) $opt['id'] === (int) $teamA->id ? 'selected' : '' ?> style="background:#1e293b"><?= Html::encode($opt['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="stats-compare-field">
            <label for="stats-compare-team-b"><?= Yii::t('app', 'Team B') ?></label>
            <select id="stats-compare-team-b" name="team_b" data-gm-autosubmit style="<?= $selStyle ?>">
                <option value="" style="background:#1e293b"><?= Yii::t('app', 'None') ?></option>
                <?php foreach ($teamOptions as $opt): ?>
                    <option value="<?= $opt['id'] ?>" <?= $teamB !== null && (int) $opt['id'] === (int) $teamB->id ? 'selected' : '' ?> style="background:#1e293b"><?= Html::encode($opt['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="stats-compare-field">
            <label for="stats-compare-window"><?= Yii::t('app', 'Window') ?></label>
            <select id="stats-compare-window" name="window" data-gm-autosubmit style="<?= $selStyle ?>">
                <?php foreach ($windowLabels as $value => $label): ?>
                    <option value="<?= $value ?>" <?= $window === $value ? 'selected' : '' ?> style="background:#1e293b"><?= Html::encode($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="stats-compare-field">
            <label for="stats-compare-venue"><?= Yii::t('app', 'Venue') ?></label>
            <select id="stats-compare-venue" name="venue" data-gm-autosubmit style="<?= $selStyle ?>">
                <?php foreach ($venueLabels as $value => $label): ?>
                    <option value="<?= $value ?>" <?= $venue === $value ? 'selected' : '' ?> style="background:#1e293b"><?= Html::encode($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
    </form>

    <div class="row g-4">
        <div class="col-md-6"><?= $renderPanel($teamA, $comparisonA) ?></div>
        <div class="col-md-6"><?= $renderPanel($teamB, $comparisonB) ?></div>
    </div>
</div>
