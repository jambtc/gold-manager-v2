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
/** @var array<string, mixed>|null $seasonStatus */
/** @var array<string, mixed>|null $seasonReview */
$seasonEnded = !empty($seasonStatus['ended']);

use app\assets\DashboardAsset;
use app\components\FixtureViewHelper;
use app\components\FormatHelper;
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
    // Issue #102: description, canonical address and structured data of the public home page.
    $homeUrl = \yii\helpers\Url::home(true);
    $homeDescription = Yii::t('app', 'Free online football management game: take your club from Serie C to the top, train your players, trade on the market and follow every match live.');
    $this->params['meta_description'] = $homeDescription;
    $this->params['canonical_url'] = $homeUrl;
    $this->params['json_ld'] = [
        '@context' => 'https://schema.org',
        '@graph' => [
            ['@type' => 'WebSite', 'name' => Yii::$app->name, 'url' => $homeUrl],
            [
                '@type' => 'VideoGame',
                'name' => Yii::$app->name,
                'url' => $homeUrl,
                'description' => $homeDescription,
                'genre' => 'Football management',
                'gamePlatform' => 'Web browser',
                'applicationCategory' => 'Game',
                'inLanguage' => ['it', 'en'],
                'offers' => ['@type' => 'Offer', 'price' => '0', 'priceCurrency' => 'EUR'],
            ],
        ],
    ];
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
        <div id="landing-stats" class="guest-hero__stats" data-stats-url="<?= Html::encode($statsUrl) ?>" aria-label="<?= Html::encode(Yii::t('app', 'Live statistics')) ?>">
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
                    <div class="gm-card guest-feature-card h-100 p-3" style="transition:transform .15s,border-color .15s">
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
    DashboardAsset::register($this);
    ?>

