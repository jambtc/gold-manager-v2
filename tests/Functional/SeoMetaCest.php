<?php

declare(strict_types=1);

namespace app\tests\Functional;

use app\tests\Support\FunctionalTester;
use yii\helpers\Url;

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

    /** Issue #102: the sitemap lists the three public pages and nothing behind a login. */
    public function sitemapListsPublicPages(FunctionalTester $I): void
    {
        $I->amOnRoute('site/sitemap');
        $I->seeResponseCodeIs(200);
        $I->seeInSource('<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">');
        foreach (['/site/manual', '/site/privacy'] as $route) {
            $I->seeInSource('<loc>' . htmlspecialchars(Url::to([$route], true), ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</loc>');
        }
        $I->dontSeeInSource('login');
        $I->dontSeeInSource('register');
    }

    public function robotsDeclaresTheSitemap(FunctionalTester $I): void
    {
        $I->amOnRoute('site/robots');
        $I->seeResponseCodeIs(200);
        $I->seeInSource('User-agent: *');
        $I->seeInSource('Sitemap: ' . Url::to(['/site/sitemap'], true));
    }

    public function guestHomeHasDescriptionPreviewAndStructuredData(FunctionalTester $I): void
    {
        $I->amOnRoute('site/index');
        $I->seeElement('meta[name="description"]');
        $I->seeElement('link[rel="canonical"]');
        $I->seeElement('meta[property="og:image"]');
        $I->seeElement('meta[name="twitter:card"][content="summary_large_image"]');
        $I->seeElement('script[type="application/ld+json"]');
        $I->seeInSource('"@type":"VideoGame"');
    }

    public function manualAndPrivacyHaveADescription(FunctionalTester $I): void
    {
        $I->amOnRoute('site/manual');
        $I->seeElement('meta[name="description"]');
        $I->seeElement('meta[property="og:title"]');
        $I->amOnRoute('site/privacy');
        $I->seeElement('meta[name="description"]');
        $I->seeElement('link[rel="canonical"]');
    }

    public function loginHasNoSharePreview(FunctionalTester $I): void
    {
        $I->amOnRoute('site/login');
        $I->dontSeeElement('meta[property="og:title"]');
        $I->dontSeeElement('script[type="application/ld+json"]');
    }
}
