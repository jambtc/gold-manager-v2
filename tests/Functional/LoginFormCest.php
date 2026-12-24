<?php

declare(strict_types=1);

namespace app\tests\Functional;

use app\tests\Support\FunctionalTester;
use app\tests\Support\TestUserSeeder;

final class LoginFormCest
{
    public function _before(FunctionalTester $I)
    {
        TestUserSeeder::seed();
        $I->amOnRoute('site/login');
    }

    public function openLoginPage(FunctionalTester $I)
    {
        $I->seeInTitle('Login');
        $I->see('Login', '#login-form button');
    }

    // demonstrates `amLoggedInAs` method
    public function internalLoginById(FunctionalTester $I)
    {
        $I->amLoggedInAs(100);
        $I->amOnPage('/');
        $I->see('Logout');
    }

    // demonstrates `amLoggedInAs` method
    public function internalLoginByInstance(FunctionalTester $I)
    {
        $I->amLoggedInAs(\app\models\User::findByUsername('admin'));
        $I->amOnPage('/');
        $I->see('Logout');
    }

    public function loginWithEmptyCredentials(FunctionalTester $I)
    {
        $I->submitForm('#login-form', []);
        $I->expectTo('see validations errors');
        $I->see('Username or email cannot be blank.');
        $I->see('Password cannot be blank.');
        // Issue #37: each message is tied to its input.
        $I->seeElement('#loginform-username[aria-describedby="loginform-username-error"]');
        $I->seeElement('#loginform-username-error.invalid-feedback');
    }

    public function loginLabelSaysUsernameOrEmail(FunctionalTester $I)
    {
        // Issue #37: the field accepts both, label and error must say so.
        $I->see('Username or email', 'label[for="loginform-username"]');
    }

    public function loginWithWrongCredentials(FunctionalTester $I)
    {
        $I->submitForm('#login-form', [
            'LoginForm[username]' => 'admin',
            'LoginForm[password]' => 'wrong',
        ]);
        $I->expectTo('see validations errors');
        $I->see('Incorrect username/email or password.');
    }

    public function loginSuccessfully(FunctionalTester $I)
    {
        $I->submitForm('#login-form', [
            'LoginForm[username]' => 'admin',
            'LoginForm[password]' => 'demo',
        ]);
        $I->see('Logout');
        $I->dontSeeElement('form#login-form');
    }
}
