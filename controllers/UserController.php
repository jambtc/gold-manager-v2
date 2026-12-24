<?php

declare(strict_types=1);

namespace app\controllers;

use app\components\AccountActivityService;
use app\components\AccountDeletionRequestService;
use app\components\ContentModerationService;
use app\components\TelegramService;
use app\components\TrophyService;
use app\models\ClubRivalry;
use app\models\ManagerReputation;
use app\models\ManagerRivalry;
use app\models\Team;
use app\models\User;
use Yii;
use yii\filters\AccessControl;
use yii\filters\VerbFilter;
use yii\web\Controller;
use yii\web\NotFoundHttpException;
use yii\web\Response;

class UserController extends Controller
{
    public function behaviors(): array
    {
        return [
            'access' => [
                'class' => AccessControl::class,
                'except' => ['public-profile'],
                'rules' => [['allow' => true, 'roles' => ['@']]],
            ],
            'verbs' => [
                'class'   => VerbFilter::class,
                'actions' => [
                    'change-password'       => ['post'],
                    'telegram-verify'       => ['post'],
                    'telegram-link-start'   => ['post'],
                    'telegram-link-confirm' => ['post'],
                    'telegram-test'         => ['post'],
                    'telegram-revoke'       => ['post'],
                    'telegram-toggle'       => ['post'],
                    'telegram-notify-prefs' => ['post'],
                    'heartbeat'             => ['post'],
                    'request-deletion'      => ['post'],
                    'cancel-deletion'       => ['post'],
                ],
            ],
        ];
    }

