<?php

declare(strict_types=1);

namespace app\tests\Functional;

use app\tests\Support\FunctionalTester;

final class SeoMetaCest
{
    public function publicPageIsIndexable(FunctionalTester $I): void
    {
        $I->amOnRoute('site/manual');
        $I->seeInTitle('| Gold Manager');
        $I->dontSeeInTitle('My Application');
        $I->dontSeeElement('meta[name="robots"]');
    }

    public function loginIsNotIndexed(FunctionalTester $I): void
    {
        $I->amOnRoute('site/login');
        $I->seeInTitle('Login | Gold Manager');
        $I->seeElement('meta[name="robots"][content="noindex, nofollow"]');
    }

    public function registerIsNotIndexed(FunctionalTester $I): void
    {
        $I->amOnRoute('site/register');
        $I->seeElement('meta[name="robots"][content="noindex, nofollow"]');
    }

    public function forgotPasswordIsNotIndexed(FunctionalTester $I): void
    {
        $I->amOnRoute('site/forgot-password');
        $I->seeElement('meta[name="robots"][content="noindex, nofollow"]');
    }
}
