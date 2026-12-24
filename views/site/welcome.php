<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Team $team */
/** @var array{competition: app\models\Competition, season: int, position: int, teams: int, played: int, matches: int, ended: bool, outcome: ?string, moves: bool, restart_at: ?int, next_fixture: ?app\models\Fixture, expiring_contracts: int}|null $status */
/** @var string $managerName */

use app\assets\WelcomeAsset;
use app\components\FixtureViewHelper;
use app\components\SeasonStatusService;
use app\models\Competition;
use app\models\Team;
use yii\helpers\Html;
use yii\helpers\Url;

WelcomeAsset::register($this);
$this->title = Yii::t('app', 'Welcome');

$crest = FixtureViewHelper::renderShieldSvg(
    Team::sanitizeHexColor($team->color_left ?? null, Team::DEFAULT_COLOR_LEFT),
    Team::sanitizeHexColor($team->color_right ?? null, Team::DEFAULT_COLOR_RIGHT),
    mb_substr((string) $team->name, 0, 1),
    46,
    51,
    'welcomeShield'
);

$seasonTitle = null;
$seasonBody = [];
$seasonIcon = 'bi-calendar-event';
if ($status !== null) {
    $place = Yii::t('app', '{position}th place', ['position' => $status['position']]);
    if ($status['ended']) {
        $seasonIcon = 'bi-flag-fill';
        $seasonTitle = Yii::t('app', 'The league has just ended: {place}, matchday {played} of {matches}', [
            'place' => $place, 'played' => $status['played'], 'matches' => $status['matches'],
        ]);
        $seasonBody[] = $status['restart_at'] !== null
            ? Yii::t('app', 'No league matches until the new season, which starts on its own {when}.', ['when' => SeasonStatusService::whenLabel($status['restart_at'])])
            : Yii::t('app', 'No league matches until the new season, which starts on its own once the other leagues have finished.');
        $tier = (int) $status['competition']->tier;
        if ($status['outcome'] === SeasonStatusService::OUTCOME_PROMOTED) {
            $seasonBody[] = Yii::t('app', 'With this finish the team moves up to {division}.', ['division' => Competition::TIER_NAMES[$tier - 1] ?? '']);
        } elseif ($status['outcome'] === SeasonStatusService::OUTCOME_RELEGATED) {
            $seasonBody[] = Yii::t('app', 'With this finish the team goes down to {division}.', ['division' => Competition::TIER_NAMES[$tier + 1] ?? '']);
        } elseif ($status['outcome'] === SeasonStatusService::OUTCOME_REPLACED) {
            $seasonBody[] = Yii::t('app', 'The bottom three of Serie C leave the league: at the season change you get a new club.');
        }
        $seasonBody[] = Yii::t('app', 'There is time to sort out contracts and squad before the start.');
    } else {
        $seasonTitle = Yii::t('app', 'Season in progress: matchday {played} of {matches}, {place}', [
            'played' => $status['played'], 'matches' => $status['matches'], 'place' => $place,
        ]);
        $next = $status['next_fixture'];
        if ($next !== null) {
            $opponent = (int) $next->home_team_id === (int) $team->id ? $next->awayTeam : $next->homeTeam;
            $seasonBody[] = Yii::t('app', 'The next match is {when} against {opponent}.', [
                'when' => SeasonStatusService::whenLabel((int) $next->match_date),
                'opponent' => $opponent !== null ? $opponent->name : '',
            ]);
        }
        $seasonBody[] = Yii::t('app', 'Before kick-off check your starters and tactics.');
    }
}

$steps = [
    ['bi-people', Yii::t('app', 'Look at the squad'), Yii::t('app', 'Who is injured, who is in form, whose contract is running out.'), ['/team/view']],
    ['bi-diagram-3', Yii::t('app', 'Set the tactics'), Yii::t('app', 'Formation, starters and playing style for the next match.'), ['/formation/view']],
    ['bi-cash-stack', Yii::t('app', 'Check the finances'), Yii::t('app', 'Balance, wages to pay and where the money comes from.'), ['/economy/index']],
];
?>

<section class="welcome" aria-labelledby="welcome-title">
    <div class="welcome-head">
        <div class="welcome-crest"><?= $crest ?></div>
        <h1 id="welcome-title"><?= Yii::t('app', 'Welcome, {name}. From today you manage {club}.', [
            'name' => Html::encode($managerName),
            'club' => '<span>' . Html::encode($team->name) . '</span>',
        ]) ?></h1>
    </div>
    <p class="welcome-lead"><?= Yii::t('app', 'Every new manager starts in {division}, with a club that was run by the computer until now. Squad, finances, contracts and table are the ones left by the previous management: from here on the decisions are yours.', [
        'division' => '<strong>' . Html::encode(Competition::TIER_NAMES[Competition::TIER_C]) . '</strong>',
    ]) ?></p>

    <?php if ($seasonTitle !== null): ?>
        <div class="welcome-season">
            <i class="bi <?= $seasonIcon ?>" aria-hidden="true"></i>
            <div>
                <h2><?= Html::encode($seasonTitle) ?></h2>
                <p><?= Html::encode(implode(' ', $seasonBody)) ?></p>
            </div>
        </div>
    <?php endif; ?>

    <h2 class="welcome-block"><?= Yii::t('app', 'Where to start') ?></h2>
    <ol class="welcome-steps">
        <?php foreach ($steps as [$icon, $what, $why, $route]): ?>
            <li>
                <a href="<?= Url::to($route) ?>">
                    <i class="bi <?= $icon ?> lead" aria-hidden="true"></i>
                    <span class="what"><?= Html::encode($what) ?><span class="why"><?= Html::encode($why) ?></span></span>
                    <i class="bi bi-chevron-right go" aria-hidden="true"></i>
                </a>
            </li>
        <?php endforeach; ?>
    </ol>

    <h2 class="welcome-block"><?= Yii::t('app', 'How to read the signals') ?></h2>
    <dl class="welcome-signals">
        <dt aria-hidden="true"><i class="bi bi-shop"></i><span class="dot"></span></dt>
        <dd><strong><?= Yii::t('app', 'Number on the Market:') ?></strong> <?= Yii::t('app', 'offers from other clubs for your players, waiting for your answer. They expire if you do not answer.') ?></dd>
        <dt aria-hidden="true"><i class="bi bi-bell"></i><span class="dot"></span></dt>
        <dd><strong><?= Yii::t('app', 'Bell:') ?></strong> <?= Yii::t('app', 'unread news: results, injuries, money movements.') ?></dd>
        <dt aria-hidden="true"><i class="bi bi-exclamation-diamond"></i></dt>
        <dd><strong><?= Yii::t('app', '“Today” box on the Dashboard:') ?></strong> <?= Yii::t('app', 'the things to do, most urgent first.') ?></dd>
    </dl>

    <div class="welcome-actions">
        <a class="btn btn-gold" href="<?= Url::to(['/site/index']) ?>"><i class="bi bi-speedometer2 me-1" aria-hidden="true"></i><?= Yii::t('app', 'Go to the Dashboard') ?></a>
        <a class="btn btn-outline-gold" href="<?= Url::to(['/site/manual']) ?>"><i class="bi bi-book me-1" aria-hidden="true"></i><?= Yii::t('app', 'Open the manual') ?></a>
    </div>
    <p class="welcome-note"><?= Yii::t('app', 'This page appears only once. You can find it again in the manual.') ?></p>
</section>