    public function actionSettings(): string|Response
    {
        /** @var User|null $user */
        $user = Yii::$app->user->identity;
        if (!$user) {
            return $this->redirect(['/site/login']);
        }

        $team = Team::findOne(['user_id' => $user->id]);
        if ($team) {
            $team->ensureUiColors();
        }

        // SIP-0308: email, language and timezone are one "Preferences" form with a
        // single submit. Validate all three before saving any of them, so an invalid
        // email never silently drops a valid language/timezone change from the same
        // submission (or vice versa).
        if (Yii::$app->request->isPost && Yii::$app->request->post('_action') === 'preferences') {
            $postedEmail = trim((string) Yii::$app->request->post('email', ''));
            $currentEmail = (string) ($user->email ?? '');
            $newEmail = $postedEmail === '' ? $currentEmail : strtolower($postedEmail);
            $newLang = (string) Yii::$app->request->post('language', $user->language);
            $newTz = (string) Yii::$app->request->post('timezone', $user->timezone);

            if ($newEmail !== '' && $newEmail !== strtolower($currentEmail)) {
                if (!filter_var($newEmail, FILTER_VALIDATE_EMAIL)) {
                    Yii::$app->session->setFlash('error', Yii::t('app', 'Invalid email address.'));
                    return $this->redirect(['/user/settings']);
                }
                if (User::find()->where(['email' => $newEmail])->andWhere(['<>', 'id', $user->id])->exists()) {
                    Yii::$app->session->setFlash('error', Yii::t('app', 'This email is already in use.'));
                    return $this->redirect(['/user/settings']);
                }
            }
            if (!in_array($newLang, ['it-IT', 'en-US'], true)) {
                Yii::$app->session->setFlash('error', Yii::t('app', 'Invalid language.'));
                return $this->redirect(['/user/settings']);
            }
            if (!\app\components\UserTimezoneService::isValid($newTz)) {
                Yii::$app->session->setFlash('error', Yii::t('app', 'Invalid timezone.'));
                return $this->redirect(['/user/settings']);
            }

            // Only touch the email column when it actually changes: it has a UNIQUE
            // index, and coercing a never-set NULL into '' on every save would make a
            // second manager without an email collide on that index.
            $attributes = ['language', 'timezone'];
            $user->language = $newLang;
            $user->timezone = $newTz;
            if ($newEmail !== '' && $newEmail !== strtolower($currentEmail)) {
                $user->email = $newEmail;
                $attributes[] = 'email';
            }
            $user->save(false, $attributes);
            Yii::$app->language = $newLang;
            Yii::$app->timeZone = $newTz;
            Yii::$app->session->setFlash('success', Yii::t('app', 'Preferences updated.'));
            return $this->redirect(['/user/settings']);
        }

        // Club form only: the email, language and timezone forms post to the same action
        // and must not be swallowed here (the email was never saved).
        if ($team && Yii::$app->request->isPost && Yii::$app->request->post('team_name') !== null) {
            $newTeamName = trim((string) Yii::$app->request->post('team_name', $team->name));
            if ($newTeamName === '') {
                $newTeamName = $team->name;
            }

            // SIP-0207 Levels 1-3: moderate the team name only when it actually changes,
            // so a colour-only save is never blocked by a pre-existing legacy name.
            // moderate() runs L1+L2 and, where enabled, the LLM gate; it persists/alerts.
            if ($newTeamName !== $team->name) {
                $verdict = ContentModerationService::moderate(
                    $newTeamName,
                    ContentModerationService::FIELD_TEAM_NAME,
                    (string) Yii::$app->language,
                    (int) Yii::$app->user->id,
                    (int) $team->id
                );
                if (!$verdict['ok']) {
                    Yii::$app->session->setFlash('error', $verdict['message']);
                    return $this->redirect(['/user/settings']);
                }
            }

            $nameTaken = Team::find()
                ->where(['name' => $newTeamName])
                ->andWhere(['<>', 'id', $team->id])
                ->exists();
            if ($nameTaken) {
                Yii::$app->session->setFlash('error', Yii::t('app', 'Team name already taken. Choose a different name.'));
                return $this->redirect(['/user/settings']);
            }

            $left = Team::sanitizeHexColor(
                Yii::$app->request->post('color_left'),
                $team->color_left ?: Team::DEFAULT_COLOR_LEFT
            );
            $right = Team::sanitizeHexColor(
                Yii::$app->request->post('color_right'),
                $team->color_right ?: Team::DEFAULT_COLOR_RIGHT
            );

            if ($left === $right) {
                [$fallbackLeft, $fallbackRight] = Team::randomUiColors();
                $left = $left ?: $fallbackLeft;
                $right = $fallbackRight === $left ? Team::DEFAULT_COLOR_RIGHT : $fallbackRight;
            }

            $team->name = $newTeamName;
            $team->color_left = $left;
            $team->color_right = $right;
            $team->save(false, ['name', 'color_left', 'color_right']);

            Yii::$app->session->setFlash('success', Yii::t('app', 'Club data updated.'));
            return $this->redirect(['/user/settings']);
        }

        return $this->render('settings', [
            'user' => $user,
            'team' => $team,
        ]);
    }

    /**
     * SIP-0237: the profile page now shows only the manager identity — reputation and
     * rivalries. Real account/club settings live on the separate Settings page.
     */
    public function actionProfile(): string|Response
    {
        /** @var User|null $user */
        $user = Yii::$app->user->identity;
        if (!$user) {
            return $this->redirect(['/site/login']);
        }

        $team = Team::findOne(['user_id' => $user->id]);
        if ($team) {
            $team->ensureUiColors();
        }

        $userId = (int) $user->id;
        $reputation = ManagerReputation::findOne(['user_id' => $userId]);
        $rivalries  = $this->loadRivalries($userId, $team);

        return $this->render('profile', [
            'user'             => $user,
            'team'             => $team,
            'reputation'       => $reputation,
            'clubRivalries'    => $rivalries['club'],
            'managerRivalries' => $rivalries['manager'],
        ]);
    }

