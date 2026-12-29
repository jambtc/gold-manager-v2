<?php

declare(strict_types=1);

namespace app\controllers;

use app\components\StandingsHelper;
use app\jobs\WorldSeedJob;
use app\models\LoginForm;
use app\models\Player;
use app\models\RegisterForm;
use Yii;
use yii\filters\AccessControl;
use yii\filters\VerbFilter;
use yii\base\Security;
use yii\mail\MailerInterface;
use yii\web\Controller;
use yii\web\ErrorAction;
use yii\web\Response;

class SiteController extends Controller
{
    public function __construct(
        string $id,
        \yii\base\Module $module,
        private readonly MailerInterface $mailer,
        private readonly Security $security,
        array $config = [],
    ) {
        parent::__construct($id, $module, $config);
    }

    /**
     * {@inheritdoc}
     */
    public function behaviors(): array
    {
        return [
            'access' => [
                'class' => AccessControl::class,
                'only' => ['logout', 'register', 'objectives', 'welcome'],
                'rules' => [
                    [
                        'actions' => ['logout'],
                        'allow' => true,
                        'roles' => ['@'],
                    ],
                    [
                        'actions' => ['register'],
                        'allow' => true,
                        'roles' => ['?'],
                    ],
                    [
                        'actions' => ['pending', 'objectives', 'welcome', 'claim-mission'],
                        'allow' => true,
                        'roles' => ['@'],
                    ],
                ],
            ],
            'verbs' => [
                'class' => VerbFilter::class,
                'actions' => [
                    'logout' => ['post'],
                    'claim-mission' => ['post'],
                ],
            ],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function actions(): array
    {
        return [
            'error' => [
                'class' => ErrorAction::class,
            ],
        ];
    }

    /**
     * Displays homepage.
     *
     * @return string
     */
    public function actionIndex(): string|Response
    {
        $team         = null;
        $upcomingFixtures = [];
        $liveFixture  = null;
        $recentFixtures = [];
        $standing     = null;
        $competition  = null;
        $leagueTable  = [];

        if (!Yii::$app->user->isGuest) {
            /** @var \app\models\User $identity */
            $identity = Yii::$app->user->identity;

            if ($identity->isAdmin()) {
                return $this->redirect(['/admin/index']);
            }

            $team = \app\models\Team::findOne(['user_id' => $identity->id]);
            if ($team) {
                $team->ensureUiColors();
            }

            // Issue #38: a new manager sees the welcome page once, before the dashboard.
            if ($team && $identity->welcome_seen_at === null) {
                return $this->redirect(['/site/welcome']);
            }

            if ($team) {
                $upcomingFixtures = \app\models\Fixture::find()
                    ->alias('f')
                    ->innerJoin(\app\models\Competition::tableName() . ' c', 'c.id = f.competition_id')
                    ->where(['or', ['home_team_id' => $team->id], ['away_team_id' => $team->id]])
                    ->andWhere(['f.status' => [
                        \app\models\Fixture::STATUS_SCHEDULED,
                        \app\models\Fixture::STATUS_PLAYING,
                    ]])
                    ->andWhere(['c.type' => [
                        \app\models\Competition::TYPE_LEAGUE,
                        \app\models\Competition::TYPE_CUP,
                        \app\models\Competition::TYPE_FRIENDLY,
                        \app\models\Competition::TYPE_PLAYOFF,
                    ]])
                    ->with(['homeTeam', 'awayTeam', 'competition'])
                    ->orderBy([
                        'f.status' => SORT_DESC,
                        'f.match_date' => SORT_ASC,
                        'f.id' => SORT_ASC,
                    ])
                    ->limit(2)
                    ->all();

                foreach ($upcomingFixtures as $upcomingFixture) {
                    if ((int) $upcomingFixture->status === \app\models\Fixture::STATUS_PLAYING) {
                        $liveFixture = $upcomingFixture;
                        break;
                    }
                }

                $recentFixtures = \app\models\Fixture::find()
                    ->alias('f')
                    ->innerJoin(\app\models\Competition::tableName() . ' c', 'c.id = f.competition_id')
                    ->where(['or', ['home_team_id' => $team->id], ['away_team_id' => $team->id]])
                    ->andWhere(['status' => \app\models\Fixture::STATUS_FINISHED])
                    ->andWhere(['c.type' => ['league', 'friendly']])
                    ->orderBy(['match_date' => SORT_DESC])
                    ->limit(5)
                    ->all();

                $standing = \app\models\Standing::find()
                    ->alias('s')
                    ->innerJoin(\app\models\Competition::tableName() . ' c', 'c.id = s.competition_id')
                    ->where(['s.team_id' => $team->id, 'c.type' => 'league'])
                    ->one();

                if ($standing) {
                    $competition = \app\models\Competition::findOne($standing->competition_id);
                    $leagueTable = \app\models\Standing::find()
                        ->with('team')
                        ->where(['competition_id' => $standing->competition_id])
                        ->orderBy(StandingsHelper::orderExpression())
                        ->all();
                }

                $players = Player::find()
                    ->where(['team_id' => $team->id, 'is_youth' => 0])
                    ->orderBy(['position' => SORT_ASC, 'general_skill' => SORT_DESC])
                    ->all();
            }
        }

        $latestNews = [];
        $dailyActions = [];
        $recentAchievements = [];
        $todayObjectives = [];
        $weeklyMissions = [];
        $reputation = null;
        $expiringContracts = [];
        $expiringContractsSeason = 1;
        $featuredContractPlayerId = null;
        /** @var \app\models\User|null $me */
        $me = Yii::$app->user->isGuest ? null : Yii::$app->user->identity;
        if ($me && !$me->isAdmin()) {
            $latestNews = \app\components\NewsService::latest(Yii::$app->user->id, 3);
            $reputation = \app\models\ManagerReputation::findOne(['user_id' => Yii::$app->user->id]);
            if ($team) {
                // SIP-0213: the daily login mission. A no-op on days it was not drawn.
                \app\components\AchievementService::markDaily((int) Yii::$app->user->id, 'login_check');
                $dailyActions       = \app\components\DailyActionsBuilder::build($team);
                $recentAchievements = \app\components\AchievementService::recent((int) Yii::$app->user->id, 4);
                $todayObjectives    = \app\components\AchievementService::todayProgress((int) Yii::$app->user->id);
                $weeklyMissions     = \app\components\WeeklyMissionService::getMissions((int) Yii::$app->user->id);

                // SIP-0127: expiring contracts widget
                $expiringContractsSeason = \app\components\SeasonHelper::currentLeagueSeason();
                $expiringContracts = \app\models\Contract::find()
                    ->with('player')
                    ->where(['team_id' => $team->id, 'status' => \app\models\Contract::STATUS_ACTIVE])
                    ->andWhere(['<=', 'season_end', $expiringContractsSeason + 1])
                    ->orderBy(['season_end' => SORT_ASC])
                    ->all();
                $featuredContractPlayerId = $expiringContracts[0]->player_id ?? null;
            }
        }

        // SIP-0150: active board mandate
        $activeMandate = null;
        if ($team ?? null) {
            $activeMandate = \app\models\BoardMandate::findOne([
                'team_id' => $team->id,
                'status'  => \app\models\BoardMandate::STATUS_ACTIVE,
            ]);
        }

        // Featured match: Serie A leader's last finished fixture, replayed on the guest homepage card.
        $featuredMatch = null;
        if (Yii::$app->user->isGuest) {
            $featuredData = \app\components\FixtureViewHelper::getSerieALeaderLastFinishedFixture();
            if ($featuredData['fixture']) {
                \app\components\FixtureViewHelper::ensureUiColors($featuredData['fixture']);
                $featuredMatch = $featuredData;
            }
        }

        return $this->render('index', [
            'team'           => $team,
            'players'        => $players ?? [],
            'upcomingFixtures' => $upcomingFixtures,
            'liveFixture'    => $liveFixture,
            'recentFixtures' => $recentFixtures,
            'standing'       => $standing,
            'competition'    => $competition,
            'leagueTable'    => $leagueTable,
            'latestNews'         => $latestNews,
            'dailyActions'       => $dailyActions,
            'recentAchievements' => $recentAchievements,
            'todayObjectives'    => $todayObjectives,
            'weeklyMissions'          => $weeklyMissions,
            'reputation'              => $reputation,
            'expiringContracts'       => $expiringContracts,
            'expiringContractsSeason' => $expiringContractsSeason,
            'featuredContractPlayerId' => $featuredContractPlayerId,
            'activeMandate'           => $activeMandate,
            'featuredMatch'           => $featuredMatch,
            'seasonStatus'            => $team ? \app\components\SeasonStatusService::forTeam($team) : null,
            'seasonReview'            => $team ? \app\components\SeasonStatusService::reviewForTeam($team) : null,
        ]);
    }

    /**
     * SIP-0106: dedicated objectives & missions page.
     */
    /**
     * Public glossary/manual: meaning of skills, talents, characters and other values.
     */
    public function actionManual(): string
    {
        return $this->render('manual', [
            'talents'    => \app\components\PlayerAttributeHelper::talentDefinitions(),
            'characters' => \app\components\CharacterTraitHelper::definitions(),
        ]);
    }

    /**
     * #89: claim the reward of one completed daily mission. The page to go back to is
     * picked from a fixed list, never taken from the request as a URL.
     */
    public function actionClaimMission(): \yii\web\Response
    {
        $request = Yii::$app->request;
        $code = (string) $request->post('code', '');
        $back = (string) $request->post('return', '') === 'dashboard' ? ['/site/index'] : ['/site/objectives'];

        $amount = \app\components\DailyMissionRewardService::claim((int) Yii::$app->user->id, $code);
        if ($amount > 0) {
            Yii::$app->session->setFlash('success', Yii::t('app', '€{amount} credited: {mission}', [
                'amount' => number_format($amount, 0, ',', '.'),
                'mission' => \app\components\AchievementService::dailyObjectiveLabels()[$code] ?? $code,
            ]));
        } else {
            Yii::$app->session->setFlash('warning', Yii::t('app', 'This reward cannot be claimed: it was already claimed or the mission is not done today.'));
        }

        return $this->redirect($back);
    }

    public function actionObjectives(): string|\yii\web\Response
    {
        if (Yii::$app->user->isGuest) {
            return $this->redirect(['/site/login']);
        }
        $userId = (int) Yii::$app->user->id;
        $team   = \app\models\Team::findOne(['user_id' => $userId]);

        // SIP-0213: pass the user so today's rotating mission is listed too.
        $dailyObjectives = \app\components\AchievementService::dailyObjectives($userId);
        $todayProgress   = \app\components\AchievementService::todayProgress($userId);
        $claimableMissions = \app\components\AchievementService::claimableToday($userId);
        $weeklyMissions  = \app\components\WeeklyMissionService::getMissions($userId);
        $weeklyRewardSummary = \app\components\WeeklyMissionService::rewardSummary($userId);
        $recentAchievements = \app\components\AchievementService::recent($userId, 10);
        $reputation      = \app\models\ManagerReputation::findOne(['user_id' => $userId]);

        // SIP-0150: mandato del consiglio (spostato dalla dashboard) + posizione corrente.
        $activeMandate = null;
        $mandatePos = null;
        $mandateTotal = 0;
        if ($team) {
            $activeMandate = \app\models\BoardMandate::findOne([
                'team_id' => $team->id,
                'status'  => \app\models\BoardMandate::STATUS_ACTIVE,
            ]);
            if ($activeMandate) {
                $standing = \app\models\Standing::find()
                    ->alias('s')
                    ->innerJoinWith('competition c')
                    ->where(['s.team_id' => $team->id, 'c.type' => 'league'])
                    ->one();
                if ($standing) {
                    $mandatePos = \app\components\StandingsHelper::rankOf((int) $standing->competition_id, (int) $team->id);
                    $mandateTotal = (int) \app\models\Standing::find()
                        ->where(['competition_id' => $standing->competition_id])->count();
                }
            }
        }

        return $this->render('objectives', [
            'team'               => $team,
            'activeMandate'      => $activeMandate,
            'mandatePos'         => $mandatePos,
            'mandateTotal'       => $mandateTotal,
            'dailyObjectives'    => $dailyObjectives,
            'todayProgress'      => $todayProgress,
            'claimableMissions'  => $claimableMissions,
            'weeklyMissions'     => $weeklyMissions,
            'weeklyRewardSummary' => $weeklyRewardSummary,
            'recentAchievements' => $recentAchievements,
            'reputation'         => $reputation,
            // SIP-0213 Part A
            'dailyStreak'        => \app\components\AchievementService::currentStreak($userId),
            'rewardPerMission'   => \app\components\DailyMissionRewardService::REWARD_PER_MISSION,
            'rewardPaidToday'    => \app\components\AchievementService::rewardPaidToday($userId),
            'streakRewards'      => \app\components\MissionRewardService::STREAK_REWARDS,
        ]);
    }

    public function actionForgotPassword(): string|Response
    {
        if (!Yii::$app->user->isGuest) {
            return $this->goHome();
        }

        $email = '';
        $sent  = false;
        $error = '';

        if (Yii::$app->request->isPost) {
            $startedAt = microtime(true);
            $email = trim((string) Yii::$app->request->post('email', ''));
            $user  = \app\models\User::findByEmail($email);
            // Same answer whether or not the account exists, so the page cannot
            // be used to find out which emails are registered.
            $sent  = true;
            if ($user) {
                $user->generatePasswordResetToken();
                if ($user->save(false)) {
                    $resetUrl = Yii::$app->urlManager->createAbsoluteUrl([
                        '/site/reset-password',
                        'token' => $user->password_reset_token,
                    ]);
                    try {
                        // The email goes out in the language the user saved, not the visitor's browser one.
                        \app\components\UserLanguage::run($user, fn () => $this->mailer->compose('passwordResetToken', ['user' => $user, 'resetUrl' => $resetUrl])
                            ->setFrom([Yii::$app->params['senderEmail'] => Yii::$app->params['senderName'] ?? 'Gold Manager'])
                            ->setTo($user->email)
                            ->setSubject(Yii::t('app', 'Password reset — Gold Manager'))
                            ->send());
                    } catch (\Throwable $e) {
                        Yii::warning('Reset email failed for user ' . (int) $user->id . ': ' . $e->getMessage(), 'auth');
                    }
                } else {
                    Yii::warning('Reset token not saved for user ' . (int) $user->id, 'auth');
                }
            }
            // Same for the response time: sending the email takes a while, so
            // every answer waits for a common floor with a little random noise.
            \app\components\ResponseTimeFloor::wait($startedAt, 2000, 400);
        }

        return $this->render('forgot-password', ['email' => $email, 'sent' => $sent, 'error' => $error]);
    }

    public function actionResetPassword(string $token = ''): string|Response
    {
        if (!Yii::$app->user->isGuest) {
            return $this->goHome();
        }

        $user = \app\models\User::findByPasswordResetToken($token);
        if (!$user) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Invalid or expired reset link.'));
            return $this->redirect(['/site/login']);
        }

        $error = '';
        if (Yii::$app->request->isPost) {
            $newPass     = (string) Yii::$app->request->post('password', '');
            $newPassConf = (string) Yii::$app->request->post('passwordConfirm', '');
            if (strlen($newPass) < 6) {
                $error = Yii::t('app', 'Password must be at least 6 characters.');
            } elseif ($newPass !== $newPassConf) {
                $error = Yii::t('app', 'Passwords do not match.');
            } else {
                $user->password_hash         = Yii::$app->security->generatePasswordHash($newPass);
                $user->password_reset_token  = null;
                $user->password_reset_at     = null;
                $user->save(false);
                Yii::$app->session->setFlash('success', Yii::t('app', 'Password updated. You can now log in.'));
                return $this->redirect(['/site/login']);
            }
        }

        return $this->render('reset-password', ['token' => $token, 'error' => $error]);
    }

    /**
     * Issue #102: the public pages search engines may index. Login, registration
     * and password recovery stay out (they carry noindex), and so do club and
     * manager profiles, which need a login.
     *
     * @return list<string> absolute URLs on the host of the current request
     */
    public static function sitemapUrls(): array
    {
        return [
            \yii\helpers\Url::home(true),
            \yii\helpers\Url::to(['/site/manual'], true),
            \yii\helpers\Url::to(['/site/privacy'], true),
        ];
    }

    /** Issue #102: XML sitemap of the public pages, served at /sitemap.xml. */
    public function actionSitemap(): Response
    {
        $entries = '';
        foreach (self::sitemapUrls() as $url) {
            $entries .= '  <url><loc>' . htmlspecialchars($url, ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</loc></url>\n";
        }
        $response = Yii::$app->response;
        $response->format = Response::FORMAT_RAW;
        $response->headers->set('Content-Type', 'application/xml; charset=UTF-8');
        $response->content = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n"
            . $entries
            . '</urlset>' . "\n";

        return $response;
    }

    /**
     * Issue #102: robots.txt with the absolute sitemap address. It replaces the
     * static web/robots.txt so the same code works on every domain.
     */
    public function actionRobots(): Response
    {
        $response = Yii::$app->response;
        $response->format = Response::FORMAT_RAW;
        $response->headers->set('Content-Type', 'text/plain; charset=UTF-8');
        $response->content = "User-agent: *\nDisallow:\n\nSitemap: "
            . \yii\helpers\Url::to(['/site/sitemap'], true) . "\n";

        return $response;
    }

    /**
     * SIP-0092: Public platform stats for landing page.
     */
    public function actionStats(): \yii\web\Response
    {
        Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $db  = Yii::$app->db;
        $day = mktime(0, 0, 0);

        return $this->asJson([
            'managers'      => (int) $db->createCommand('SELECT COUNT(*) FROM {{%user}} WHERE status=:s', [':s' => \app\models\User::STATUS_ACTIVE])->queryScalar(),
            'live_now'      => (int) $db->createCommand('SELECT COUNT(*) FROM {{%fixture}} f JOIN {{%competition}} c ON c.id = f.competition_id WHERE f.status=1 AND c.type != \'youth\'')->queryScalar(),
            'matches_today' => (int) $db->createCommand('SELECT COUNT(*) FROM {{%fixture}} WHERE status=2 AND match_date >= :d', [':d' => $day])->queryScalar(),
            'goals_today'   => (int) $db->createCommand('SELECT COALESCE(SUM(home_score+away_score),0) FROM {{%fixture}} WHERE status=2 AND match_date >= :d', [':d' => $day])->queryScalar(),
            'total_matches' => (int) $db->createCommand('SELECT COUNT(*) FROM {{%fixture}} WHERE status=2')->queryScalar(),
            'total_goals'   => (int) $db->createCommand('SELECT COALESCE(SUM(home_score+away_score),0) FROM {{%fixture}} WHERE status=2')->queryScalar(),
            'leagues'       => (int) $db->createCommand("SELECT COUNT(*) FROM {{%competition}} WHERE type='league'")->queryScalar(),
        ]);
    }

    /**
     * Login action.
     *
     * @return Response|string
     */
    public function actionLogin(): Response|string
    {
        if (!Yii::$app->user->isGuest) {
            return $this->goHome();
        }

        $model = new LoginForm($this->security);

        if ($model->load($this->request->post()) && $model->login()) {
            /** @var \app\models\User $identity */
            $identity = Yii::$app->user->identity;
            if ($identity->isAdmin()) {
                return $this->redirect(['/admin/index']);
            }
            $team = \app\models\Team::findOne(['user_id' => $identity->id]);
            if ($team) {
                $team->ensureUiColors();
            }
            return $this->goBack();
        }

        $model->password = '';

        return $this->render('login', ['model' => $model]);
    }

    /**
     * Registration: creates user, pushes WorldSeedJob to queue, redirects to pending page.
     */
    public function actionRegister(): Response|string
    {
        if (!Yii::$app->user->isGuest) {
            return $this->goHome();
        }

        $model = new RegisterForm();

        if ($model->load($this->request->post())) {
            $user = $model->register();

            if ($user !== null) {
                Yii::$app->user->login($user, 0);
                $queue = Yii::$app->get('queue');
                if (!$queue instanceof \yii\queue\Queue) {
                    throw new \yii\base\InvalidConfigException('Queue component must be configured.');
                }
                $queue->push(new WorldSeedJob(['userId' => $user->id]));
                return $this->redirect(['/site/pending']);
            }
        }

        return $this->render('register', ['model' => $model]);
    }

    /**
     * Issue #38: welcome page for a new manager. Explains why this club, where the
     * season stands and where to start. Marked as seen on first view; it stays
     * reachable from the manual.
     */
    public function actionWelcome(): Response|string
    {
        /** @var \app\models\User $identity */
        $identity = Yii::$app->user->identity;
        if ($identity->isAdmin()) {
            return $this->redirect(['/admin/index']);
        }
        $team = \app\models\Team::findOne(['user_id' => $identity->id]);
        if ($team === null) {
            return $this->redirect(['/site/pending']);
        }
        if ($identity->welcome_seen_at === null) {
            $identity->updateAttributes(['welcome_seen_at' => time()]);
        }

        return $this->render('welcome', [
            'team' => $team,
            'status' => \app\components\SeasonStatusService::forTeam($team),
            'managerName' => (string) $identity->username,
        ]);
    }

    /**
     * Waiting room: polls /api/v1/user/status until team is ready.
     */
    public function actionPending(): Response|string
    {
        if (Yii::$app->user->isGuest) {
            return $this->redirect(['/site/login']);
        }

        /** @var \app\models\User $identity */
        $identity = Yii::$app->user->identity;

        if ($identity->isReady()) {
            return $this->goHome();
        }

        if ($identity->status === \app\models\User::STATUS_ERROR) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Error during team generation. Contact administrator.'));
        }

        return $this->render('pending');
    }

    /**
     * Logout action.
     *
     * @return Response
     */
    public function actionLogout(): Response
    {
        Yii::$app->user->logout();

        return $this->goHome();
    }

    /**
     * SIP-0160: public Privacy Policy page.
     *
     * @return string
     */
    public function actionPrivacy(): string
    {
        return $this->render('privacy');
    }
}
