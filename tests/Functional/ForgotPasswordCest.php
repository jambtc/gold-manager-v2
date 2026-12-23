<?php

declare(strict_types=1);

namespace app\tests\Functional;

use app\tests\Support\FunctionalTester;

/**
 * The forgot password page answers the same way for any email, so it cannot be
 * used to find out which accounts exist.
 */
final class ForgotPasswordCest
{
    public function unknownEmailGetsTheGenericMessage(FunctionalTester $I): void
    {
        $I->amOnRoute('site/forgot-password');
        $I->submitForm('form[action*="forgot-password"]', ['email' => 'nobody-' . uniqid() . '@example.invalid']);
        $I->see('If an account exists for that email, a reset link has been sent.');
        $I->dontSee('No account found');
        $I->dontSeeElement('.auth-alert');
    }
}
