<?php

declare(strict_types=1);

/** @var yii\web\View $this */

use app\models\Competition;
use app\models\ManagerMessage;
use app\models\Team;
use app\models\TransferOffer;
use app\models\User;
use app\assets\HeaderNotificationsAsset;
use app\assets\IconNavAsset;
use app\components\NewsService;
use yii\bootstrap5\NavBar;
use yii\helpers\Html;
use yii\helpers\Json;
use yii\helpers\Url;

/** @var User|null $identity */
$identity = Yii::$app->user->identity;
$isAdmin  = $identity && $identity->isAdmin();
$identityTeam = ($identity && !$isAdmin) ? Team::findOne(['user_id' => (int) $identity->id]) : null;

if ($identity && !$isAdmin) {
    HeaderNotificationsAsset::register($this);
    IconNavAsset::register($this);
}

if ($isAdmin):
    // SIP-0307 lot 13: admin bar. The sections moved to the grouped side menu (_admin_side.php).
    $adminSeason = (int) Competition::find()->min('season');
?>
<header class="ad-top">
    <button class="ad-menu-btn" type="button" aria-label="<?= Html::encode(Yii::t('app', 'Admin menu')) ?>" aria-expanded="false" aria-controls="ad-side"><i class="bi bi-list"></i></button>
    <a class="gm-brand" href="<?= Url::to(['/admin/index']) ?>"><img src="<?= Yii::getAlias('@web/img/favicon.svg') ?>" alt=""><span class="ad-brand-text">GOLD <span>MANAGER</span></span></a>
    <span class="ad-badge">ADMIN</span>
    <span class="ad-season"><?= Html::encode(Yii::t('app', 'Season {n}', ['n' => $adminSeason])) ?> · <?= Html::encode(Yii::$app->formatter->asDate(time(), 'medium')) ?></span>
    <div class="ad-who">
        <i class="bi bi-person-circle" aria-hidden="true"></i><strong><?= Html::encode($identity->username) ?></strong>
        <a class="ad-icon-link" href="<?= Url::to(['/user/profile']) ?>" title="<?= Html::encode(Yii::t('app', 'Profile')) ?>" aria-label="<?= Html::encode(Yii::t('app', 'Profile')) ?>"><i class="bi bi-person-badge"></i></a>
        <a class="ad-icon-link" href="<?= Url::to(['/user/settings']) ?>" title="<?= Html::encode(Yii::t('app', 'Settings')) ?>" aria-label="<?= Html::encode(Yii::t('app', 'Settings')) ?>"><i class="bi bi-gear"></i></a>
        <?= Html::beginForm(['/site/logout'], 'post', ['class' => 'ad-logout'])
            . Html::submitButton('<i class="bi bi-box-arrow-right" aria-hidden="true"></i><span class="visually-hidden">' . Html::encode(Yii::t('app', 'Logout')) . '</span>', [
                'class' => 'ad-icon-link',
                'title' => Yii::t('app', 'Logout'),
            ])
            . Html::endForm() ?>
    </div>
</header>
<?php elseif (Yii::$app->user->isGuest): ?>
<header id="header">
    <?php NavBar::begin([
        'brandLabel' => 'GOLD <span class="text-white">MANAGER</span>',
        'brandUrl'   => Yii::$app->homeUrl,
        'options'    => ['class' => 'navbar-expand-md navbar-dark fixed-top'],
    ]) ?>

    <div class="navbar-nav ms-auto align-items-center">
        <?= Html::a(Yii::t('app', 'Login'), ['/site/login'], ['class' => 'nav-link']) ?>
        <?= Html::a(Yii::t('app', 'Register'), ['/site/register'], ['class' => 'btn btn-gold ms-lg-3']) ?>
    </div>

    <?php NavBar::end() ?>
