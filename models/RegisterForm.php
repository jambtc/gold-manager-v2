<?php

declare(strict_types=1);

namespace app\models;

use app\components\CountryContext;
use Yii;
use yii\base\Model;

class RegisterForm extends Model
{
    public string $username        = '';
    public string $email           = '';
    public string $password        = '';
    public string $passwordConfirm = '';
    public string $countryCode     = CountryContext::DEFAULT_COUNTRY;

    public function rules(): array
    {
        return [
            [['username', 'email', 'password', 'passwordConfirm', 'countryCode'], 'required'],
            [['username'], 'string', 'min' => 3, 'max' => 50],
            [['username'], 'match', 'pattern' => '/^[a-zA-Z0-9_]+$/', 'message' => Yii::t('app', 'Username can only contain letters, numbers and _.')],
            [['username'], 'unique', 'targetClass' => User::class, 'targetAttribute' => 'username'],
            [['email'], 'email'],
            [['email'], 'string', 'max' => 255],
            [['email'], 'unique', 'targetClass' => User::class, 'targetAttribute' => 'email', 'message' => Yii::t('app', 'This email is already registered.')],
            [['password'], 'string', 'min' => 6],
            [['passwordConfirm'], 'compare', 'compareAttribute' => 'password', 'message' => Yii::t('app', 'Passwords do not match.')],
            [['countryCode'], 'in', 'range' => array_keys(CountryContext::catalog())],
        ];
    }

    public function attributeLabels(): array
    {
        return [
            'username'        => Yii::t('app', 'Username'),
            'email'           => Yii::t('app', 'Email'),
            'password'        => Yii::t('app', 'Password'),
            'passwordConfirm' => Yii::t('app', 'Confirm password'),
            'countryCode'     => Yii::t('app', 'Country'),
        ];
    }

    /**
     * @return array<string,string>
     */
    public function countryOptions(): array
    {
        return CountryContext::dropdownOptions();
    }

    /**
     * Creates and saves the User record. Returns the User on success, null on failure.
     */
    public function register(): ?User
    {
        if (!$this->validate()) {
            return null;
        }

        $user = new User();
        $user->username      = $this->username;
        $user->email         = strtolower(trim($this->email));
        $user->role          = User::ROLE_MANAGER;
        $user->status        = User::STATUS_PENDING;
        $user->country_code  = CountryContext::normalize($this->countryCode);
        $user->language      = CountryContext::languageForCountry($user->country_code);
        $user->password_hash = Yii::$app->security->generatePasswordHash($this->password);
        $user->auth_key      = Yii::$app->security->generateRandomString();
        $user->created_at    = time();
        $user->updated_at    = time();

        return $user->save(false) ? $user : null;
    }
}