<?php else: ?>
    <!-- ── Manager Dashboard ───────────────────────────────────────────── -->

    <?php
    // $players   = $team->players;
    $teamStr = \app\components\FormationStrengthHelper::forTeam((int) $team->id);
    $avgSkill = (int) ($teamStr['overall'] ?? 0);
    // Issue #74: a strength computed from a handful of starters needs to say so, or it reads as a bug.
    $teamStarters = (int) ($teamStr['starters'] ?? 0);
    $wageBill  = \app\components\SeasonHelper::periodicWage($team->totalWageBill());
    $stadium   = $team->stadium;
    $timeTravelEnabled = YII_ENV_DEV && getenv('GM_TEST_TIME_TRAVEL') === '1';
    $myRank    = 0;
    // Issue #75: no position before the first played match (every team is level on 0).
    foreach (\app\components\StandingsHelper::rowsStarted($leagueTable) ? $leagueTable : [] as $i => $s) {
        if ($s->team_id === $team->id) {
            $myRank = $i + 1;
            break;
        }
    }
    ?>

    <!-- SIP-0150: il mandato del consiglio vive nella pagina Obiettivi, non qui. -->
    <?php \app\assets\ManagerDashboardAsset::register($this); ?>

    <?php
    // SIP-0307 lotto 1: gerarchia per urgenza invece di una pila di card con lo
    // stesso peso. $upcomingFixtures[0] è già lo stesso fixture di $liveFixture
    // quando una partita è in corso (vedi SiteController::actionIndex): un solo
    // slot, non due widget per la stessa partita come nella vecchia dashboard.
    $dashboardMatchSlots = [$upcomingFixtures[0] ?? null, $upcomingFixtures[1] ?? null];
    $nextFixture = $dashboardMatchSlots[0];
    $followingFixture = $dashboardMatchSlots[1];
    $isLiveNow = $nextFixture && (int) $nextFixture->status === Fixture::STATUS_PLAYING;

    // SIP-0127: scadenze contrattuali divise per urgenza — questa stagione (o già
    // scaduto) in "Oggi", le altre restano di sola consultazione.
    $urgentContracts = [];
    $laterContracts = [];
    foreach ($expiringContracts as $ec) {
        $rem = (int) $ec->season_end - (int) $expiringContractsSeason;
        if ($rem <= 1) {
            $urgentContracts[] = [$ec, $rem];
        } else {
            $laterContracts[] = [$ec, $rem];
        }
    }

    $sorted = $players;
    usort($sorted, fn($a, $b) => $b->getNaturalOverall() <=> $a->getNaturalOverall());
    $top3 = array_slice($sorted, 0, 3);

    $urgencyColor = ['high' => 'var(--accent-red)', 'medium' => 'var(--gold)', 'low' => 'var(--text-secondary)'];
    $urgencyIcon  = ['high' => 'bi-exclamation-circle-fill', 'medium' => 'bi-info-circle-fill', 'low' => 'bi-check-circle'];

    // SIP-0213: pass the user so today's rotating mission shows up too.
    $allObjectives = \app\components\AchievementService::dailyObjectives((int) Yii::$app->user->id);
    $catalogue     = \app\components\AchievementService::catalogue();
    $doneCount     = count($todayObjectives);
    $totalObj      = count($allObjectives);
    $objStreak     = \app\components\AchievementService::currentStreak((int) Yii::$app->user->id);
    $objReward     = \app\components\DailyMissionRewardService::REWARD_PER_MISSION;
    $objClaimable  = \app\components\AchievementService::claimableToday((int) Yii::$app->user->id);
    ?>

    <!-- ── Striscia identità ── -->
    <div class="dash-idbar">
        <div class="crest-wrap"><?= $crest($team, 44, 49) ?></div>
        <div class="id-club">
            <h2 class="name"><?= Html::encode($team->name) ?></h2>
            <div class="meta">
                <?= $competition ? Html::encode($competition->getLabel()) : '—' ?>
                <?php if ($myRank): ?>
                    &nbsp;·&nbsp; <span class="rank"><?= $pos($myRank) ?> <?= Yii::t('app', 'seat') ?></span>
                <?php endif; ?>
            </div>
            <?php if ($reputation): ?>
                <?php
                $repColors = ['bronze' => '#cd7f32', 'silver' => '#94a3b8', 'gold' => '#f59e0b', 'platinum' => '#67e8f9', 'legend' => '#a855f7'];
                $repIcons  = ['bronze' => 'bi-award', 'silver' => 'bi-award-fill', 'gold' => 'bi-trophy', 'platinum' => 'bi-trophy-fill', 'legend' => 'bi-stars'];
                $repColor  = $repColors[$reputation->tier] ?? '#94a3b8';
                $repIcon   = $repIcons[$reputation->tier] ?? 'bi-award';
                $repLabels = [
                    \app\models\ManagerReputation::TIER_UNKNOWN   => Yii::t('app', 'Unknown'),
                    \app\models\ManagerReputation::TIER_RISING    => Yii::t('app', 'Rising'),
                    \app\models\ManagerReputation::TIER_RELIABLE  => Yii::t('app', 'Reliable'),
                    \app\models\ManagerReputation::TIER_RESPECTED => Yii::t('app', 'Respected'),
                    \app\models\ManagerReputation::TIER_ELITE     => Yii::t('app', 'Elite'),
                ];
                $repLabel  = $repLabels[(string) $reputation->tier] ?? Yii::t('app', 'Unknown');
                ?>
                <?= Html::a(
                    '<i class="bi ' . $repIcon . ' me-1"></i>' . Html::encode($repLabel) . ' · ' . (int) $reputation->score,
                    ['/user/profile'],
                    ['class' => 'dash-rep-badge', 'encode' => false, 'style' => "color:{$repColor};border:1px solid {$repColor}40"]
                ) ?>
            <?php endif; ?>
        </div>
        <div class="id-budget">
            <div class="amount<?= $team->budget < 0 ? ' text-danger' : '' ?>"><?= $eur($team->budget) ?></div>
            <div class="label"><?= Yii::t('app', 'Cash balance') ?></div>
        </div>
    </div>

    <div class="dash-pills">
        <?php foreach (
            [
                // SIP-0238: each dashboard pill links to its page.
                [Yii::t('app', 'Players'),    count($players),                   'bi-people',     ['/team/view'], ''],
                [Yii::t('app', 'Team Strength'), $avgSkill,                      'bi-lightning',  ['/formation/view'], ''],
                // Issue #73: the same label is used on Economy, but there it's split player/staff.
                [Yii::t('app', 'Wages/week'), $eur($wageBill),                   'bi-cash-stack', ['/economy/index'], Yii::t('app', 'Players + staff')],
                [Yii::t('app', 'Stadium cap.'), $stadium ? FormatHelper::int($stadium->capacity) : '—', 'bi-building', ['/stadium/view'], ''],
            ] as [$label, $val, $icon, $url, $pillTitle]
        ): ?>
            <a href="<?= \yii\helpers\Url::to($url) ?>" class="dash-pill"<?= $pillTitle !== '' ? ' title="' . Html::encode($pillTitle) . '"' : '' ?>>
                <i class="bi <?= $icon ?>"></i>
                <span class="val"><?= $val ?></span>
                <span class="lbl"><?= $label ?></span>
            </a>
        <?php endforeach; ?>
    </div>
    <?php if ($teamStarters < 11): ?>
        <div class="gm-lineup-warn dash-lineup-warn">
            <i class="bi bi-exclamation-triangle" aria-hidden="true"></i>
            <?= Html::encode(Yii::t('app', 'Incomplete lineup: {n}/11 selected', ['n' => $teamStarters])) ?>
            <?= Html::a(Yii::t('app', 'Complete the lineup'), ['/formation/view'], ['class' => 'gm-lineup-warn-link']) ?>
        </div>
    <?php endif; ?>

    <?php if ($timeTravelEnabled): ?>
        <div class="d-flex gap-2 mb-4 flex-wrap">
            <?= Html::beginForm(['/test-time/advance-day'], 'post', ['class' => 'd-inline']) ?>
            <button type="submit"
                class="btn btn-outline-warning btn-sm"
                data-gm-confirm="<?= Html::encode(Yii::t('app', 'Test operation: advance by 1 day?')) ?>">
                <i class="bi bi-fast-forward"></i> <?= Yii::t('app', '+1 day (test)') ?>
            </button>
            <?= Html::endForm() ?>
        </div>
    <?php endif; ?>

    <!-- ── Oggi + Questa settimana: tutto ciò che chiede un'azione ora ── -->
    <div class="dash-today-row">
        <section class="dash-today">
            <div class="dash-today-head">
                <h2><i class="bi bi-exclamation-diamond-fill"></i> <?= Yii::t('app', 'Today') ?></h2>
            </div>

            <?php if ($seasonEnded): ?>
                <?= $this->render('_season_end', ['status' => $seasonStatus]) ?>
            <?php elseif (!empty($seasonReview)): ?>
                <?= $this->render('_season_review', ['review' => $seasonReview]) ?>
            <?php endif; ?>

            <?php if ($isLiveNow): ?>
                <div class="dash-live-banner">
                    <div class="msg"><span class="badge-live"><?= Yii::t('app', 'LIVE') ?></span> <?= Yii::t('app', 'Match in progress — your team is on the pitch!') ?></div>
                    <?= Html::a('<i class="bi bi-play-circle-fill me-1"></i>' . Yii::t('app', 'Follow live'), ['/fixture/live', 'id' => $nextFixture->id], ['class' => 'btn-gold', 'encode' => false]) ?>
                </div>
            <?php elseif ($nextFixture): ?>
                <?php
                $sides = FixtureViewHelper::orderedSides($nextFixture, (int) $team->id);
                $route = FixtureViewHelper::primaryMatchRoute($nextFixture);
                ?>
                <div class="dash-next-match">
                    <div class="teams">
                        <span class="crest-mini"><?= $crest($sides['home'], 24, 27) ?></span> <?= Html::encode($sides['home']->name) ?>
                        <span class="vs"><?= Yii::t('app', 'vs') ?></span>
                        <span class="crest-mini"><?= $crest($sides['away'], 24, 27) ?></span> <?= Html::encode($sides['away']->name) ?>
                    </div>
                    <div class="when">
                        <strong><?= date('d/m · H:i', $nextFixture->match_date) ?></strong>
                        <?= Html::encode(FixtureViewHelper::competitionLabel($nextFixture)) ?>
                    </div>
                    <?= Html::a('<i class="bi bi-calendar-event me-1"></i>' . Yii::t('app', 'Calendar'), $route, ['class' => 'btn-ghost', 'encode' => false]) ?>
                </div>
            <?php elseif (!$seasonEnded): ?>
                <p class="text-muted-gm small mb-0"><?= Yii::t('app', 'No matches scheduled.') ?></p>
            <?php endif; ?>

            <?php if (!empty($dailyActions)): ?>
                <div class="dash-today-section">
                    <h3><?= $seasonEnded ? Yii::t('app', 'To do before the start') : Yii::t('app', 'Recommended actions') ?> <span class="count"><?= count($dailyActions) ?></span></h3>
                    <?php foreach ($dailyActions as $action):
                        $color = $urgencyColor[$action['urgency']] ?? 'var(--text-secondary)';
                        $ico   = $urgencyIcon[$action['urgency']] ?? 'bi-circle';
                    ?>
                        <a href="<?= Html::encode($action['url']) ?>" class="dash-action-row">
                            <i class="bi <?= Html::encode($action['icon']) ?> mt-1 flex-shrink-0" style="color:<?= $color ?>;font-size:.9rem"></i>
                            <span class="lbl"><?= Html::encode($action['label']) ?></span>
                            <i class="bi <?= $ico ?> flex-shrink-0 mt-1" style="color:<?= $color ?>;font-size:.75rem;opacity:.7"></i>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?php if (!empty($urgentContracts)): ?>
                <div class="dash-today-section">
                    <h3><?= Yii::t('app', 'Expiring contracts') ?> — <?= Yii::t('app', 'urgent') ?> <span class="count"><?= count($urgentContracts) ?></span></h3>
                    <?php foreach ($urgentContracts as [$ec, $rem]): $contractPlayer = $ec->player; ?>
                        <div class="dash-contract-chip">
                            <span>
                                <?php if ($contractPlayer): ?>
                                    <?= Html::a(Html::encode($contractPlayer->name), ['/contract/view', 'player_id' => $contractPlayer->id], ['class' => 'name']) ?>
                                <?php else: ?>
                                    <span class="name">-</span>
                                <?php endif; ?>
                                <span class="pos"><?= Html::encode($contractPlayer->position ?? '') ?></span>
                            </span>
                            <span class="left"><?= $rem <= 0 ? Yii::t('app', 'Expired') : $rem . ' ' . Yii::t('app', 'season(s) left') ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

        <!-- ── Questa settimana: enfasi media ── -->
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
            <section class="gm-card dash-week-card">
                <h2><i class="bi bi-calendar-week-fill" style="color:var(--gold)"></i> <?= Yii::t('app', 'Weekly Missions') ?>
                    <span style="font-weight:400;color:var(--text-secondary);font-size:.85rem"><?= Yii::t('app', '{done} of {total} completed', ['done' => $weekDone, 'total' => count($weeklyMissions)]) ?></span>
                </h2>
                <?php foreach ($weeklyMissions as $m): ?>
                    <?php
                    $pct = $m['target'] > 0 ? min(100, (int) round($m['current'] / $m['target'] * 100)) : 0;
                    $color = $tierColors[$m['tier']] ?? 'var(--gold)';
                    ?>
                    <div class="dash-mission">
                        <div class="dash-mission-row">
                            <div class="dash-mission-label">
                                <span class="ic"><?= $m['icon'] ?></span>
                                <span class="t<?= $m['completed'] ? ' done' : '' ?>"><?= Html::encode($m['title']) ?></span>
                                <span class="dash-tier" style="color:<?= $color ?>"><?= Html::encode($tierLabels[$m['tier']] ?? $m['tier']) ?></span>
                            </div>
                            <span class="dash-mission-count"><?= $m['current'] ?>/<?= $m['target'] ?></span>
                        </div>
                        <div class="dash-bar"><span style="width:<?= $pct ?>%;background:<?= $color ?>"></span></div>
                        <div class="dash-mission-desc"><?= Html::encode($m['desc']) ?></div>
                    </div>
                <?php endforeach; ?>
            </section>
        <?php endif; ?>
    </div>

    <!-- ── Riferimento: informazione stabile, volutamente in secondo piano ── -->
    <p class="dash-ref-label"><i class="bi bi-archive"></i> <?= Yii::t('app', 'Reference') ?></p>
    <div class="dash-ref-grid">

        <div class="dash-ref-card">
            <h4><span><i class="bi bi-clock-history"></i><?= Yii::t('app', 'Recent results') ?></span><?= Html::a(Yii::t('app', 'All'), ['/fixture/index']) ?></h4>
            <?php if (empty($recentFixtures)): ?>
                <p class="dash-ref-empty"><?= Yii::t('app', 'No matches played yet. The season has not started.') ?></p>
            <?php else: ?>
                <?php foreach ($recentFixtures as $f):
                    $isHome  = $f->home_team_id === $team->id;
                    $myScore = $isHome ? $f->home_score : $f->away_score;
                    $opScore = $isHome ? $f->away_score : $f->home_score;
                    $result  = $myScore > $opScore ? 'W' : ($myScore < $opScore ? 'L' : 'D');
                    $colors  = ['W' => '#10b981', 'D' => '#f59e0b', 'L' => '#ef4444'];
                    $resultLabels = ['W' => Yii::t('app', 'W'), 'D' => Yii::t('app', 'D'), 'L' => Yii::t('app', 'L')];
                    $opponent = $isHome ? $f->awayTeam->name : $f->homeTeam->name;
                    $isFriendly = $f->competition?->type === 'friendly';
                ?>
                    <div class="dash-ref-row">
                        <span class="dash-result" style="color:<?= $colors[$result] ?>"><?= Html::encode($resultLabels[$result]) ?></span>
                        <span style="color:var(--text-secondary);min-width:2.6rem"><?= date('d/m', $f->match_date) ?></span>
                        <span style="flex:1" class="text-truncate"><?= $isHome ? Yii::t('app', 'vs') . ' ' : '@ ' ?><?= Html::encode($opponent) ?></span>
                        <?php if ($isFriendly): ?><span class="badge bg-dark text-muted-gm" style="font-size:.5rem"><?= Yii::t('app', 'FR') ?></span><?php endif; ?>
                        <span style="font-weight:700;color:<?= $colors[$result] ?>"><?= $myScore ?>–<?= $opScore ?></span>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>

        <?php if (!empty($latestNews)): ?>
            <div class="dash-ref-card">
                <h4><span><i class="bi bi-bell"></i><?= Yii::t('app', 'News') ?></span><?= Html::a(Yii::t('app', 'All'), ['/news/index']) ?></h4>
                <?php foreach ($latestNews as $item): ?>
                    <div class="dash-ref-row">
                        <span class="dash-ref-icon"><?= Html::encode($item->icon) ?></span>
                        <div style="flex:1;min-width:0">
                            <div style="font-weight:700;color:<?= $item->priority > 0 ? 'var(--gold)' : 'var(--text-primary)' ?>"><?= Html::encode($item->title) ?></div>
                            <?= $this->render('//news/_digest', ['item' => $item]) ?>
                        </div>
                        <span style="color:var(--text-secondary);font-size:.68rem;white-space:nowrap"><?= date('H:i', $item->created_at) ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <div class="dash-ref-card">
            <h4><span><i class="bi bi-trophy-fill"></i><?= Yii::t('app', 'Today & Achievements') ?></span><?= Html::a(Yii::t('app', 'Objectives'), ['/site/objectives']) ?></h4>
            <?php foreach ($allObjectives as $code => $label): ?>
                <div class="dash-ref-row">
                    <?php if (in_array($code, $objClaimable, true)): ?>
                        <i class="bi bi-check-circle-fill" style="color:var(--accent-green)" aria-hidden="true"></i>
                        <span style="flex:1;color:var(--accent-green)"><?= Html::encode($label) ?></span>
                        <?= $this->render('_claim_mission', ['code' => $code, 'label' => $label, 'amount' => $objReward, 'return' => 'dashboard']) ?>
                    <?php elseif (in_array($code, $todayObjectives, true)): ?>
                        <i class="bi bi-check-circle-fill" style="color:var(--accent-green)"></i>
                        <span style="flex:1;color:var(--accent-green);text-decoration:line-through"><?= Html::encode($label) ?></span>
                    <?php else: ?>
                        <i class="bi bi-circle" style="color:var(--text-secondary)"></i>
                        <span style="flex:1"><?= Html::encode($label) ?></span>
                        <span style="color:var(--gold);font-size:.68rem">+€<?= number_format($objReward, 0, ',', '.') ?></span>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
            <?php if ($objStreak > 0): ?>
                <div class="dash-ref-row" title="<?= Html::encode(Yii::t('app', 'Consecutive days with all missions done')) ?>">
                    <span style="font-size:1rem">🔥</span><span style="flex:1;color:var(--accent-green)"><?= (int) $objStreak ?> <?= Yii::t('app', 'day streak') ?></span>
                </div>
            <?php endif; ?>
            <?php foreach ($recentAchievements as $ach):
                $def = $catalogue[$ach->code] ?? null;
                if (!$def) continue;
            ?>
                <div class="dash-ref-row" style="border-top:1px solid rgba(255,255,255,.08);margin-top:.3rem;padding-top:.6rem">
                    <span style="font-size:1rem"><?= $def['icon'] ?></span>
                    <div style="flex:1">
                        <div style="font-weight:700;color:var(--gold);line-height:1.2"><?= Html::encode($def['title']) ?></div>
                        <div style="font-size:.66rem;color:var(--text-secondary)"><?= date('d/m', $ach->unlocked_at) ?></div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <div class="dash-ref-card">
            <h4><span><i class="bi bi-calendar2-event"></i><?= Yii::t('app', 'After the next match') ?></span></h4>
            <?php if ($followingFixture):
                $sides = FixtureViewHelper::orderedSides($followingFixture, (int) $team->id);
                $opponent = $sides['homeIsMine'] ? $sides['away'] : $sides['home'];
            ?>
                <div class="dash-ref-row">
                    <span style="flex:1"><?= $sides['homeIsMine'] ? '@ ' : Yii::t('app', 'vs') . ' ' ?><?= Html::encode($opponent->name) ?></span>
                    <span style="color:var(--text-secondary)"><?= date('d/m', $followingFixture->match_date) ?></span>
                </div>
                <div style="font-size:.7rem;color:var(--text-secondary);margin-top:.2rem"><?= Html::encode(FixtureViewHelper::competitionLabel($followingFixture)) ?></div>
            <?php else: ?>
                <p class="dash-ref-empty"><?= Yii::t('app', 'No further matches scheduled.') ?></p>
            <?php endif; ?>
        </div>

        <div class="dash-ref-card">
            <h4><span><i class="bi bi-star"></i><?= Yii::t('app', 'Top player') ?></span><?= Html::a(Yii::t('app', 'Squad'), ['/team/view']) ?></h4>
            <?php foreach ($top3 as $p): ?>
                <div class="dash-ref-row">
                    <span class="dash-pos pos-<?= strtolower($p->position) ?>"><?= $p->position ?></span>
                    <span style="flex:1" class="text-truncate"><?= Html::encode($p->name) ?></span>
                    <span style="color:var(--gold)">OVR <?= $p->getNaturalOverall() ?></span>
                </div>
            <?php endforeach; ?>
        </div>

        <?php if (!empty($laterContracts)): ?>
            <div class="dash-ref-card">
                <h4><span><i class="bi bi-file-earmark-text"></i><?= Yii::t('app', 'Expiring contracts') ?> — <?= Yii::t('app', 'later') ?></span><?= Html::a(Yii::t('app', 'Manage'), ['/contract/index']) ?></h4>
                <?php foreach ($laterContracts as [$ec, $rem]): $contractPlayer = $ec->player; ?>
                    <div class="dash-ref-row">
                        <span style="flex:1"><?= Html::encode($contractPlayer->name ?? '-') ?> <span style="color:var(--text-secondary);font-size:.68rem"><?= Html::encode($contractPlayer->position ?? '') ?></span></span>
                        <span style="color:#f97316"><?= $rem ?> <?= Yii::t('app', 'season(s) left') ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

    </div>

<?php endif; ?>
