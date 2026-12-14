<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Team|null $team */
/** @var app\models\Fixture[] $upcomingFixtures */
/** @var app\models\Fixture|null $liveFixture */
/** @var app\models\Fixture[] $recentFixtures */
/** @var app\models\Standing|null $standing */
/** @var app\models\Competition|null $competition */
/** @var app\models\Standing[] $leagueTable */
/** @var app\models\NewsItem[] $latestNews */
/** @var array $dailyActions */
/** @var \app\models\Contract[] $expiringContracts */
/** @var int $expiringContractsSeason */
/** @var int|null $featuredContractPlayerId */
/** @var \app\models\ManagerAchievement[] $recentAchievements */
/** @var string[] $todayObjectives */
/** @var array $weeklyMissions */
/** @var \app\models\ManagerReputation|null $reputation */
/** @var \app\models\Player[] $players */
/** @var \app\models\BoardMandate|null $activeMandate */
/** @var array{competition: ?\app\models\Competition, team: ?\app\models\Team, fixture: ?\app\models\Fixture}|null $featuredMatch */

use app\assets\DashboardAsset;
use app\components\FixtureViewHelper;
use app\models\Fixture;
use app\models\Team;
use yii\helpers\Html;

$this->title = $team ? Html::encode($team->name) . ' — Dashboard' : 'Gold Manager';