    /**
     * SIP-0173 #7: shared club/manager rivalry summary, used by the private
     * profile page and the public manager profile (read-only).
     *
     * @return array{
     *     club: array<int, array{opponent_name:string,matches:int,my_wins:int,opp_wins:int,draws:int,goals:int,score:int}>,
     *     manager: array<int, array{opponent_name:string,matches:int,my_wins:int,opp_wins:int,draws:int,goals:int,score:int}>
     * }
     */
    private function loadRivalries(int $userId, ?Team $team): array
    {
        $clubRivalries = [];
        if ($team) {
            $teamId = (int) $team->id;
            $rawRivalries = ClubRivalry::find()
                ->where(['OR', ['team_a_id' => $teamId], ['team_b_id' => $teamId]])
                ->orderBy(['score' => SORT_DESC])
                ->limit(3)
                ->all();
            foreach ($rawRivalries as $r) {
                $oppId   = $teamId === (int) $r->team_a_id ? (int) $r->team_b_id : (int) $r->team_a_id;
                $oppTeam = Team::findOne($oppId);
                $myWins  = $teamId === (int) $r->team_a_id ? (int) $r->team_a_wins : (int) $r->team_b_wins;
                $oppWins = $teamId === (int) $r->team_a_id ? (int) $r->team_b_wins : (int) $r->team_a_wins;
                $clubRivalries[] = [
                    'opponent_name' => $oppTeam ? (string) $oppTeam->name : '?',
                    'matches'       => (int) $r->matches_played,
                    'my_wins'       => $myWins,
                    'opp_wins'      => $oppWins,
                    'draws'         => (int) $r->draws,
                    'goals'         => (int) $r->goals_total,
                    'score'         => (int) $r->score,
                ];
            }
        }

        $managerRivalries = [];
        $rawMgrRivalries = ManagerRivalry::find()
            ->where(['OR', ['user_a_id' => $userId], ['user_b_id' => $userId]])
            ->orderBy(['score' => SORT_DESC])
            ->limit(3)
            ->all();
        foreach ($rawMgrRivalries as $r) {
            $oppUserId = $r->opponentId($userId);
            $oppTeam   = Team::findOne(['user_id' => $oppUserId]);
            $managerRivalries[] = [
                'opponent_name' => $oppTeam ? (string) $oppTeam->name : 'Manager #' . $oppUserId,
                'matches'       => (int) $r->matches_played,
                'my_wins'       => $r->winsFor($userId),
                'opp_wins'      => $r->lossesFor($userId),
                'draws'         => (int) $r->draws,
                'goals'         => (int) $r->goals_total,
                'score'         => (int) $r->score,
            ];
        }

        return ['club' => $clubRivalries, 'manager' => $managerRivalries];
    }

    public function actionTrophies(): string|Response
    {
        /** @var User|null $user */
        $user = Yii::$app->user->identity;
        if (!$user) {
            return $this->redirect(['/site/login']);
        }

        $team = Team::findOne(['user_id' => (int) $user->id]);
        if ($team) {
            return $this->redirect(['/club/' . $team->id]);
        }

        $trophies      = TrophyService::forUser((int) $user->id);
        $trophyCount   = count($trophies);
        $seasonHistory = $this->loadSeasonHistory((int) $user->id);
        $reputation    = \app\models\ManagerReputation::findOne(['user_id' => (int) $user->id]);

        return $this->render('trophies', [
            'user'          => $user,
            'trophies'      => $trophies,
            'trophyCount'   => $trophyCount,
            'seasonHistory' => $seasonHistory,
            'reputation'    => $reputation,
        ]);
    }

    public function actionPublicProfile(string $username): string|Response
    {
        $user = User::find()->where(['username' => $username])->one();
        if (!$user) {
            throw new NotFoundHttpException(Yii::t('app', 'Manager not found.'));
        }

        $team          = Team::findOne(['user_id' => $user->id]);
        if ($team) {
            return $this->redirect(['/club/' . $team->id]);
        }
        $trophies      = TrophyService::forUser((int) $user->id);
        $reputation    = \app\models\ManagerReputation::findOne(['user_id' => (int) $user->id]);
        $seasonHistory = $this->loadSeasonHistory((int) $user->id);
        $rivalries     = $this->loadRivalries((int) $user->id, $team);

        return $this->render('public-profile', [
            'user'             => $user,
            'team'             => $team,
            'trophies'         => $trophies,
            'reputation'       => $reputation,
            'seasonHistory'    => $seasonHistory,
            'clubRivalries'    => $rivalries['club'],
            'managerRivalries' => $rivalries['manager'],
        ]);
    }

