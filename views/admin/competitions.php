<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var array<string,array{label:string}> $countries */
/** @var array{issues:array<int,mixed>,missing:array<int,mixed>} $integrity */
/** @var array<int,array<string,mixed>> $leagueCards */
/** @var array<string,array{label:string,has_teams:bool}> $pending */
/** @var array<int,array{type:string,n:string}> $typeCounts */

use yii\helpers\Html;
use yii\helpers\Url;

$this->title = Yii::t('app', 'Leagues');

$typeLabels = [
    'league'   => Yii::t('app', 'Leagues'),
    'cup'      => Yii::t('app', 'Cups'),
    'youth'    => Yii::t('app', 'Youth'),
    'friendly' => Yii::t('app', 'Friendlies'),
    'playoff'  => Yii::t('app', 'Playoffs'),
];

// SIP-0307 lot 13: cards grouped by country; a malformed league goes up into a red zone.
// The cards stay side by side on purpose: a league seeded with 29 matchdays instead of 30
// stayed invisible for two months when looked at one league at a time.
$byCountry = [];
$malformed = [];
foreach ($leagueCards as $c) {
    $byCountry[(string) $c['country']][] = $c;
    if (!$c['structural_ok']) {
        $malformed[] = $c;
    }
}
$missingClubs = count($integrity['missing']);
$integrityIssues = count($integrity['issues']);
?>
<div class="ad-head">
    <div>
        <h1><i class="bi bi-trophy" aria-hidden="true"></i><?= Html::encode(Yii::t('app', 'Leagues')) ?></h1>
        <p><?= Html::encode(Yii::t('app', 'The state of the world, all together: a malformed league stands out only when seen side by side.')) ?></p>
    </div>
</div>

<?php if ($malformed !== [] || $integrityIssues > 0 || $missingClubs > 0): ?>
<section class="ad-attn red" aria-labelledby="ad-cmp-attn">
    <h2 id="ad-cmp-attn"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> <?= Html::encode(Yii::t('app', 'To check')) ?></h2>
    <ul class="ad-attn-list">
        <?php foreach ($malformed as $c): ?>
        <li>
            <span class="n red">1</span>
            <span class="t"><?= Html::encode($c['country'] . ' · ' . $c['name'] . ': ' . Yii::t('app', 'Malformed')) ?>
                <small><?= Html::encode(Yii::t('app', 'A double round-robin owes {ef} fixtures: this league has {f}. Some teams play fewer matches than others.', [
                    'ef' => $c['expected'], 'f' => $c['fixtures'],
                ])) ?></small></span>
            <a class="ad-btn-mini gold" href="#lg-<?= (int) $c['id'] ?>"><?= Html::encode(Yii::t('app', 'Go')) ?></a>
        </li>
        <?php endforeach; ?>
        <?php if ($integrityIssues > 0 || $missingClubs > 0): ?>
        <li>
            <span class="n amber"><?= $integrityIssues + $missingClubs ?></span>
            <span class="t"><?= Html::encode(Yii::t('app', 'Leagues to review: {n}. Unassigned clubs: {m}.', ['n' => $integrityIssues, 'm' => $missingClubs])) ?>
                <small><?= Html::encode(Yii::t('app', 'Details in Standings health')) ?></small></span>
            <a class="ad-btn-mini" href="<?= Url::to(['/admin/standing-health']) ?>"><?= Html::encode(Yii::t('app', 'Open')) ?></a>
        </li>
        <?php endif; ?>
    </ul>
</section>
<?php endif; ?>

<?php if (!empty($typeCounts)): ?>
<div class="ad-btn-row" style="margin-bottom:.4rem">
    <?php foreach ($typeCounts as $tc): ?>
        <span class="ad-st off"><?= Html::encode(($typeLabels[$tc['type']] ?? ucfirst((string) $tc['type'])) . ': ' . (int) $tc['n']) ?></span>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<?php foreach ($byCountry as $code => $cards): ?>
