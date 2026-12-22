<?php

declare(strict_types=1);

/** @var yii\web\View $this */

use app\models\ManagerMessage;
use app\models\Team;
use app\models\TransferOffer;
use app\models\User;
use app\assets\HeaderNotificationsAsset;
use app\assets\IconNavAsset;
use app\components\NewsService;
use yii\bootstrap5\Nav;
use yii\bootstrap5\NavBar;
use yii\helpers\Html;
use yii\helpers\Json;
use yii\helpers\Url;
use yii\web\View;

/** @var User|null $identity */
$identity = Yii::$app->user->identity;
$isAdmin  = $identity && $identity->isAdmin();
$identityTeam = ($identity && !$isAdmin) ? Team::findOne(['user_id' => (int) $identity->id]) : null;

if ($identity && !$isAdmin) {
    HeaderNotificationsAsset::register($this);
    IconNavAsset::register($this);
}

$adminItems = [
    ['label' => '<i class="bi bi-sliders"></i> ' . Yii::t('app', 'Admin Panel'),    'url' => ['/admin/index']],
    ['label' => '<i class="bi bi-activity"></i> ' . Yii::t('app', 'Activity monitor'), 'url' => ['/admin/activity']],
    ['label' => '<i class="bi bi-play-circle"></i> ' . Yii::t('app', 'Friendly'),    'url' => ['/admin/friendly']],
    ['label' => '<i class="bi bi-cpu"></i> Queue Jobs',            'url' => ['/admin/jobs']],
];

if ($isAdmin || Yii::$app->user->isGuest): ?>
<header id="header">
    <?php NavBar::begin([
        'brandLabel' => 'GOLD <span class="text-white">MANAGER</span>',
        'brandUrl'   => Yii::$app->homeUrl,
        'options'    => ['class' => 'navbar-expand-md navbar-dark fixed-top'],
    ]) ?>

    <?= Nav::widget([
        'options'      => ['class' => 'navbar-nav me-auto mb-2 mb-md-0'],
        'encodeLabels' => false,
        'items'        => Yii::$app->user->isGuest ? [] : $adminItems,
    ]) ?>

    <div class="navbar-nav ms-auto align-items-center">
        <?php if (Yii::$app->user->isGuest): ?>
            <?= Html::a(Yii::t('app', 'Login'), ['/site/login'], ['class' => 'nav-link']) ?>
            <?= Html::a(Yii::t('app', 'Register'), ['/site/register'], ['class' => 'btn btn-gold ms-lg-3']) ?>
        <?php else: ?>
            <div class="nav-item dropdown">
                <a class="nav-link dropdown-toggle fw-bold text-danger"
                   href="#" id="userDropdown" role="button"
                   data-bs-toggle="dropdown" aria-expanded="false">
                    <i class="bi bi-person-circle"></i>
                    <?= Html::encode($identity->username) ?>
                    <span class="nav-admin-badge">ADMIN</span>
                </a>
                <ul class="dropdown-menu dropdown-menu-end dropdown-menu-dark gm-card" aria-labelledby="userDropdown">
                    <li><?= Html::a('<i class="bi bi-person-badge"></i> ' . Yii::t('app', 'Profile'), ['/user/profile'], ['class' => 'dropdown-item']) ?></li>
                    <li><?= Html::a('<i class="bi bi-gear"></i> ' . Yii::t('app', 'Settings'), ['/user/settings'], ['class' => 'dropdown-item']) ?></li>
                    <li><?= Html::a('<i class="bi bi-sliders"></i> ' . Yii::t('app', 'Admin Panel'), ['/admin/index'], ['class' => 'dropdown-item']) ?></li>
                    <li><hr class="dropdown-divider"></li>
                    <li>
                        <?= Html::beginForm(['/site/logout'])
                            . Html::submitButton(
                                '<i class="bi bi-box-arrow-right"></i> ' . Yii::t('app', 'Logout'),
                                ['class' => 'dropdown-item logout text-danger']
                            )
                            . Html::endForm()
                        ?>
                    </li>
                </ul>
            </div>
        <?php endif; ?>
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

    // SIP-0291: Go hub route behind a toggle so rollout can revert to
    // the PHP-FPM stream immediately, without a new deploy.
    $notificationsStreamUrl = getenv('GM_NOTIFICATIONS_STREAM_URL') === '1'
        ? '/notifications-stream/'
        : Url::to(['/notification/stream']);
    $this->registerJs(
        'window.GM_HEADER_NOTIFICATIONS = ' . Json::htmlEncode([
            'enabled' => true,
            'initialUnread' => $unreadNews,
            'lastEventId' => 0,
            'streamUrl' => $notificationsStreamUrl,
            'pollUrl' => Url::to(['/notification/poll']),
            'pollMs' => 12000,
        ]) . ';',
        View::POS_HEAD
    );
?>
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
<?php endif; ?>
