<?php

declare(strict_types=1);

namespace app\models;

use Yii;
use yii\db\ActiveRecord;
use yii\web\IdentityInterface;
use yii\filters\RateLimitInterface;

/**
 * User model
 *
 * @property int    $id
 * @property string $username
 * @property string|null $email
 * @property string $role        'admin' | 'manager'
 * @property string $password_hash
 * @property string|null $password_reset_token
 * @property int|null $password_reset_at
 * @property string $auth_key
 * @property string|null $access_token
 * @property string $status
 * @property string $language
 * @property string $country_code
 * @property string $timezone
 * @property string|null $telegram_bot_token
 * @property string|null $telegram_chat_id
 * @property int    $telegram_enabled
 * @property int    $tg_notify_transfer
 * @property int    $tg_notify_match
 * @property int    $tg_notify_staff
 * @property int    $tg_notify_injury
 * @property int    $tg_notify_discipline
 * @property int    $tg_notify_finance
 * @property int    $tg_notify_friendly
 * @property int    $tg_notify_system
 * @property int    $tg_notify_match_league_start
 * @property int    $tg_notify_match_league_goals
 * @property int    $tg_notify_match_league_injuries
 * @property int    $tg_notify_match_league_suspensions
 * @property int    $tg_notify_match_league_results
 * @property int    $tg_notify_match_friendly_start
 * @property int    $tg_notify_match_friendly_goals
 * @property int    $tg_notify_match_friendly_injuries
 * @property int    $tg_notify_match_friendly_suspensions
 * @property int    $tg_notify_match_friendly_results
 * @property int    $tg_notify_match_youth_start
 * @property int    $tg_notify_match_youth_goals
 * @property int    $tg_notify_match_youth_injuries
 * @property int    $tg_notify_match_youth_suspensions
 * @property int    $tg_notify_match_youth_results
 * @property int    $created_at
 * @property int    $updated_at
 * @property int|null    $bankrupt_at
 * @property string|null $bankrupt_team_name
 * @property int|null    $last_login_at
 * @property string|null $last_login_ip
 * @property int|null    $last_activity_at
 * @property string|null $last_activity_ip
 * @property int|null    $welcome_seen_at  issue #38: null until the welcome page is opened
 * @property int|null    $deletion_notice_sent_at
 * @property int|null    $scheduled_deletion_at
 * @property string|null $scheduled_deletion_reason  'inactivity' | 'user_request' | 'admin'
 * @property int|null    $delete_requested_at
 * @property int    $retention_exempt
 * @property int    $is_system
 */
class User extends ActiveRecord implements IdentityInterface, RateLimitInterface
{
    public const ROLE_ADMIN   = 'admin';
    public const ROLE_MANAGER = 'manager';

    public const STATUS_PENDING = 'pending';
    public const STATUS_ACTIVE  = 'active';
    public const STATUS_ERROR   = 'error';
    public const STATUS_DELETED = 'deleted';
    /** SIP-0207 Phase 1b: suspended by admin moderation; cannot log in. */
    public const STATUS_BANNED  = 'banned';

    /** SIP-0159 / SIP-0161: scheduled_deletion_reason values. */
    public const DELETION_REASON_INACTIVITY  = 'inactivity';
    public const DELETION_REASON_USER_REQUEST = 'user_request';
    public const DELETION_REASON_ADMIN       = 'admin';

    public function isAdmin(): bool
    {
        return $this->role === self::ROLE_ADMIN;
    }

    /**
     * SIP-0159: accounts excluded from automated inactivity retention
     * (admins, system/generated accounts, accounts explicitly marked exempt).
     */
    public function isRetentionExempt(): bool
    {
        return $this->isAdmin() || (bool) $this->retention_exempt || (bool) $this->is_system;
    }

    /**
     * SIP-0161: last_login_at + last_activity_at, whichever is more recent.
     */
    public function effectiveLastSeenAt(): int
    {
        return max((int) $this->last_login_at, (int) $this->last_activity_at);
    }

    public function isReady(): bool
    {
        return $this->status === self::STATUS_ACTIVE && $this->canAuthenticate();
    }

    public function isTelegramCategoryEnabled(string $category): bool
    {
        $col = 'tg_notify_' . $category;
        return (bool) ($this->$col ?? true);
    }

    public const TELEGRAM_MATCH_SCOPES = ['league', 'friendly', 'youth'];
    public const TELEGRAM_MATCH_EVENTS = ['start', 'goals', 'injuries', 'suspensions', 'results'];

    public static function telegramNotificationCategories(): array
    {
        return [
            'transfer',
            'match',
            'staff',
            'injury',
            'discipline',
            'finance',
            'friendly',
            'system',
            'match_league_start',
            'match_league_goals',
            'match_league_injuries',
            'match_league_suspensions',
            'match_league_results',
            'match_friendly_start',
            'match_friendly_goals',
            'match_friendly_injuries',
            'match_friendly_suspensions',
            'match_friendly_results',
            'match_youth_start',
            'match_youth_goals',
            'match_youth_injuries',
            'match_youth_suspensions',
            'match_youth_results',
        ];
    }

