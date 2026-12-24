<?php

declare(strict_types=1);

namespace app\models;

use Yii;
use yii\base\Model;
use yii\base\Security;

/**
 * LoginForm is the model behind the login form.
 *
 * @property-read User|null $user
 *
 */
class LoginForm extends Model
{
    public string $username = '';
    public string $email = '';
    public string $password = '';
    public bool $rememberMe = true;
    private User|null $_user = null;
    private bool $_userLoaded = false;
    public function __construct(private readonly Security $security, $config = [])
    {
        parent::__construct($config);
    }

    /**
     * @return array the validation rules.
     */
    public function rules(): array
    {
        return [
            // username and password are both required
            [['username', 'password'], 'required'],
            // rememberMe must be a boolean value
            ['rememberMe', 'boolean'],
            // password is validated by validatePassword()
            ['password', 'validatePassword'],
        ];
    }

    /**
     * The login field accepts a username or an email (User::findByEmailOrUsername),
     * so its label and the "cannot be blank" message say both.
     */
    public function attributeLabels(): array
    {
        return [
            'username'   => Yii::t('app', 'Username or email'),
            'password'   => Yii::t('app', 'Password'),
            'rememberMe' => Yii::t('app', 'Remember me'),
        ];
    }

    public function beforeValidate(): bool
    {
        $this->syncLoginIdentifier();
        return parent::beforeValidate();
    }

    /**
     * Validates the password.
     * This method serves as the inline validation for password.
     *
     * @param string $attribute the attribute currently being validated
     * @param array $params the additional name-value pairs given in the rule
     */
    public function validatePassword(string $attribute, mixed $params): void
    {
        if ($this->isTemporarilyBlocked()) {
            $this->addError($attribute, Yii::t('app', 'Too many attempts. Try again later.'));
            return;
        }

        if (!$this->hasErrors()) {
            $user = $this->getUser();

            if (!$user || !$this->security->validatePassword($this->password, $user->password_hash)) {
                $this->registerFailedAttempt();
                $this->addError($attribute, Yii::t('app', 'Incorrect username/email or password.'));
                Yii::warning(
                    sprintf('Login failed for email="%s" ip="%s"', $this->email, $this->clientIp()),
                    'security.auth'
                );
                if ($user) {
                    try {
                        \app\components\AccessLogService::recordLogin($user, false, $this->requestIp(), $this->userAgent(), 'invalid_password');
                    } catch (\Throwable) {
                        // Test DB may not have access-log tables.
                    }
                }
            } elseif ($user->status === \app\models\User::STATUS_BANNED) {
                // SIP-0207 Phase 1b: correct credentials but the account is suspended.
                $this->addError($attribute, Yii::t('app', 'This account has been suspended.'));
            } elseif (!$user->canAuthenticate()) {
                $this->addError($attribute, Yii::t('app', 'Incorrect username/email or password.'));
            }
        }
    }

    /**
     * Logs in a user using the provided username and password.
     * @return bool whether the user is logged in successfully
     */
    public function login(): bool
    {
        if ($this->validate()) {
            $ok = Yii::$app->user->login($this->getUser(), $this->rememberMe ? 3600 * 24 * 30 : 0);
            if ($ok) {
                $this->clearAttemptState();
                Yii::info(
                    sprintf('Login success for user_id=%d email="%s" ip="%s"', (int) $this->getUser()?->id, $this->email, $this->clientIp()),
                    'security.auth'
                );

                // SIP-0159/SIP-0161: log access + reset countdown if the account
                // was scheduled for deletion due to inactivity.
                $user = $this->getUser();
                if ($user) {
                    $rescued = false;
                    try {
                        $rescued = \app\components\AccessLogService::recordLogin($user, true, $this->requestIp(), $this->userAgent());
                    } catch (\Throwable) {
                        // Test DB may not have access-log tables.
                    }
                    if ($rescued) {
                        Yii::$app->session->setFlash('success', Yii::t('app', 'Welcome back! Automatic deletion of your account has been cancelled.'));
                    }
                }
            }
            return $ok;
        }

        return false;
    }

    /**
     * Finds user by [[username]]
     *
     * @return User|null
     */
    public function getUser(): User|null
    {
        if (!$this->_userLoaded) {
            $this->_user = User::findByEmailOrUsername($this->username !== '' ? $this->username : $this->email);
            $this->_userLoaded = true;
        }

        return $this->_user;
    }

    private function attemptWindowSeconds(): int
    {
        return max(60, (int) (getenv('GM_LOGIN_WINDOW_SECONDS') ?: 900));
    }

    private function maxAttempts(): int
    {
        return max(2, (int) (getenv('GM_LOGIN_MAX_ATTEMPTS') ?: 8));
    }

    private function blockSeconds(): int
    {
        return max(60, (int) (getenv('GM_LOGIN_BLOCK_SECONDS') ?: 900));
    }

    private function attemptKey(): string
    {
        return sprintf('gm:login:attempt:%s:%s', $this->clientIp(), strtolower(trim($this->loginIdentifier())));
    }

    private function blockKey(): string
    {
        return sprintf('gm:login:block:%s:%s', $this->clientIp(), strtolower(trim($this->loginIdentifier())));
    }

    private function clientIp(): string
    {
        $ip = Yii::$app?->request?->userIP;
        return is_string($ip) && $ip !== '' ? $ip : 'cli';
    }

    /** Real request IP for access-log storage (empty in CLI context). */
    private function requestIp(): string
    {
        $ip = Yii::$app?->request?->userIP;
        return is_string($ip) ? $ip : '';
    }

    private function userAgent(): string
    {
        $ua = Yii::$app?->request?->userAgent;
        return is_string($ua) ? $ua : '';
    }

    private function isTemporarilyBlocked(): bool
    {
        $blockedUntil = (int) Yii::$app->cache->get($this->blockKey());
        return $blockedUntil > time();
    }

    private function registerFailedAttempt(): void
    {
        $cache = Yii::$app->cache;
        $count = (int) $cache->get($this->attemptKey());
        $count++;
        $cache->set($this->attemptKey(), $count, $this->attemptWindowSeconds());

        if ($count >= $this->maxAttempts()) {
            $blockedUntil = time() + $this->blockSeconds();
            $cache->set($this->blockKey(), $blockedUntil, $this->blockSeconds());
            Yii::warning(
                sprintf(
                    'Login throttled for username="%s" ip="%s" until=%d',
                    $this->username,
                    $this->clientIp(),
                    $blockedUntil
                ),
                'security.auth'
            );
        }
    }

    private function clearAttemptState(): void
    {
        Yii::$app->cache->delete($this->attemptKey());
        Yii::$app->cache->delete($this->blockKey());
    }

    private function loginIdentifier(): string
    {
        return $this->username !== '' ? $this->username : $this->email;
    }

    private function syncLoginIdentifier(): void
    {
        if ($this->username === '' && $this->email !== '') {
            $this->username = $this->email;
        }
        if ($this->email === '' && $this->username !== '') {
            $this->email = $this->username;
        }
    }
}