</header>
<?php else:
    $pending = 0;
    if ($identityTeam) {
        $pending = (int) TransferOffer::find()
            ->where(['to_team_id' => $identityTeam->id, 'status' => 'pending'])
            ->andWhere(['>', 'expires_at', time()])
            ->count();
    }
    $unreadNews = NewsService::unreadCount((int) $identity->id);
    $unreadMessages = ManagerMessage::unreadCount((int) $identity->id);

    // Gruppo e pillola della pagina corrente: il sottomenu resta aperto e la
    // voce selezionata resta evidenziata invece di richiudersi ad ogni navigazione.
    $currentController = Yii::$app->controller->id;
    $currentRoute = $currentController . '/' . (Yii::$app->controller->action->id ?? '');
    $exactRouteGroups = [
        'academy/scouting' => 'scouting',
        'standing/youth' => 'academy',
        'team/profile' => 'club',
    ];
    $controllerGroups = [
        'academy' => 'academy', 'standing' => 'league',
        'team' => 'team', 'training' => 'team', 'formation' => 'team', 'contract' => 'team',
        'scouting' => 'scouting', 'fixture' => 'league', 'stats' => 'league',
        'cup' => 'cups', 'hall-of-fame' => 'cups', 'friendly' => 'cups',
        'economy' => 'finance', 'bank' => 'finance', 'bankruptcy' => 'finance',
        'staff' => 'club', 'sponsor' => 'club',
        'transfer' => 'market', 'message' => 'messages',
    ];
    $activeGroup = $exactRouteGroups[$currentRoute] ?? ($controllerGroups[$currentController] ?? null);
    $grp = static function (string $key) use ($activeGroup): string {
        return $activeGroup === $key ? ' expanded' : '';
    };
    $cur = static function (string $route) use ($currentRoute): string {
        return $currentRoute === $route ? ' class="current"' : '';
    };

    // SIP-0312: stessa navigazione del desktop, letta come struttura dati per
    // alimentare la bottom nav mobile (drill-down a 2 livelli). Nessun nuovo
    // link/etichetta/badge: solo riuso di quanto calcolato sopra.
    $mobileNav = [
        ['type' => 'group', 'key' => 'team', 'icon' => 'bi-people', 'label' => Yii::t('app', 'Team'), 'children' => [
            ['route' => 'team/view', 'url' => ['/team/view'], 'icon' => 'bi-people-fill', 'label' => Yii::t('app', 'Squad')],
            ['route' => 'training/index', 'url' => ['/training/index'], 'icon' => 'bi-lightning-charge', 'label' => Yii::t('app', 'Training')],
            ['route' => 'formation/view', 'url' => ['/formation/view'], 'icon' => 'bi-grid-3x3', 'label' => Yii::t('app', 'Tactic')],
            ['route' => 'contract/index', 'url' => ['/contract/index'], 'icon' => 'bi-file-earmark-text', 'label' => Yii::t('app', 'Contracts')],
        ]],
        ['type' => 'group', 'key' => 'scouting', 'icon' => 'bi-binoculars', 'label' => Yii::t('app', 'Scouting'), 'children' => [
            ['route' => 'scouting/index', 'url' => ['/scouting/index'], 'icon' => 'bi-person-badge', 'label' => Yii::t('app', 'First team')],
            ['route' => 'academy/scouting', 'url' => ['/academy/scouting'], 'icon' => 'bi-mortarboard', 'label' => Yii::t('app', 'Youth')],
        ]],
        ['type' => 'group', 'key' => 'league', 'icon' => 'bi-calendar-event', 'label' => Yii::t('app', 'League'), 'children' => [
            ['route' => 'fixture/index', 'url' => ['/fixture/index'], 'icon' => 'bi-list-ul', 'label' => Yii::t('app', 'Calendar')],
            ['route' => 'standing/index', 'url' => ['/standing/index'], 'icon' => 'bi-bar-chart', 'label' => Yii::t('app', 'Standings')],
            ['route' => 'stats/scorers', 'url' => ['/stats/scorers'], 'icon' => 'bi-graph-up-arrow', 'label' => Yii::t('app', 'Statistics')],
        ]],
        ['type' => 'group', 'key' => 'cups', 'icon' => 'bi-trophy', 'label' => Yii::t('app', 'Cups'), 'children' => [
            ['route' => 'cup/national', 'url' => ['/cup/national'], 'icon' => 'bi-award', 'label' => Yii::t('app', 'National Cup')],
            ['route' => 'cup/champions', 'url' => ['/cup/champions'], 'icon' => 'bi-globe2', 'label' => Yii::t('app', 'Champions Cup')],
            ['route' => 'hall-of-fame/index', 'url' => ['/hall-of-fame/index'], 'icon' => 'bi-stars', 'label' => Yii::t('app', 'Hall of Fame')],
            ['route' => 'friendly/index', 'url' => ['/friendly/index'], 'icon' => 'bi-play-circle', 'label' => Yii::t('app', 'Friendlies')],
        ]],
        ['type' => 'group', 'key' => 'academy', 'icon' => 'bi-mortarboard', 'label' => Yii::t('app', 'Youth Academy'), 'children' => [
            ['route' => 'academy/index', 'url' => ['/academy/index'], 'icon' => 'bi-house-door', 'label' => Yii::t('app', 'Overview')],
            ['route' => 'academy/roster', 'url' => ['/academy/roster'], 'icon' => 'bi-people', 'label' => Yii::t('app', 'Youth Roster')],
            ['route' => 'academy/matches', 'url' => ['/academy/matches'], 'icon' => 'bi-trophy', 'label' => Yii::t('app', 'Primavera League')],
            ['route' => 'standing/youth', 'url' => ['/standing/youth'], 'icon' => 'bi-list-ol', 'label' => Yii::t('app', 'Primavera Standings')],
        ]],
        ['type' => 'group', 'key' => 'finance', 'icon' => 'bi-graph-up', 'label' => Yii::t('app', 'Finance'), 'children' => [
            ['route' => 'economy/index', 'url' => ['/economy/index'], 'icon' => 'bi-cash-stack', 'label' => Yii::t('app', 'Economy')],
            ['route' => 'economy/movements', 'url' => ['/economy/movements'], 'icon' => 'bi-receipt', 'label' => Yii::t('app', 'Movements')],
            ['route' => 'bank/index', 'url' => ['/bank/index'], 'icon' => 'bi-bank', 'label' => Yii::t('app', 'Bank')],
        ]],
        ['type' => 'group', 'key' => 'club', 'icon' => 'bi-building-gear', 'label' => Yii::t('app', 'Club'), 'children' => array_values(array_filter([
            ['route' => 'staff/view', 'url' => ['/staff/view'], 'icon' => 'bi-person-badge', 'label' => Yii::t('app', 'Staff')],
            ['route' => 'sponsor/index', 'url' => ['/sponsor/index'], 'icon' => 'bi-briefcase', 'label' => Yii::t('app', 'Sponsor')],
            $identityTeam ? ['route' => 'team/profile', 'url' => ['/team/profile', 'id' => $identityTeam->id], 'icon' => 'bi-person-vcard', 'label' => Yii::t('app', 'Public profile')] : null,
        ]))],
        ['type' => 'direct', 'key' => 'infra', 'controller' => 'stadium', 'url' => ['/stadium/view'], 'icon' => 'bi-buildings', 'label' => Yii::t('app', 'Infrastructure')],
        ['type' => 'group', 'key' => 'market', 'icon' => 'bi-shop', 'label' => Yii::t('app', 'Market'), 'badge' => $pending, 'children' => [
            ['route' => 'transfer/market', 'url' => ['/transfer/market'], 'icon' => 'bi-shop', 'label' => Yii::t('app', 'Market')],
            ['route' => 'transfer/loans', 'url' => ['/transfer/loans'], 'icon' => 'bi-arrow-left-right', 'label' => Yii::t('app', 'Loans')],
        ]],
        ['type' => 'group', 'key' => 'messages', 'icon' => 'bi-envelope', 'label' => Yii::t('app', 'Messages'), 'badge' => $unreadMessages, 'children' => [
            ['route' => 'message/inbox', 'url' => ['/message/inbox'], 'icon' => 'bi-inbox', 'label' => Yii::t('app', 'Inbox')],
            ['route' => 'message/sent', 'url' => ['/message/sent'], 'icon' => 'bi-send', 'label' => Yii::t('app', 'Sent')],
        ]],
        ['type' => 'direct', 'key' => 'news', 'controller' => 'news', 'url' => ['/news/index'], 'icon' => 'bi-bell', 'label' => Yii::t('app', 'News'), 'badge' => $unreadNews],
    ];

    // Stato "inattivo" della bottom bar: icona/etichetta della sezione corrente.
    $mobileIdle = ['icon' => 'bi-speedometer2', 'label' => Yii::t('app', 'Dashboard')];
    if ($activeGroup !== null) {
        foreach ($mobileNav as $item) {
            if ($item['type'] === 'group' && $item['key'] === $activeGroup) {
                $mobileIdle = ['icon' => $item['icon'], 'label' => $item['label']];
                break;
            }
        }
    } elseif ($currentController === 'stadium') {
        $mobileIdle = ['icon' => 'bi-buildings', 'label' => Yii::t('app', 'Infrastructure')];
    } elseif ($currentController === 'news') {
        $mobileIdle = ['icon' => 'bi-bell', 'label' => Yii::t('app', 'News')];
    }
    $mobileHasBadge = $pending > 0 || $unreadMessages > 0 || $unreadNews > 0;

    // SIP-0291: Go hub route behind a toggle so rollout can revert to
    // the PHP-FPM stream immediately, without a new deploy.
    $notificationsStreamUrl = getenv('GM_NOTIFICATIONS_STREAM_URL') === '1'
        ? '/notifications-stream/'
        : Url::to(['/notification/stream']);
    // Config read by web/bundles/layout/header-notifications.js (non-executable JSON block).
    $headerNotificationsConfig = Json::htmlEncode([
        'enabled' => true,
        'initialUnread' => $unreadNews,
        'lastEventId' => 0,
        'streamUrl' => $notificationsStreamUrl,
        'pollUrl' => Url::to(['/notification/poll']),
        'pollMs' => 12000,
    ]);