    public static function telegramMatchCategory(string $scope, string $event): string
    {
        $scope = strtolower(trim($scope));
        $event = strtolower(trim($event));
        if (!in_array($scope, self::TELEGRAM_MATCH_SCOPES, true)) {
            $scope = 'league';
        }
        if (!in_array($event, self::TELEGRAM_MATCH_EVENTS, true)) {
            $event = 'start';
        }
        return "match_{$scope}_{$event}";
    }

    public static function telegramMatchScopeForCompetition(?string $competitionType): string
    {
        return match ($competitionType) {
            'friendly' => 'friendly',
            'youth'    => 'youth',
            default    => 'league',
        };
    }

    /**
     * {@inheritdoc}
     */
    public static function tableName()
    {
        return '{{%user}}';
    }

    /**
     * {@inheritdoc}
     */
    public static function findIdentity($id): static|null
    {
        $identity = static::findOne(['id' => $id]);
        return $identity?->canAuthenticate() ? $identity : null;
    }

    /**
     * {@inheritdoc}
     */
    public static function findIdentityByAccessToken($token, $type = null): static|null
    {
        if (!is_string($token) || $token === '') {
            return null;
        }
        $identity = static::findOne(['access_token' => $token]);
        return $identity?->canAuthenticate() ? $identity : null;
    }

    /** Pending/error accounts retain identity only for setup and recovery routes. */
    public function canAuthenticate(): bool
    {
        return in_array($this->role, [self::ROLE_MANAGER, self::ROLE_ADMIN], true)
            && in_array($this->status, [self::STATUS_ACTIVE, self::STATUS_PENDING, self::STATUS_ERROR], true);
    }

    /**
     * Finds user by username
     *
     * @param string $username
     * @return static|null
     */
    public static function findByUsername(string $username): static|null
    {
        return static::findOne(['username' => $username]);
    }

    public static function findByEmail(string $email): static|null
    {
        return static::findOne(['email' => strtolower(trim($email))]);
    }

    /** Find by email first (new flow), fall back to username (legacy). */
    public static function findByEmailOrUsername(string $credential): static|null
    {
        if (str_contains($credential, '@')) {
            return static::findByEmail($credential) ?? static::findByUsername($credential);
        }
        return static::findByUsername($credential) ?? static::findByEmail($credential);
    }

    public function generatePasswordResetToken(): void
    {
        $this->password_reset_token = Yii::$app->security->generateRandomString() . '_' . time();
        $this->password_reset_at    = time();
    }

    public function isPasswordResetTokenValid(): bool
    {
        if (!$this->password_reset_token) {
            return false;
        }
        $expire = (int) (getenv('GM_RESET_TOKEN_EXPIRE') ?: 3600);
        return (time() - (int) $this->password_reset_at) < $expire;
    }

    public static function findByPasswordResetToken(string $token): static|null
    {
        $user = static::findOne(['password_reset_token' => $token]);
        if (!$user || !$user->isPasswordResetTokenValid()) {
            return null;
        }
        return $user;
    }

    /**
     * {@inheritdoc}
     */
    public function getId(): int|string
    {
        return $this->id;
    }

    /**
     * {@inheritdoc}
     */
    public function getAuthKey(): string|null
    {
        return $this->auth_key;
    }

    /**
     * {@inheritdoc}
     */
    public function validateAuthKey($authKey): bool
    {
        return $this->getAuthKey() === $authKey;
    }

    /**
     * Validates password
     *
     * @param string $password password to validate
     * @return bool if password provided is valid for current user
     */
    public function validatePassword($password)
    {
        return \Yii::$app->security->validatePassword($password, $this->password_hash);
    }

    /**
     * API rate limit per authenticated user.
     *
     * @return array{0:int,1:int}
     */
    public function getRateLimit($request, $action): array
    {
        $limit = (int) (getenv('GM_API_RATE_LIMIT') ?: 120);
        $window = (int) (getenv('GM_API_RATE_WINDOW_SECONDS') ?: 60);

        return [max(1, $limit), max(1, $window)];
    }

    /**
     * @return array{0:int,1:int}
     */
    public function loadAllowance($request, $action): array
    {
        $cache = Yii::$app->cache;
        $key = ['gm', 'api-rate', 'allowance', (int) $this->id];
        $stored = $cache->get($key);

        if (is_array($stored) && isset($stored[0], $stored[1])) {
            return [(int) $stored[0], (int) $stored[1]];
        }

        [$limit] = $this->getRateLimit($request, $action);
        return [$limit, time()];
    }

    public function saveAllowance($request, $action, $allowance, $timestamp): void
    {
        $cache = Yii::$app->cache;
        $key = ['gm', 'api-rate', 'allowance', (int) $this->id];
        [, $window] = $this->getRateLimit($request, $action);
        $cache->set($key, [(int) $allowance, (int) $timestamp], max(2, $window * 2));
    }
}
