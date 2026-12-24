<?php

declare(strict_types=1);

namespace app\tests\Functional;

use app\tests\Support\FunctionalTester;

/**
 * Issue #37: an invalid registration shows a specific message under each
 * invalid field, linked to its input. No account is created.
 */
final class RegisterFormValidationCest
{
    public function _before(FunctionalTester $I): void
    {
        $I->amOnRoute('site/register');
    }

    public function emptyFormShowsARequiredMessagePerField(FunctionalTester $I): void
    {
        $I->submitForm('#register-form', []);
        $I->see('Username cannot be blank.', '#registerform-username-error');
        $I->see('Email cannot be blank.', '#registerform-email-error');
        $I->see('Password cannot be blank.', '#registerform-password-error');
        $I->see('Confirm password cannot be blank.', '#registerform-passwordconfirm-error');
        $I->dontSeeInCurrentUrl('pending');
    }

    public function invalidValuesShowSpecificMessages(FunctionalTester $I): void
    {
        $I->submitForm('#register-form', [
            'RegisterForm[username]'        => 'bad name!',
            'RegisterForm[email]'           => 'not-an-email',
            'RegisterForm[password]'        => 'abc',
            'RegisterForm[passwordConfirm]' => 'abd',
        ]);
        $I->see('Username can only contain letters, numbers and _.', '#registerform-username-error');
        $I->see('Email is not a valid email address.', '#registerform-email-error');
        $I->see('Password should contain at least 6 characters.', '#registerform-password-error');
        $I->see('Passwords do not match.', '#registerform-passwordconfirm-error');
        $I->dontSeeInCurrentUrl('pending');
    }

    public function errorsAreLinkedToTheirInputs(FunctionalTester $I): void
    {
        $I->submitForm('#register-form', []);
        foreach (['email', 'password', 'passwordconfirm'] as $field) {
            $id = 'registerform-' . $field;
            $I->seeElement('#' . $id . '[aria-invalid="true"][aria-describedby="' . $id . '-error"]');
            $I->seeElement('#' . $id . '-error[aria-live="polite"]');
        }
        $I->seeElement('#registerform-username[aria-describedby="registerform-username-hint registerform-username-error"]');
        $I->seeElement('#registerform-username-hint');
    }
}