?>
<script type="application/json" id="gm-header-notifications-config"><?= $headerNotificationsConfig ?></script>
<header class="gm-topbar">
    <a class="gm-brand" href="<?= Yii::$app->homeUrl ?>"><img src="<?= Yii::getAlias('@web/img/favicon.svg') ?>" alt=""> GOLD <span>MANAGER</span></a>
    <nav class="gm-icon-nav">
        <div class="gm-nav-group<?= $grp('team') ?>" data-group>
            <button class="gm-icon-btn" data-label="<?= Yii::t('app', 'Team') ?>" title="<?= Yii::t('app', 'Team') ?>"><i class="bi bi-people"></i></button>
            <span class="gm-nav-pills">
                <a<?= $cur('team/view') ?> href="<?= Url::to(['/team/view']) ?>"><?= Yii::t('app', 'Squad') ?></a>
                <a<?= $cur('training/index') ?> href="<?= Url::to(['/training/index']) ?>"><?= Yii::t('app', 'Training') ?></a>
                <a<?= $cur('formation/view') ?> href="<?= Url::to(['/formation/view']) ?>"><?= Yii::t('app', 'Tactic') ?></a>
                <a<?= $cur('contract/index') ?> href="<?= Url::to(['/contract/index']) ?>"><?= Yii::t('app', 'Contracts') ?></a>
                <button class="close-pill" data-close><i class="bi bi-x"></i></button>
            </span>
        </div>
        <div class="gm-nav-group<?= $grp('scouting') ?>" data-group>
            <button class="gm-icon-btn" data-label="<?= Yii::t('app', 'Scouting') ?>" title="<?= Yii::t('app', 'Scouting') ?>"><i class="bi bi-binoculars"></i></button>
            <span class="gm-nav-pills">
                <a<?= $cur('scouting/index') ?> href="<?= Url::to(['/scouting/index']) ?>"><?= Yii::t('app', 'First team') ?></a>
                <a<?= $cur('academy/scouting') ?> href="<?= Url::to(['/academy/scouting']) ?>"><?= Yii::t('app', 'Youth') ?></a>
                <button class="close-pill" data-close><i class="bi bi-x"></i></button>
            </span>
        </div>
        <div class="gm-nav-group<?= $grp('league') ?>" data-group>
            <button class="gm-icon-btn" data-label="<?= Yii::t('app', 'League') ?>" title="<?= Yii::t('app', 'League') ?>"><i class="bi bi-calendar-event"></i></button>
            <span class="gm-nav-pills">
                <a<?= $cur('fixture/index') ?> href="<?= Url::to(['/fixture/index']) ?>"><?= Yii::t('app', 'Calendar') ?></a>
                <a<?= $cur('standing/index') ?> href="<?= Url::to(['/standing/index']) ?>"><?= Yii::t('app', 'Standings') ?></a>
                <a<?= $cur('stats/scorers') ?> href="<?= Url::to(['/stats/scorers']) ?>"><?= Yii::t('app', 'Statistics') ?></a>
                <button class="close-pill" data-close><i class="bi bi-x"></i></button>
            </span>
        </div>
        <div class="gm-nav-group<?= $grp('cups') ?>" data-group>
            <button class="gm-icon-btn" data-label="<?= Yii::t('app', 'Cups') ?>" title="<?= Yii::t('app', 'Cups') ?>"><i class="bi bi-trophy"></i></button>
            <span class="gm-nav-pills">
                <a<?= $cur('cup/national') ?> href="<?= Url::to(['/cup/national']) ?>"><?= Yii::t('app', 'National Cup') ?></a>
                <a<?= $cur('cup/champions') ?> href="<?= Url::to(['/cup/champions']) ?>"><?= Yii::t('app', 'Champions Cup') ?></a>
                <a<?= $cur('hall-of-fame/index') ?> href="<?= Url::to(['/hall-of-fame/index']) ?>"><?= Yii::t('app', 'Hall of Fame') ?></a>
                <a<?= $cur('friendly/index') ?> href="<?= Url::to(['/friendly/index']) ?>"><?= Yii::t('app', 'Friendlies') ?></a>
                <button class="close-pill" data-close><i class="bi bi-x"></i></button>
            </span>
        </div>
        <div class="gm-nav-group<?= $grp('academy') ?>" data-group>
            <button class="gm-icon-btn" data-label="<?= Yii::t('app', 'Youth Academy') ?>" title="<?= Yii::t('app', 'Youth Academy') ?>"><i class="bi bi-mortarboard"></i></button>
            <span class="gm-nav-pills">
                <a<?= $cur('academy/index') ?> href="<?= Url::to(['/academy/index']) ?>"><?= Yii::t('app', 'Overview') ?></a>
                <a<?= $cur('academy/roster') ?> href="<?= Url::to(['/academy/roster']) ?>"><?= Yii::t('app', 'Youth Roster') ?></a>
                <a<?= $cur('academy/matches') ?> href="<?= Url::to(['/academy/matches']) ?>"><?= Yii::t('app', 'Primavera League') ?></a>
                <a<?= $cur('standing/youth') ?> href="<?= Url::to(['/standing/youth']) ?>"><?= Yii::t('app', 'Primavera Standings') ?></a>
                <button class="close-pill" data-close><i class="bi bi-x"></i></button>
            </span>
        </div>
        <div class="gm-nav-group<?= $grp('finance') ?>" data-group>
            <button class="gm-icon-btn" data-label="<?= Yii::t('app', 'Finance') ?>" title="<?= Yii::t('app', 'Finance') ?>"><i class="bi bi-graph-up"></i></button>
            <span class="gm-nav-pills">
                <a<?= $cur('economy/index') ?> href="<?= Url::to(['/economy/index']) ?>"><?= Yii::t('app', 'Economy') ?></a>
                <a<?= $cur('economy/movements') ?> href="<?= Url::to(['/economy/movements']) ?>"><?= Yii::t('app', 'Movements') ?></a>
                <a<?= $cur('bank/index') ?> href="<?= Url::to(['/bank/index']) ?>"><?= Yii::t('app', 'Bank') ?></a>
                <button class="close-pill" data-close><i class="bi bi-x"></i></button>
            </span>
        </div>
        <div class="gm-nav-group<?= $grp('club') ?>" data-group>
            <button class="gm-icon-btn" data-label="<?= Yii::t('app', 'Club') ?>" title="<?= Yii::t('app', 'Club') ?>"><i class="bi bi-building-gear"></i></button>
            <span class="gm-nav-pills">
                <a<?= $cur('staff/view') ?> href="<?= Url::to(['/staff/view']) ?>"><?= Yii::t('app', 'Staff') ?></a>
                <a<?= $cur('sponsor/index') ?> href="<?= Url::to(['/sponsor/index']) ?>"><?= Yii::t('app', 'Sponsor') ?></a>
                <?php if ($identityTeam): ?>
                <a<?= $cur('team/profile') ?> href="<?= Url::to(['/team/profile', 'id' => $identityTeam->id]) ?>"><?= Yii::t('app', 'Public profile') ?></a>
                <?php endif; ?>
                <button class="close-pill" data-close><i class="bi bi-x"></i></button>
            </span>
        </div>
        <a class="gm-icon-btn<?= $currentController === 'stadium' ? ' active' : '' ?>" href="<?= Url::to(['/stadium/view']) ?>" data-label="<?= Yii::t('app', 'Infrastructure') ?>" title="<?= Yii::t('app', 'Infrastructure') ?>"><i class="bi bi-buildings"></i></a>
        <div class="gm-nav-group<?= $grp('market') ?>" data-group>
            <button class="gm-icon-btn" data-label="<?= Yii::t('app', 'Market') ?>" title="<?= Yii::t('app', 'Market') ?>">
                <i class="bi bi-shop"></i>
                <?php if ($pending > 0): ?><span class="gm-badge"><?= min($pending, 99) ?></span><?php endif; ?>
            </button>
            <span class="gm-nav-pills">
                <a<?= $cur('transfer/market') ?> href="<?= Url::to(['/transfer/market']) ?>"><?= Yii::t('app', 'Market') ?></a>
                <a<?= $cur('transfer/loans') ?> href="<?= Url::to(['/transfer/loans']) ?>"><?= Yii::t('app', 'Loans') ?></a>
                <button class="close-pill" data-close><i class="bi bi-x"></i></button>
            </span>
        </div>
        <div class="gm-nav-group<?= $grp('messages') ?>" data-group>
            <button class="gm-icon-btn" data-label="<?= Yii::t('app', 'Messages') ?>" title="<?= Yii::t('app', 'Messages') ?>">
                <i class="bi bi-envelope"></i>
                <?php if ($unreadMessages > 0): ?><span class="gm-badge"><?= min($unreadMessages, 99) ?></span><?php endif; ?>
            </button>
            <span class="gm-nav-pills">
                <a<?= $cur('message/inbox') ?> href="<?= Url::to(['/message/inbox']) ?>"><?= Yii::t('app', 'Inbox') ?></a>
                <a<?= $cur('message/sent') ?> href="<?= Url::to(['/message/sent']) ?>"><?= Yii::t('app', 'Sent') ?></a>
                <button class="close-pill" data-close><i class="bi bi-x"></i></button>
            </span>
        </div>
        <a id="gm-news-bell" href="<?= Url::to(['/news/index']) ?>" class="gm-icon-btn<?= $currentController === 'news' ? ' active' : '' ?>" data-label="<?= Yii::t('app', 'News') ?>" title="<?= Yii::t('app', 'News') ?>">
            <i id="gm-news-bell-icon" class="bi bi-bell<?= $unreadNews > 0 ? '-fill' : '' ?>" style="<?= $unreadNews > 0 ? 'color:var(--gold)' : '' ?>"></i>
            <span id="gm-news-bell-badge" class="gm-badge" style="display:<?= $unreadNews > 0 ? 'flex' : 'none' ?>"><?= $unreadNews > 0 ? min($unreadNews, 99) : '' ?></span>
        </a>
    </nav>
    <div class="gm-identity">
        <a class="gm-who-link" href="<?= Url::to(['/user/profile']) ?>">
            <div class="gm-crest" style="background-image:url('<?= Yii::getAlias('@web/img/crest.svg') ?>')" aria-hidden="true"></div>
            <div class="gm-who">
                <strong><?= Html::encode($identity->username) ?></strong>
                <?php if (!empty($identity->country_code)): ?>
                <small><?= Html::encode(strtoupper((string) $identity->country_code)) ?></small>
                <?php endif; ?>
            </div>
        </a>
        <?= Html::beginForm(['/site/logout'])
            . Html::submitButton('<i class="bi bi-box-arrow-right"></i>', ['class' => 'gm-logout', 'title' => Yii::t('app', 'Logout'), 'style' => 'background:none;border:none;padding:0'])
            . Html::endForm()
        ?>
    </div>