// Helpers
$pos = function (int $n): string {
    return match ($n) {
        1 => '1°',
        2 => '2°',
        3 => '3°',
        default => $n . '°'
    };
};
$eur = fn(int $n) => \app\components\FormatHelper::eur($n);
$crest = function (?\app\models\Team $club, int $width = 30, int $height = 34): string {
    if ($club === null) {
        return '';
    }

    static $id = 0;
    $id++;
    $clipLeft = 'dashShieldL' . $id;
    $clipRight = 'dashShieldR' . $id;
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

<?php if (!Yii::$app->user->isGuest && $team === null): ?>
    <!-- ── Waiting for team assignment ─────────────────────────────────── -->
    <div class="d-flex align-items-center justify-content-center" style="min-height:60vh">
        <div class="text-center">
            <div class="fs-1 mb-3">⏳</div>
            <h2 class="text-gold"><?= Yii::t('app', 'Team not yet assigned') ?></h2>
            <p class="text-muted-gm"><?= Yii::t('app', 'Contact administrator or try again in a moment.') ?></p>
        </div>
    </div>

<?php elseif (Yii::$app->user->isGuest): ?>
    <?php
    $statsUrl = \yii\helpers\Url::to(['/site/stats']);
    ?>
    <!-- ── HERO ──────────────────────────────────────────────────────────── -->
    <section class="guest-hero" aria-labelledby="guest-hero-title">
        <img class="guest-hero__background" src="<?= Yii::getAlias('@web/img/hero-bg.svg') ?>" alt="" aria-hidden="true">
        <div class="guest-hero__shade" aria-hidden="true"></div>

        <div class="guest-hero__content">
            <img class="guest-hero__crest" src="<?= Yii::getAlias('@web/img/crest.svg') ?>" width="150" height="150" alt="">
            <h1 id="guest-hero-title" class="guest-hero__title"><span>GOLD</span> MANAGER</h1>
            <p class="guest-hero__tagline">
                <?= Yii::t('app', 'The most thrilling football management game. Build your dynasty from Serie C to the top.') ?>
            </p>

            <div class="guest-hero__actions">
                <?= Html::a('<i class="bi bi-lightning-charge-fill me-2"></i>' . Yii::t('app', 'Start for free'), ['/site/register'], ['class' => 'btn btn-gold btn-lg', 'encode' => false]) ?>
                <?= Html::a(Yii::t('app', 'Login'), ['/site/login'], ['class' => 'btn btn-outline-gold btn-lg']) ?>
            </div>
            <?= Html::a('<i class="bi bi-book me-1"></i>' . Yii::t('app', 'Game manual — skills, talents & characters explained'), ['/site/manual'], ['class' => 'guest-hero__manual', 'encode' => false]) ?>
        </div>

        <!-- Live stats bar -->
        <div id="landing-stats" class="guest-hero__stats" aria-label="<?= Html::encode(Yii::t('app', 'Live statistics')) ?>">
            <div class="guest-hero__stat">
                <strong id="stat-managers">—</strong>
                <span><?= Yii::t('app', 'Managers') ?></span>
            </div>
            <div class="guest-hero__stat">
                <strong id="stat-today-matches">—</strong>
                <span><?= Yii::t('app', 'Matches Today') ?></span>
            </div>
            <div class="guest-hero__stat">
                <strong id="stat-today-goals">—</strong>
                <span><?= Yii::t('app', 'Goals Today') ?></span>
            </div>
            <div class="guest-hero__stat guest-hero__stat--live">
                <strong id="stat-live">
                    <span class="badge bg-danger pulse"><?= Yii::t('app', 'LIVE') ?></span>
                    <span id="stat-live-num">—</span>
                </strong>
                <span><?= Yii::t('app', 'Now') ?></span>
            </div>
        </div>
    </section>

    <!-- ── FEATURED MATCH (Serie A leader) ─────────────────────────────── -->
    <?php if ($featuredMatch && $featuredMatch['fixture']): ?>
        <?php
        $fmFixture = $featuredMatch['fixture'];
        $fmTeam = $featuredMatch['team'];
        $fmHomeLetter = mb_substr($fmFixture->homeTeam->name, 0, 1);
        $fmAwayLetter = mb_substr($fmFixture->awayTeam->name, 0, 1);
        $fmHomeColorLeft = Team::sanitizeHexColor($fmFixture->homeTeam->color_left ?? null, Team::DEFAULT_COLOR_LEFT);
        $fmHomeColorRight = Team::sanitizeHexColor($fmFixture->homeTeam->color_right ?? null, Team::DEFAULT_COLOR_RIGHT);
        $fmAwayColorLeft = Team::sanitizeHexColor($fmFixture->awayTeam->color_left ?? null, Team::DEFAULT_COLOR_LEFT);
        $fmAwayColorRight = Team::sanitizeHexColor($fmFixture->awayTeam->color_right ?? null, Team::DEFAULT_COLOR_RIGHT);
        ?>
        <div style="padding:1.5rem 1.5rem 0">
            <div class="gm-card" style="max-width:640px;margin:0 auto">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <span class="text-muted-gm" style="font-size:.7rem;letter-spacing:.06em;text-transform:uppercase">
                        <i class="bi bi-trophy-fill text-gold"></i> <?= Yii::t('app', 'Serie A leader') ?>: <?= Html::encode($fmTeam->name ?? '') ?>
                    </span>
                    <span class="text-muted-gm" style="font-size:.7rem"><i class="bi bi-calendar3"></i> <?= date('d/m', $fmFixture->match_date) ?></span>
                </div>
                <div class="d-flex justify-content-between align-items-center gap-2">
                    <div class="d-flex align-items-center gap-2" style="flex:1;min-width:0">
                        <?= FixtureViewHelper::renderShieldSvg($fmHomeColorLeft, $fmHomeColorRight, $fmHomeLetter, 36, 40, 'fmShield') ?>
                        <span class="text-white fw-bold text-truncate"><?= Html::encode($fmFixture->homeTeam->name) ?></span>
                    </div>
                    <div class="text-center px-2">
                        <div class="score-display" style="font-size:1.3rem"><?= (int) $fmFixture->home_score ?>:<?= (int) $fmFixture->away_score ?></div>
                    </div>
                    <div class="d-flex align-items-center gap-2 justify-content-end" style="flex:1;min-width:0">
                        <span class="text-white fw-bold text-truncate"><?= Html::encode($fmFixture->awayTeam->name) ?></span>
                        <?= FixtureViewHelper::renderShieldSvg($fmAwayColorLeft, $fmAwayColorRight, $fmAwayLetter, 36, 40, 'fmShield') ?>
                    </div>
                </div>
                <div class="text-center mt-3">
                    <?= Html::a('<i class="bi bi-arrow-repeat me-1"></i>' . Yii::t('app', 'Watch replay'), ['/public/replay'], ['class' => 'btn btn-gold btn-sm fw-bold', 'encode' => false]) ?>
                </div>
            </div>
        </div>
    <?php endif; ?>



    <!-- ── FEATURES GRID ──────────────────────────────────────────────── -->
    <div style="padding:4rem 0 3rem">
        <h2 style="text-align:center;font-weight:900;font-size:1.8rem;margin-bottom:.5rem"><?= Yii::t('app', 'Everything a real manager needs') ?></h2>
        <p style="text-align:center;color:#64748b;margin-bottom:3rem;font-size:.95rem"><?= Yii::t('app', 'A complete simulation, updated in real time') ?></p>

        <div class="row g-3">
            <?php
            $features = [
                ['bi-graph-up-arrow',    '#10b981', Yii::t('app', 'Live Matches'),        Yii::t('app', 'Watch your team play minute by minute with AI commentary and live stats.')],
                ['bi-people-fill',       '#3b82f6', Yii::t('app', 'Transfer Market'),     Yii::t('app', 'Buy, sell, and loan players. Negotiate contracts with termination fees.')],
                ['bi-shield-shaded',     '#f59e0b', Yii::t('app', 'Tactics & Formations'), Yii::t('app', 'Full tactical control — change formation, effort, and style live during the match, just like a real coach.')],
                ['bi-trophy-fill',       '#f59e0b', Yii::t('app', 'League Progression'),  Yii::t('app', 'Climb from Serie C to Serie A. Automatic promotion, relegation, weekly friendlies and inter-league challenges.')],
                ['bi-person-badge-fill', '#a855f7', Yii::t('app', 'Staff Management'),    Yii::t('app', 'Hire coaches, doctors, scouts. Each role amplifies your team\'s performance.')],
                ['bi-mortarboard-fill',  '#ec4899', Yii::t('app', 'Youth Academy'),        Yii::t('app', 'Run your Primavera squad: scout, train and promote young talents to the first team.')],
                ['bi-building',          '#ef4444', Yii::t('app', 'Stadium & Infrastructure'), Yii::t('app', 'Upgrade stands, training grounds and facilities to boost matchday revenue and performance.')],
                ['bi-cpu',               '#06b6d4', Yii::t('app', 'AI Engine'),            Yii::t('app', 'Go-powered match engine with AI scouting reports, opponent analysis and LLM commentary.')],
                ['bi-cash-stack',        '#10b981', Yii::t('app', 'Economy'),              Yii::t('app', 'Manage wages, sponsors, stadium revenues. Careful budgeting wins championships.')],
                ['bi-bell-fill',         '#f59e0b', Yii::t('app', 'Notifications'),        Yii::t('app', 'Push and Telegram alerts for goals, transfers, and pre-match reminders.')],
            ];
            foreach ($features as $i => [$icon, $color, $title, $desc]):
            ?>
                <div class="col-sm-6 col-lg-3">
                    <div class="gm-card h-100 p-3" style="transition:transform .15s,border-color .15s" onmouseover="this.style.transform='translateY(-3px)';this.style.borderColor='rgba(245,158,11,.35)'" onmouseout="this.style.transform='';this.style.borderColor=''">
                        <div style="width:40px;height:40px;background:<?= $color ?>1a;border-radius:10px;display:flex;align-items:center;justify-content:center;margin-bottom:.85rem">
                            <i class="bi <?= $icon ?>" style="color:<?= $color ?>;font-size:1.1rem"></i>
                        </div>
                        <div class="fw-bold small mb-1"><?= $title ?></div>
                        <div style="font-size:.78rem;color:#64748b;line-height:1.45"><?= $desc ?></div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- ── HOW IT WORKS ───────────────────────────────────────────────── -->
    <div style="padding:3rem 0;border-top:1px solid var(--border)">
        <h2 style="text-align:center;font-weight:900;font-size:1.6rem;margin-bottom:2.5rem"><?= Yii::t('app', 'Up and running in 30 seconds') ?></h2>
        <div class="row g-4 justify-content-center" style="max-width:800px;margin:0 auto">
            <?php foreach (
                [
                    ['01', '#f59e0b', Yii::t('app', 'Register'),         Yii::t('app', 'Choose your username and email. Free forever.')],
                    ['02', '#10b981', Yii::t('app', 'Get your team'),    Yii::t('app', 'You\'re automatically assigned a team in Serie C.')],
                    ['03', '#3b82f6', Yii::t('app', 'Build & compete'),  Yii::t('app', 'Sign players, choose tactics, follow live matches.')],
                    ['04', '#a855f7', Yii::t('app', 'Rise to the top'),  Yii::t('app', 'Win the league, get promoted, become a legend.')],
                ] as [$num, $col, $step, $detail]
            ): ?>
                <div class="col-sm-6">
                    <div style="display:flex;gap:1rem;align-items:flex-start">
                        <div style="font-size:1.4rem;font-weight:900;color:<?= $col ?>;opacity:.7;min-width:2rem;flex-shrink:0"><?= $num ?></div>
                        <div>
                            <div class="fw-bold small mb-1"><?= $step ?></div>
                            <div style="font-size:.8rem;color:#64748b"><?= $detail ?></div>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- ── FINAL CTA ──────────────────────────────────────────────────── -->
    <div style="text-align:center;padding:3rem 1rem 4rem;background:radial-gradient(ellipse 60% 80% at 50% 100%,rgba(245,158,11,.1) 0%,transparent 70%)">
        <h2 style="font-weight:900;font-size:clamp(1.5rem,4vw,2.4rem);margin-bottom:.75rem"><?= Yii::t('app', 'Your team is waiting for you') ?></h2>
        <p style="color:#64748b;margin-bottom:1.75rem;font-size:.95rem"><?= Yii::t('app', 'Join the managers already competing. Free. No download needed.') ?></p>
        <?= Html::a('<i class="bi bi-trophy-fill me-2"></i>' . Yii::t('app', 'Register now — it\'s free'), ['/site/register'], ['class' => 'btn btn-gold btn-lg px-5', 'encode' => false, 'style' => 'font-size:1.1rem;font-weight:700;padding:.8rem 2.5rem']) ?>
        <div style="margin-top:1rem;font-size:.8rem;color:#475569">
            <?= Yii::t('app', 'Already registered?') ?>
            <?= Html::a(Yii::t('app', 'Login'), ['/site/login'], ['style' => 'color:#f59e0b']) ?>
        </div>
    </div>

    <?php
    $this->registerJs('window.gmStatsUrl=' . \yii\helpers\Json::htmlEncode($statsUrl) . ';', \yii\web\View::POS_HEAD);
    DashboardAsset::register($this);
    ?>

<?php else: ?>
    <!-- ── Manager Dashboard ───────────────────────────────────────────── -->

    <?php
    // $players   = $team->players;
    $teamStr = \app\components\FormationStrengthHelper::forTeam((int) $team->id);
    $avgSkill = (int) ($teamStr['overall'] ?? 0);
    $wageBill  = \app\components\SeasonHelper::periodicWage($team->totalWageBill());
    $stadium   = $team->stadium;
    $timeTravelEnabled = YII_ENV_DEV && getenv('GM_TEST_TIME_TRAVEL') === '1';
    $myRank    = 0;
    foreach ($leagueTable as $i => $s) {
        if ($s->team_id === $team->id) {
            $myRank = $i + 1;
            break;
        }
    }
    ?>

    <!-- SIP-0150: il mandato del consiglio vive nella pagina Obiettivi, non qui. -->

    <!-- Live match alert -->
    <?php if ($liveFixture): ?>
        <div class="gm-card mb-4 p-3" style="background:rgba(220,38,38,.12);border-color:rgba(220,38,38,.4)">
            <div class="d-flex align-items-center justify-content-between">
                <div class="d-flex align-items-center gap-3">
                    <span class="badge bg-danger pulse"><?= Yii::t('app', 'LIVE') ?></span>
                    <span class="fw-bold"><?= Yii::t('app', 'Match in progress — your team is on the pitch!') ?></span>
                </div>
                <?= Html::a(Yii::t('app', 'Follow live') . ' &rarr;', ['/fixture/live', 'id' => $liveFixture->id], ['class' => 'btn btn-danger btn-sm px-3', 'encode' => false]) ?>
            </div>
        </div>
    <?php endif; ?>

    <div class="row g-4">

        <!-- ── Col sx: team card + stat bar ── -->
        <div class="col-xl-8">

            <!-- Team header -->
            <div class="gm-card gm-card-gold mb-4">
                <div class="d-flex align-items-start gap-3 mb-4">
                    <div class="flex-shrink-0" style="width:56px;height:56px;background:rgba(255,255,255,.05);border:1px solid var(--border);border-radius:14px;display:flex;align-items:center;justify-content:center">
                        <?= $crest($team, 44, 49) ?>
                    </div>
                    <div class="flex-grow-1">
                        <h2 class="mb-0 fw-black"><?= Html::encode($team->name) ?></h2>
                        <div class="text-muted-gm small">
                            <?= $competition ? Html::encode($competition->getLabel()) : '—' ?>
                            <?php if ($myRank): ?>
                                &nbsp;·&nbsp; <span class="text-gold fw-bold"><?= $pos($myRank) ?> <?= Yii::t('app', 'seat') ?></span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="text-end">
                        <div class="fs-4 fw-black <?= $team->budget < 0 ? 'text-danger' : 'text-gold' ?>"><?= $eur($team->budget) ?></div>
                        <div class="text-muted-gm" style="font-size:.75rem"><?= Yii::t('app', 'Cash balance') ?></div>
                        <!-- <div class="text-muted-gm" style="font-size:.68rem"><?= Yii::t('app', 'Academy budget') ?> · <?= $eur((int) $team->academy_budget) ?></div> -->
                        <?php if ($reputation): ?>
                            <?php
                            $repColors = ['bronze' => '#cd7f32', 'silver' => '#94a3b8', 'gold' => '#f59e0b', 'platinum' => '#67e8f9', 'legend' => '#a855f7'];
                            $repIcons  = ['bronze' => 'bi-award', 'silver' => 'bi-award-fill', 'gold' => 'bi-trophy', 'platinum' => 'bi-trophy-fill', 'legend' => 'bi-stars'];
                            $repColor  = $repColors[$reputation->tier] ?? '#94a3b8';
                            $repIcon   = $repIcons[$reputation->tier] ?? 'bi-award';
                            ?>
                            <div class="mt-1">
                                <?= Html::a(
                                    '<i class="bi ' . $repIcon . ' me-1"></i>' . ucfirst($reputation->tier) . ' · ' . (int)$reputation->score,
                                    ['/user/profile'],
                                    ['class' => 'badge text-decoration-none', 'encode' => false, 'style' => "background:rgba(0,0,0,.3);color:{$repColor};border:1px solid {$repColor}40;font-size:.7rem;font-weight:700"]
                                ) ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Stat pills -->
                <div class="row g-3 mb-4">
                    <?php foreach (
                        [
                            // SIP-0238: each dashboard pill links to its page.
                            [Yii::t('app', 'Players'),    count($players),                   'bi-people',     ['/team/view']],
                            [Yii::t('app', 'Team Strength'), $avgSkill,                      'bi-lightning',  ['/formation/view']],
                            [Yii::t('app', 'Wages/week'), $eur($wageBill),                   'bi-cash-stack', ['/economy/index']],
                            [Yii::t('app', 'Stadium cap.'), $stadium ? number_format($stadium->capacity) : '—', 'bi-building', ['/stadium/view']],
                        ] as [$label, $val, $icon, $url]
                    ): ?>
                        <div class="col-6 col-md-3">
                            <a href="<?= \yii\helpers\Url::to($url) ?>" class="d-block p-3 rounded-3 text-center text-decoration-none stat-pill" style="background:rgba(255,255,255,.03);border:1px solid var(--border);color:inherit">
                                <i class="bi <?= $icon ?> text-gold d-block mb-1"></i>
                                <div class="fw-bold"><?= $val ?></div>
                                <div class="text-muted-gm" style="font-size:.7rem"><?= $label ?></div>
                            </a>
                        </div>
                    <?php endforeach; ?>
                </div>

                <!-- Top 3 players -->
                <?php
                $sorted = $players;
                usort($sorted, fn($a, $b) => $b->getNaturalOverall() <=> $a->getNaturalOverall());
                $top3 = array_slice($sorted, 0, 3);
                ?>
                <div class="small text-muted-gm text-uppercase fw-bold mb-2" style="letter-spacing:.06em"><?= Yii::t('app', 'Top player') ?></div>
                <div class="row g-2">
                    <?php foreach ($top3 as $rank => $p): ?>
                        <div class="col-md-4">
                            <div class="d-flex align-items-center gap-2 p-2 rounded-3" style="background:rgba(255,255,255,.03);border:1px solid var(--border)">
                                <span class="badge-gm pos-<?= strtolower($p->position) ?>"><?= $p->position ?></span>
                                <div class="flex-grow-1 overflow-hidden">
                                    <div class="text-truncate fw-semibold small"><?= Html::encode($p->name) ?></div>
                                    <div class="text-gold" style="font-size:.7rem">OVR <?= $p->getNaturalOverall() ?> · <?= $p->age ?> <?= Yii::t('app', 'years') ?></div>
                                </div>
                                <?php if ($rank === 0): ?><i class="bi bi-star-fill text-gold" style="font-size:.75rem"></i><?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>

                <?php if ($timeTravelEnabled): ?>
                    <div class="d-flex gap-2 mt-4 flex-wrap">
                        <?= Html::beginForm(['/test-time/advance-day'], 'post', ['class' => 'd-inline']) ?>
                        <button type="button"
                            class="btn btn-outline-warning btn-sm"
                            onclick="window.gmConfirm('<?= Yii::t('app', 'Test operation: advance by 1 day?') ?>').then(function(ok){if(ok)this.closest('form').submit();}.bind(this))">
                            <i class="bi bi-fast-forward"></i> <?= Yii::t('app', '+1 day (test)') ?>
                        </button>
                        <?= Html::endForm() ?>
                    </div>
                <?php endif; ?>
            </div>

            <!-- News widget -->
            <?php if (!empty($latestNews)): ?>
                <div class="gm-card mb-4">
                    <div class="d-flex align-items-center justify-content-between mb-3">
                        <h5 class="mb-0 fw-bold"><i class="bi bi-bell text-gold me-2"></i><?= Yii::t('app', 'News') ?></h5>
                        <?= Html::a(Yii::t('app', 'All') . ' →', ['/news/index'], ['style' => 'font-size:.75rem;color:var(--gold)']) ?>
                    </div>
                    <?php foreach ($latestNews as $i => $item): ?>
                        <div style="display:flex;align-items:flex-start;gap:.6rem;padding:.5rem 0;<?= $i > 0 ? 'border-top:1px solid var(--border)' : '' ?>">
                            <span style="font-size:1rem;flex-shrink:0"><?= Html::encode($item->icon) ?></span>
                            <div style="flex:1;min-width:0">
                                <div style="font-size:.78rem;font-weight:700;color:<?= $item->priority > 0 ? 'var(--gold)' : 'var(--text-primary)' ?>;line-height:1.3"><?= Html::encode($item->title) ?></div>
                                <?= $this->render('//news/_digest', ['item' => $item]) ?>
                            </div>
                            <div style="font-size:.6rem;color:var(--text-secondary);flex-shrink:0;white-space:nowrap"><?= date('H:i', $item->created_at) ?></div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <!-- Recent results -->
            <div class="gm-card">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h5 class="mb-0 fw-bold"><i class="bi bi-clock-history text-gold me-2"></i><?= Yii::t('app', 'Recent results') ?></h5>
                    <?= Html::a(Yii::t('app', 'All'), ['/fixture/index'], ['class' => 'text-gold small text-decoration-none']) ?>
                </div>
                <?php if (empty($recentFixtures)): ?>
                    <p class="text-muted-gm small mb-0"><?= Yii::t('app', 'No matches played yet. The season has not started.') ?></p>
                <?php else: ?>
                    <?php foreach ($recentFixtures as $f): ?>
                        <?php
                        $isHome  = $f->home_team_id === $team->id;
                        $myScore = $isHome ? $f->home_score : $f->away_score;
                        $opScore = $isHome ? $f->away_score : $f->home_score;
                        $result  = $myScore > $opScore ? 'W' : ($myScore < $opScore ? 'L' : 'D');
                        $colors  = ['W' => '#10b981', 'D' => '#f59e0b', 'L' => '#ef4444'];
                        $opponent = $isHome ? $f->awayTeam->name : $f->homeTeam->name;
                        ?>
                        <?php $isFriendly = $f->competition?->type === 'friendly'; ?>
                        <div class="d-flex align-items-center gap-3 py-2 border-bottom" style="border-color:var(--border)!important">
                            <span class="fw-black" style="color:<?= $colors[$result] ?>;min-width:1.2rem"><?= $result ?></span>
                            <span class="text-muted-gm small" style="min-width:3rem"><?= date('d/m', $f->match_date) ?></span>
                            <span class="flex-grow-1 small text-truncate"><?= $isHome ? Yii::t('app', 'vs') . ' ' : '@ ' ?><?= Html::encode($opponent) ?></span>
                            <?php if ($isFriendly): ?><span class="badge bg-dark text-muted-gm" style="font-size:.5rem"><?= Yii::t('app', 'FR') ?></span><?php endif; ?>
                            <span class="fw-bold flex-shrink-0" style="color:<?= $colors[$result] ?>;white-space:nowrap"><?= $myScore ?>–<?= $opScore ?></span>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>


        </div>

        <!-- ── Col dx: prossima partita + classifica ── -->
        <div class="col-xl-4">

            <?php
            $dashboardMatchSlots = [
                $upcomingFixtures[0] ?? null,
                $upcomingFixtures[1] ?? null,
            ];
            foreach ($dashboardMatchSlots as $slotIndex => $dashboardFixture):
                $isLiveSlot = $dashboardFixture && (int) $dashboardFixture->status === Fixture::STATUS_PLAYING;
                $slotTitle = $slotIndex === 0
                    ? ($isLiveSlot ? Yii::t('app', 'Live match') : Yii::t('app', 'Next match'))
                    : Yii::t('app', 'Following match');
            ?>
                <?= $this->render('_upcoming_match', [
                    'fixture' => $dashboardFixture,
                    'team' => $team,
                    'crest' => $crest,
                    'title' => $slotTitle,
                    'icon' => $slotIndex === 0 ? 'bi-calendar-event' : 'bi-calendar2-event',
                    'emptyText' => $slotIndex === 0
                        ? Yii::t('app', 'No matches scheduled.')
                        : Yii::t('app', 'No further matches scheduled.'),
                ]) ?>
            <?php endforeach; ?>

            <!-- SIP-0127: Expiring contracts widget -->
            <?php if (!empty($expiringContracts)): ?>
                <div class="gm-card mb-4" style="border-color:rgba(249,115,22,.35);background:rgba(249,115,22,.06)">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h5 class="mb-0 fw-bold" style="color:#f97316"><i class="bi bi-file-earmark-text me-2"></i><?= Yii::t('app', 'Expiring contracts') ?></h5>
                        <span class="badge" style="background:rgba(249,115,22,.2);color:#f97316;font-size:.68rem"><?= count($expiringContracts) ?></span>
                    </div>
                    <?php foreach ($expiringContracts as $ec):
                        $rem = (int)$ec->season_end - (int)($expiringContractsSeason ?? 1);
                        $contractPlayer = $ec->player;
                    ?>
                        <div class="d-flex align-items-center justify-content-between py-1" style="border-bottom:1px solid rgba(255,255,255,.06)">
                            <div>
                                <?php if ($contractPlayer): ?>
                                    <?= Html::a(
                                        Html::encode($contractPlayer->name),
                                        ['/contract/view', 'player_id' => $contractPlayer->id],
                                        ['class' => 'fw-semibold text-white text-decoration-none', 'style' => 'font-size:.82rem']
                                    ) ?>
                                <?php else: ?>
                                    <span class="fw-semibold text-white" style="font-size:.82rem">-</span>
                                <?php endif; ?>
                                <span class="text-muted-gm ms-2" style="font-size:.68rem"><?= Html::encode($contractPlayer->position ?? '') ?></span>
                            </div>
                            <span style="font-size:.75rem;color:<?= $rem <= 1 ? 'var(--accent-red)' : '#f97316' ?>;font-weight:700">
                                <?= $rem <= 0 ? Yii::t('app', 'Expired') : $rem . ' ' . Yii::t('app', 'season(s) left') ?>
                            </span>
                        </div>
                    <?php endforeach; ?>
                    <div class="mt-3">
                        <?= Html::a(
                            Yii::t('app', 'Manage contracts') . ' →',
                            ['/contract/index'],
                            ['class' => 'btn btn-sm btn-outline-secondary w-100', 'style' => 'border-color:rgba(249,115,22,.4);color:#f97316']
                        ) ?>
                    </div>
                </div>
            <?php endif; ?>

            <!-- Daily actions widget (SIP-0099) -->
            <?php if (!empty($dailyActions)): ?>
                <div class="gm-card mb-4">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h5 class="mb-0 fw-bold"><i class="bi bi-lightning-charge-fill text-gold me-2"></i><?= Yii::t('app', 'Recommended actions') ?></h5>
                        <span class="badge" style="background:rgba(245,158,11,.15);color:var(--gold);font-size:.68rem"><?= count($dailyActions) ?></span>
                    </div>
                    <?php
                    $urgencyColor = ['high' => 'var(--accent-red)', 'medium' => 'var(--gold)', 'low' => 'var(--text-secondary)'];
                    $urgencyIcon  = ['high' => 'bi-exclamation-circle-fill', 'medium' => 'bi-info-circle-fill', 'low' => 'bi-check-circle'];
                    foreach ($dailyActions as $action):
                        $color = $urgencyColor[$action['urgency']] ?? 'var(--text-secondary)';
                        $ico   = $urgencyIcon[$action['urgency']] ?? 'bi-circle';
                    ?>
                        <a href="<?= Html::encode($action['url']) ?>" class="d-flex align-items-start gap-2 py-2 text-decoration-none"
                            style="border-bottom:1px solid var(--border);color:inherit">
                            <i class="bi <?= Html::encode($action['icon']) ?> mt-1 flex-shrink-0" style="color:<?= $color ?>;font-size:.9rem"></i>
                            <span class="small flex-grow-1" style="color:var(--text-primary)"><?= Html::encode($action['label']) ?></span>
                            <i class="bi <?= $ico ?> flex-shrink-0 mt-1" style="color:<?= $color ?>;font-size:.75rem;opacity:.7"></i>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <!-- Weekly missions widget (SIP-0100 Phase 2) -->
            <?php if (!empty($weeklyMissions)): ?>
                <?php
                $tierColors = ['easy' => '#4ade80', 'medium' => '#facc15', 'hard' => '#f87171'];
                $tierLabels = [
                    'easy'   => Yii::t('app', 'Easy'),
                    'medium' => Yii::t('app', 'Medium'),
                    'hard'   => Yii::t('app', 'Hard'),
                ];
                $weekDone = count(array_filter($weeklyMissions, fn($m) => $m['completed']));
                ?>
                <div class="gm-card mb-4">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h5 class="mb-0 fw-bold">
                            <i class="bi bi-calendar-week-fill text-gold me-2"></i><?= Yii::t('app', 'Weekly Missions') ?>
                            <span class="ms-2 small fw-normal text-muted-gm"><?= $weekDone ?>/<?= count($weeklyMissions) ?></span>
                        </h5>
                        <?= Html::a(Yii::t('app', 'All objectives') . ' →', ['/site/objectives'], ['style' => 'font-size:.75rem;color:var(--gold)']) ?>
                    </div>
                    <?php foreach ($weeklyMissions as $m): ?>
                        <?php
                        $pct = $m['target'] > 0 ? min(100, (int) round($m['current'] / $m['target'] * 100)) : 0;
                        $color = $tierColors[$m['tier']] ?? 'var(--gold)';
                        ?>
                        <div class="mb-3">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <div class="d-flex align-items-center gap-2">
                                    <span style="font-size:1rem"><?= $m['icon'] ?></span>
                                    <span class="small fw-bold <?= $m['completed'] ? 'text-decoration-line-through' : '' ?>"
                                        style="color:<?= $m['completed'] ? 'var(--text-secondary)' : 'var(--text-primary)' ?>">
                                        <?= Html::encode($m['title']) ?>
                                    </span>
                                    <span class="badge rounded-pill" style="font-size:.6rem;background:rgba(255,255,255,.07);color:<?= $color ?>">
                                        <?= Html::encode($tierLabels[$m['tier']] ?? $m['tier']) ?>
                                    </span>
                                </div>
                                <span class="small" style="color:var(--text-secondary);min-width:3rem;text-align:right">
                                    <?= $m['current'] ?>/<?= $m['target'] ?>
                                </span>
                            </div>
                            <div style="height:4px;border-radius:2px;background:rgba(255,255,255,.08);overflow:hidden">
                                <div style="width:<?= $pct ?>%;height:100%;background:<?= $color ?>;border-radius:2px;transition:width .4s"></div>
                            </div>
                            <div class="small text-muted-gm mt-1" style="font-size:.65rem"><?= Html::encode($m['desc']) ?></div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <!-- Achievements & daily objectives widget (SIP-0100) -->
            <?php
            // SIP-0213: pass the user so today's rotating mission shows up too.
            $allObjectives = \app\components\AchievementService::dailyObjectives((int) Yii::$app->user->id);
            $catalogue     = \app\components\AchievementService::catalogue();
            $doneCount     = count($todayObjectives);
            $totalObj      = count($allObjectives);
            $objStreak     = \app\components\AchievementService::currentStreak((int) Yii::$app->user->id);
            $objReward     = \app\components\DailyMissionRewardService::REWARD_PER_MISSION;
            ?>
            <div class="gm-card mb-4">
                <h5 class="mb-3 fw-bold"><i class="bi bi-trophy-fill text-gold me-2"></i><?= Yii::t('app', 'Today & Achievements') ?></h5>

                <!-- Daily objectives -->
                <div class="mb-3">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <span class="small text-muted-gm fw-bold text-uppercase" style="font-size:.68rem;letter-spacing:.06em"><?= Yii::t('app', 'Daily objectives') ?></span>
                        <span class="small d-flex align-items-center gap-2">
                            <?php if ($objStreak > 0): ?>
                                <span title="<?= Html::encode(Yii::t('app', 'Consecutive days with all missions done')) ?>" style="color:var(--accent-green);font-size:.68rem">
                                    🔥 <?= (int) $objStreak ?>
                                </span>
                            <?php endif; ?>
                            <span style="color:var(--gold)"><?= $doneCount ?>/<?= $totalObj ?></span>
                        </span>
                    </div>
                    <?php foreach ($allObjectives as $code => $label): ?>
                        <div class="d-flex align-items-center gap-2 py-1">
                            <?php if (in_array($code, $todayObjectives, true)): ?>
                                <i class="bi bi-check-circle-fill" style="color:var(--accent-green);font-size:.85rem"></i>
                                <span class="small" style="color:var(--accent-green);text-decoration:line-through"><?= Html::encode($label) ?></span>
                            <?php else: ?>
                                <i class="bi bi-circle" style="color:var(--text-secondary);font-size:.85rem"></i>
                                <span class="small text-muted-gm"><?= Html::encode($label) ?></span>
                                <span class="small ms-auto" style="color:var(--gold);font-size:.68rem">
                                    +€<?= number_format($objReward, 0, ',', '.') ?>
                                </span>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>

                <!-- Recent achievements -->
                <?php if (!empty($recentAchievements)): ?>
                    <div style="border-top:1px solid var(--border);padding-top:.75rem">
                        <div class="small text-muted-gm fw-bold text-uppercase mb-2" style="font-size:.68rem;letter-spacing:.06em"><?= Yii::t('app', 'Recent achievements') ?></div>
                        <?php foreach ($recentAchievements as $ach): ?>
                            <?php $def = $catalogue[$ach->code] ?? null;
                            if (!$def) continue; ?>
                            <div class="d-flex align-items-center gap-2 py-1">
                                <span style="font-size:1rem"><?= $def['icon'] ?></span>
                                <div>
                                    <div class="small fw-bold" style="color:var(--gold);line-height:1.2"><?= Html::encode($def['title']) ?></div>
                                    <div style="font-size:.66rem;color:var(--text-secondary)"><?= date('d/m', $ach->unlocked_at) ?></div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>


        </div>
    </div>

<?php endif; ?>
