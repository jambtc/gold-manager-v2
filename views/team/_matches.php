<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Team $team */
/** @var app\models\ClubFixturesSearch $filters */
/** @var yii\data\ActiveDataProvider $provider */

use app\components\FixtureViewHelper;
use app\models\Competition;
use app\models\Fixture;
use yii\helpers\Html;
use yii\widgets\LinkPager;

$types = ['all' => Yii::t('app', 'All'), 'league' => Yii::t('app', 'League'),
    'cup' => Yii::t('app', 'Cups'), 'friendly' => Yii::t('app', 'Friendlies'),
    'playoff' => Yii::t('app', 'Playoff'), 'youth' => Yii::t('app', 'Youth matches')];
$statuses = ['all' => Yii::t('app', 'All'), 'scheduled' => Yii::t('app', 'Scheduled'),
    'playing' => Yii::t('app', 'LIVE'), 'finished' => Yii::t('app', 'Played')];
$seasons = [];
foreach ($filters->seasons as $season) {
    $seasons[$season] = Yii::t('app', 'Season {season}', ['season' => $season]);
}
?>
<style>
#club-matches .pagination { gap: .25rem; list-style: none; padding: 0; }
#club-matches .pagination li > a, #club-matches .pagination li > span {
    display: block; padding: .35rem .65rem; border: 1px solid var(--border); border-radius: 4px;
}
#club-matches .pagination .active > a { color: var(--gold); border-color: var(--gold); }
@media (max-width: 767.98px) {
    #club-matches table, #club-matches tbody { display: block; width: 100%; }
    #club-matches thead { display: none; }
    #club-matches tbody tr {
        display: grid; grid-template-columns: minmax(0, 1fr) 64px minmax(0, 1fr);
        gap: .25rem; padding: .75rem 0; border-bottom: 1px solid var(--border);
    }
    #club-matches tbody td { border: 0; padding: .15rem; min-width: 0; overflow-wrap: anywhere; }
    #club-matches tbody td:nth-child(1), #club-matches tbody td:nth-child(2) { grid-column: 1 / -1; }
    #club-matches tbody td:nth-child(2) { color: var(--text-secondary); }
    #club-matches tbody td:nth-child(5) { text-align: right; }
    #club-matches tbody td:nth-child(7) { grid-column: 2 / -1; }
}
</style>
<section id="club-matches" class="mt-4" style="scroll-margin-top:90px" aria-labelledby="club-matches-title">
    <h2 id="club-matches-title" class="h4 mb-3"><?= Html::encode(Yii::t('app', 'Club matches')) ?></h2>
    <?= Html::beginForm(['/team/profile', 'id' => (int) $team->id], 'get', ['class' => 'row g-2 align-items-end mb-3']) ?>
        <div class="col-6 col-md-3">
            <?= Html::label(Yii::t('app', 'Season'), 'club-match-season', ['class' => 'form-label small']) ?>
            <?= Html::dropDownList('season', $filters->season, $seasons, ['id' => 'club-match-season', 'class' => 'form-select']) ?>
        </div>
        <div class="col-6 col-md-3">
            <?= Html::label(Yii::t('app', 'Competition'), 'club-match-type', ['class' => 'form-label small']) ?>
            <?= Html::dropDownList('type', $filters->type, $types, ['id' => 'club-match-type', 'class' => 'form-select']) ?>
        </div>
        <div class="col-6 col-md-3">
            <?= Html::label(Yii::t('app', 'Status'), 'club-match-status', ['class' => 'form-label small']) ?>
            <?= Html::dropDownList('status', $filters->status, $statuses, ['id' => 'club-match-status', 'class' => 'form-select']) ?>
        </div>
        <div class="col-6 col-md-3">
            <?= Html::submitButton('<i class="bi bi-funnel me-1" aria-hidden="true"></i>' . Html::encode(Yii::t('app', 'Apply')), ['class' => 'btn btn-outline-gold']) ?>
        </div>
    <?= Html::endForm() ?>
    <?php if ($provider->getTotalCount() === 0): ?>
        <p class="text-muted-gm py-3"><?= Html::encode(Yii::t('app', 'No club matches match these filters.')) ?></p>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table team-table align-middle small" data-club-matches>
                <thead><tr>
                    <th><?= Yii::t('app', 'Time') ?></th>
                    <th><?= Yii::t('app', 'Competition') ?></th>
                    <th><?= Yii::t('app', 'Home') ?></th>
                    <th class="text-center"><?= Yii::t('app', 'Result') ?></th>
                    <th><?= Yii::t('app', 'Away') ?></th>
                    <th><?= Yii::t('app', 'Status') ?></th>
                    <th><span class="visually-hidden"><?= Yii::t('app', 'Actions') ?></span></th>
                </tr></thead>
                <tbody>
                <?php foreach ($provider->getModels() as $fixture): ?>
                    <?php
                    /** @var Fixture $fixture */
                    $finished = (int) $fixture->status === Fixture::STATUS_FINISHED;
                    $live = (int) $fixture->status === Fixture::STATUS_PLAYING;
                    $youth = $fixture->competition->type === Competition::TYPE_YOUTH;
                    ?>
                    <tr data-fixture-id="<?= (int) $fixture->id ?>">
                        <td class="text-nowrap text-muted-gm"><?= Html::encode(Yii::$app->formatter->asDatetime((int) $fixture->match_date, 'php:d/m/Y H:i')) ?></td>
                        <td><?= Html::encode(FixtureViewHelper::competitionLabel($fixture)) ?></td>
                        <?php foreach (['home', 'away'] as $side): ?>
                            <?php if ($side === 'away'): ?>
                                <td class="text-center text-nowrap fw-bold">
                                    <?= $finished || $live ? (int) $fixture->home_score . '–' . (int) $fixture->away_score : 'vs' ?>
                                    <?php if ($fixture->home_penalties !== null && $fixture->away_penalties !== null): ?>
                                        <small class="d-block text-muted-gm"><?= Html::encode(Yii::t('app', 'Penalties {home}-{away}', ['home' => (int) $fixture->home_penalties, 'away' => (int) $fixture->away_penalties])) ?></small>
                                    <?php endif; ?>
                                </td>
                            <?php endif; ?>
                            <?php $club = $side === 'home' ? $fixture->homeTeam : $fixture->awayTeam; ?>
                            <td><?= Html::a(Html::encode($club->name), ['/team/profile', 'id' => (int) $club->id], ['class' => (int) $club->id === (int) $team->id ? 'text-gold fw-bold text-decoration-none' : 'text-white text-decoration-none']) ?></td>
                        <?php endforeach; ?>
                        <td><span class="badge <?= $live ? 'bg-danger' : 'bg-secondary' ?>"><?= Html::encode($statuses[$finished ? 'finished' : ($live ? 'playing' : 'scheduled')]) ?></span></td>
                        <td>
                            <div class="d-flex gap-1 justify-content-end">
                                <?= Html::a(Html::encode(Yii::t('app', $finished ? 'Report' : ($live ? 'LIVE' : 'Details'))), $finished || $youth ? ['/fixture/view', 'id' => (int) $fixture->id] : FixtureViewHelper::primaryMatchRoute($fixture), ['class' => 'btn btn-sm btn-outline-secondary']) ?>
                                <?php if ($finished && !$youth): ?>
                                    <?= Html::a('<i class="bi bi-play-circle" aria-hidden="true"></i>', ['/fixture/replay', 'id' => (int) $fixture->id], ['class' => 'btn btn-sm btn-outline-gold', 'title' => Yii::t('app', 'Replay'), 'aria-label' => Yii::t('app', 'Replay')]) ?>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?= LinkPager::widget(['pagination' => $provider->pagination, 'options' => ['class' => 'pagination flex-wrap']]) ?>
    <?php endif; ?>
</section>