</header>

<nav class="gm-bottom-nav is-idle" id="gmBottomNav">
    <button type="button" class="gbn-main" id="gbnMain"
            data-label-idle="<?= Html::encode(Yii::t('app', 'Menu')) ?>"
            data-label-open="<?= Html::encode(Yii::t('app', 'Close')) ?>"
            data-label-back="<?= Html::encode(Yii::t('app', 'Back')) ?>"
            aria-label="<?= Html::encode(Yii::t('app', 'Menu')) ?>">
        <i class="bi bi-grid-1x2-fill" id="gbnMainIcon"></i>
        <small id="gbnMainLabel"><?= Html::encode(Yii::t('app', 'Menu')) ?></small>
        <?php if ($mobileHasBadge): ?><span class="gbn-dot" title="<?= Html::encode(Yii::t('app', 'Unread notifications')) ?>"></span><?php endif; ?>
    </button>
    <div class="gbn-divider"></div>
    <div class="gbn-rail">
        <div class="gbn-idle-label" id="gbnIdleLabel">
            <i class="bi <?= $mobileIdle['icon'] ?>"></i> <span><?= Html::encode($mobileIdle['label']) ?></span>
        </div>
        <div class="gbn-categories" id="gbnCategories">
            <?php foreach ($mobileNav as $item): ?>
                <?php if ($item['type'] === 'direct'): ?>
                    <a class="gbn-cat-btn<?= $currentController === $item['controller'] ? ' current' : '' ?>" href="<?= Url::to($item['url']) ?>">
                        <i class="bi <?= $item['icon'] ?>"></i>
                        <small><?= Html::encode($item['label']) ?></small>
                        <?php if (!empty($item['badge'])): ?><span class="gbn-badge"><?= min((int) $item['badge'], 99) ?></span><?php endif; ?>
                    </a>
                <?php else: ?>
                    <button type="button" class="gbn-cat-btn<?= $activeGroup === $item['key'] ? ' current' : '' ?>" data-mobile-group="<?= $item['key'] ?>">
                        <i class="bi <?= $item['icon'] ?>"></i>
                        <small><?= Html::encode($item['label']) ?></small>
                        <?php if (!empty($item['badge'])): ?><span class="gbn-badge"><?= min((int) $item['badge'], 99) ?></span><?php endif; ?>
                    </button>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>
        <?php foreach ($mobileNav as $item): ?>
            <?php if ($item['type'] === 'group'): ?>
                <div class="gbn-children" data-mobile-children="<?= $item['key'] ?>">
                    <?php foreach ($item['children'] as $child): ?>
                        <a class="gbn-child-btn<?= $currentRoute === $child['route'] ? ' current' : '' ?>" href="<?= Url::to($child['url']) ?>">
                            <i class="bi <?= $child['icon'] ?>"></i>
                            <small><?= Html::encode($child['label']) ?></small>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        <?php endforeach; ?>
    </div>
</nav>
<?php endif; ?>