    /** @return array<int, array{season:int, comp:string, position:int, points:int, tier:int}> */
    private function loadSeasonHistory(int $userId): array
    {
        return Yii::$app->db->createCommand(
            'SELECT sa.season, c.name AS comp, sa.final_position AS position, sa.points, c.tier
             FROM {{%standing_archive}} sa
             JOIN {{%team}} t ON t.id = sa.team_id AND t.user_id = :uid
             JOIN {{%competition}} c ON c.id = sa.competition_id
             ORDER BY sa.season DESC, sa.final_position ASC
             LIMIT 30',
            [':uid' => $userId]
        )->queryAll();
    }

    public function actionChangePassword(): Response
    {
        /** @var User|null $user */
        $user = Yii::$app->user->identity;
        if (!$user) {
            return $this->redirect(['/site/login']);
        }

        if (!Yii::$app->request->isPost) {
            return $this->redirect(['/user/settings']);
        }

        $current  = (string) Yii::$app->request->post('current_password', '');
        $new      = (string) Yii::$app->request->post('new_password', '');
        $confirm  = (string) Yii::$app->request->post('confirm_password', '');

        if (!$user->validatePassword($current)) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Current password is incorrect.'));
        } elseif (strlen($new) < 6) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'New password must be at least 6 characters.'));
        } elseif ($new !== $confirm) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Passwords do not match.'));
        } else {
            $user->password_hash = Yii::$app->security->generatePasswordHash($new);
            $user->save(false, ['password_hash']);
            Yii::$app->session->setFlash('success', Yii::t('app', 'Password changed successfully.'));
        }

        return $this->redirect(['/user/settings']);
    }

    /**
     * SIP-0161: lightweight authenticated heartbeat to track real app usage
     * (web/PWA). Throttled server-side via {@see AccountActivityService}.
     */
    public function actionHeartbeat(): Response
    {
        Yii::$app->response->format = Response::FORMAT_JSON;

        /** @var User|null $user */
        $user = Yii::$app->user->identity;
        if (!$user) {
            return $this->asJson(['ok' => false]);
        }

        $ip = (string) (Yii::$app->request->userIP ?? '');
        $updated = AccountActivityService::touch($user, $ip);

        return $this->asJson(['ok' => true, 'updated' => $updated]);
    }

    /**
     * SIP-0161: voluntary account deletion request from the profile page.
     */
    public function actionRequestDeletion(): Response
    {
        /** @var User|null $user */
        $user = Yii::$app->user->identity;
        if (!$user) {
            return $this->redirect(['/site/login']);
        }

        $password  = (string) Yii::$app->request->post('current_password', '');
        $confirmed = (bool) Yii::$app->request->post('confirm_delete', false);
        $typed     = trim((string) Yii::$app->request->post('confirm_text', ''));

        if (strtoupper($typed) !== 'ELIMINA') {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Type ELIMINA to confirm account deletion.'));
            return $this->redirect(['/user/settings']);
        }

        $result = AccountDeletionRequestService::requestDeletion($user, $password, $confirmed);
        if ($result['ok']) {
            Yii::$app->session->setFlash('success', Yii::t(
                'app',
                'Account deletion requested. It will be deleted on {date} unless you cancel the request.',
                ['date' => date('d/m/Y', (int) $user->scheduled_deletion_at)]
            ));
        } else {
            Yii::$app->session->setFlash('error', $result['error']);
        }

        return $this->redirect(['/user/settings']);
    }

    /**
     * SIP-0159/SIP-0161: cancels a pending scheduled deletion (inactivity or
     * user-requested) from the profile page.
     */
    public function actionCancelDeletion(): Response
    {
        /** @var User|null $user */
        $user = Yii::$app->user->identity;
        if (!$user) {
            return $this->redirect(['/site/login']);
        }

        $result = AccountDeletionRequestService::cancelDeletion($user);
        if ($result['ok']) {
            Yii::$app->session->setFlash('success', Yii::t('app', 'Account deletion request cancelled.'));
        } else {
            Yii::$app->session->setFlash('error', $result['error']);
        }

        return $this->redirect(['/user/settings']);
    }

    // ── Telegram AJAX endpoints ────────────────────────────────────────────

    public function actionTelegramVerify(): Response
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $token = trim((string) Yii::$app->request->post('token', ''));
        if (!$token) {
            return $this->asJson(['ok' => false, 'error' => Yii::t('app', 'Empty token.')]);
        }

        $result = TelegramService::verifyBot($token);
        if ($result['ok'] ?? false) {
            /** @var User $user */
            $user = Yii::$app->user->identity;
            $user->telegram_bot_token = $token;
            $user->save(false);
        }
        return $this->asJson($result);
    }

    public function actionTelegramLinkStart(): Response
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        /** @var User $user */
        $user  = Yii::$app->user->identity;
        $token = trim((string) ($user->telegram_bot_token ?? Yii::$app->request->post('token', '')));
        if (!$token) {
            return $this->asJson(['ok' => false, 'error' => Yii::t('app', 'Verify the bot first.')]);
        }

        $verify = TelegramService::verifyBot($token);
        if (!($verify['ok'] ?? false)) {
            return $this->asJson(['ok' => false, 'error' => Yii::t('app', 'Invalid bot.')]);
        }

        $data = TelegramService::buildDeepLink((string) $verify['username'], (int) $user->id);
        return $this->asJson(array_merge(['ok' => true], $data));
    }

    public function actionTelegramLinkConfirm(): Response
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        /** @var User $user */
        $user      = Yii::$app->user->identity;
        $token     = trim((string) ($user->telegram_bot_token ?? ''));
        $tokenHash = trim((string) Yii::$app->request->post('token_hash', ''));
        if (!$token || !$tokenHash) {
            return $this->asJson(['found' => false, 'error' => Yii::t('app', 'Missing data.')]);
        }

        $result = TelegramService::findChatForToken($token, $tokenHash);
        if ($result['found'] ?? false) {
            $user->telegram_chat_id = (string) $result['chat_id'];
            $user->telegram_enabled = 1;
            $user->save(false);
        }
        return $this->asJson($result);
    }

    public function actionTelegramTest(): Response
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        /** @var User $user */
        $user = Yii::$app->user->identity;
        if (empty($user->telegram_bot_token) || empty($user->telegram_chat_id)) {
            return $this->asJson(['ok' => false, 'error' => Yii::t('app', 'Telegram is not linked yet.')]);
        }
        $ok = TelegramService::send(
            (string) $user->telegram_bot_token,
            (string) $user->telegram_chat_id,
            "✅ <b>Gold Manager</b>\n" . Yii::t('app', 'Telegram linked successfully! You will receive notifications on this channel.')
        );
        return $this->asJson(['ok' => $ok]);
    }

    public function actionTelegramRevoke(): Response
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        /** @var User $user */
        $user = Yii::$app->user->identity;
        $user->telegram_bot_token = null;
        $user->telegram_chat_id   = null;
        $user->telegram_enabled   = 0;
        $user->save(false);
        return $this->asJson(['ok' => true]);
    }

    public function actionTelegramToggle(): Response
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        /** @var User $user */
        $user = Yii::$app->user->identity;
        $user->telegram_enabled = $user->telegram_enabled ? 0 : 1;
        $user->save(false);
        return $this->asJson(['ok' => true, 'enabled' => (bool) $user->telegram_enabled]);
    }

    public function actionTelegramNotifyPrefs(): Response
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        /** @var User $user */
        $user = Yii::$app->user->identity;

        $valid = \app\models\User::telegramNotificationCategories();
        $cat   = trim((string) Yii::$app->request->post('category', ''));

        if (!in_array($cat, $valid, true)) {
            return $this->asJson(['ok' => false, 'error' => Yii::t('app', 'Invalid category.')]);
        }

        $col         = 'tg_notify_' . $cat;
        $user->$col  = $user->$col ? 0 : 1;
        $user->save(false, [$col]);

        return $this->asJson(['ok' => true, 'enabled' => (bool) $user->$col]);
    }
}