<h2 class="ad-country"><?= Html::encode($code) ?> <span><?= Html::encode((string) ($countries[$code]['label'] ?? '')) ?></span></h2>
<div class="ad-grid-3">
    <?php foreach ($cards as $c):
        $pct = $c['rounds'] > 0 ? (int) round($c['rounds_played'] / $c['rounds'] * 100) : 0;
    ?>
    <section class="ad-card ad-lg" id="lg-<?= (int) $c['id'] ?>">
        <div class="ad-lg-h">
            <strong><?= Html::encode($c['country'] . ' · ' . $c['name']) ?></strong>
            <span class="ad-btn-row">
            <?php if (isset($integrity['issues'][$c['id']])): ?>
                <a class="ad-st warn" href="<?= Url::to(['/admin/standing-health']) ?>"><?= Html::encode(Yii::t('app', 'League integrity alert')) ?></a>
            <?php endif; ?>
            <?php if (!$c['structural_ok']): ?>
                <span class="ad-st bad"><i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i> <?= Html::encode(Yii::t('app', 'Malformed')) ?></span>
            <?php elseif (!$c['calendar_ok']): ?>
                <span class="ad-st warn" title="<?= Html::encode(Yii::t('app', 'All fixtures are there, but they fall on {r} dates instead of {er}: a matchday is split across two days.', [
                    'r' => $c['rounds'], 'er' => $c['expected_rounds'],
                ])) ?>"><?= Html::encode(Yii::t('app', 'Split matchday')) ?></span>
            <?php elseif (!$c['started']): ?>
                <span class="ad-st off"><?= Html::encode(Yii::t('app', 'Not started')) ?></span>
            <?php elseif ($c['live'] > 0): ?>
                <span class="ad-st ok"><i class="bi bi-broadcast" aria-hidden="true"></i> <?= Html::encode(Yii::t('app', 'Live')) ?></span>
            <?php endif; ?>
            </span>
        </div>
        <div class="ad-lg-m">
            <span><?= Html::encode(Yii::t('app', 'Matchday')) ?> <b style="color:var(--gold)"><?= (int) $c['rounds_played'] ?></b> / <?= (int) $c['rounds'] ?></span>
            <span><?= (int) $c['teams'] ?> <?= Html::encode(Yii::t('app', 'teams')) ?> · <?= Html::encode(Yii::t('app', 'Season')) ?> <?= (int) $c['season'] ?></span>
        </div>
        <div class="ad-bar<?= $c['structural_ok'] ? '' : ' bad' ?>"><i style="width:<?= $pct ?>%"></i></div>
        <div class="ad-lg-m">
            <span><?= Html::encode(Yii::t('app', 'Played')) ?> <?= (int) $c['played'] ?> · <?= Html::encode(Yii::t('app', 'To play')) ?> <?= (int) $c['scheduled'] ?></span>
            <span><?= (int) $c['fixtures'] ?>/<?= (int) $c['expected'] ?></span>
        </div>
        <?php if ($c['next_date']): ?>
        <div class="ad-lg-m">
            <span><i class="bi bi-calendar-event" aria-hidden="true"></i>
                <?= Html::encode(Yii::t('app', 'Next')) ?>: <?= Html::encode(Yii::$app->formatter->asDatetime($c['next_date'], 'php:D d/m H:i')) ?>
                <?php if ($c['last_date']): ?>
                    · <?= Html::encode(Yii::t('app', 'Ends')) ?>: <?= Html::encode(Yii::$app->formatter->asDate($c['last_date'], 'php:d/m/Y')) ?>
                <?php endif; ?>
            </span>
        </div>
        <?php endif; ?>
        <div class="ad-lg-a">
            <?= Html::a('<i class="bi bi-list-ol" aria-hidden="true"></i> ' . Html::encode(Yii::t('app', 'View standings')), ['/standing/index', 'competitionId' => $c['id']], ['class' => 'ad-btn-mini']) ?>
            <?php if ($c['scheduled'] > 0 && $c['live'] === 0): ?>
                <?php // SIP-0251: quick dev/test advance, plays the next matchdays of this league. ?>
                <?= Html::beginForm(['/admin/play-matchday'], 'post', ['class' => 'ad-lg-play']) ?>
                <?= Html::hiddenInput('competition_id', $c['id']) ?>
                <?= Html::dropDownList('mode', 'simulate', [
                    'simulate' => Yii::t('app', 'Simulate'),
                    'zero'     => Yii::t('app', '0-0'),
                ], ['class' => 'ad-ctl', 'aria-label' => Yii::t('app', 'Mode')]) ?>
                <?= Html::input('number', 'count', 1, [
                    'class' => 'ad-ctl', 'min' => 1, 'max' => 60,
                    'aria-label' => Yii::t('app', 'Matchdays'), 'title' => Yii::t('app', 'Matchdays'),
                ]) ?>
                <?= Html::submitButton('<i class="bi bi-play-fill" aria-hidden="true"></i> ' . Html::encode(Yii::t('app', 'Play')), ['class' => 'ad-btn-mini gold']) ?>
                <?= Html::endForm() ?>
            <?php endif; ?>
            <?php if (!$c['structural_ok'] && !$c['started']): ?>
                <?= Html::beginForm(['/admin/repair-league-calendar'], 'post') ?>
                <?= Html::hiddenInput('competition_id', $c['id']) ?>
                <?= Html::submitButton('<i class="bi bi-wrench-adjustable" aria-hidden="true"></i> ' . Html::encode(Yii::t('app', 'Repair calendar')), [
                    'class' => 'ad-btn-mini danger',
                    'data-gm-confirm' => Yii::t('app', 'Add only the missing fixtures to this unstarted league?'),
                ]) ?>
                <?= Html::endForm() ?>
            <?php endif; ?>
        </div>
    </section>
    <?php endforeach; ?>
</div>
<?php endforeach; ?>

<?php if (!empty($pending)): ?>
<h2 class="ad-sec-title"><i class="bi bi-globe" aria-hidden="true"></i> <?= Html::encode(Yii::t('app', 'Countries still to open')) ?></h2>
<div class="ad-grid-3">
    <?php foreach ($pending as $code => $meta): ?>
    <section class="ad-card ad-lg" style="border-style:dashed">
        <strong><?= Html::encode($code . ' · ' . $meta['label']) ?></strong>
        <?php if ($meta['has_teams']): ?>
            <p class="ad-hint" style="margin:0"><i class="bi bi-exclamation-triangle" style="color:var(--gold)" aria-hidden="true"></i> <?= Html::encode(Yii::t('app', 'Teams exist but no league: seeding will refuse. Needs a look.')) ?></p>
        <?php else: ?>
            <p class="ad-hint" style="margin:0"><?= Html::encode(Yii::t('app', 'Serie A, B and C will be created, each 16 teams over 30 matchdays.')) ?></p>
            <?= Html::beginForm(['/admin/seed-country'], 'post') ?>
            <?= Html::hiddenInput('country', $code) ?>
            <?= Html::submitButton('<i class="bi bi-play-fill" aria-hidden="true"></i> ' . Html::encode(Yii::t('app', 'Start league')), ['class' => 'ad-btn-mini gold']) ?>
            <?= Html::endForm() ?>
        <?php endif; ?>
    </section>
    <?php endforeach; ?>
</div>
<?php endif; ?>
