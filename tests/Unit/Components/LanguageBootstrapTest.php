<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\LanguageBootstrap;
use app\models\User;
use Yii;
use yii\web\Request;

/**
 * Issue #41: visitors get the browser language among the supported ones (Italian
 * when nothing matches), logged-in managers keep the language saved in Settings.
 */
final class LanguageBootstrapTest extends \Codeception\Test\Unit
{
    private string $originalLanguage = 'en-US';

    protected function _before(): void
    {
        $this->originalLanguage = Yii::$app->language;
    }

    protected function _after(): void
    {
        Yii::$app->user->setIdentity(null);
        Yii::$app->request->setAcceptableLanguages([]);
        Yii::$app->language = $this->originalLanguage;
    }

    /** @param list<string> $accept */
    private function request(array $accept): Request
    {
        $request = new Request();
        $request->setAcceptableLanguages($accept);

        return $request;
    }

    public function testVisitorWithItalianBrowserGetsItalian(): void
    {
        $this->assertSame('it-IT', LanguageBootstrap::resolve(null, $this->request(['it-IT', 'it', 'en-US'])));
        $this->assertSame('it-IT', LanguageBootstrap::resolve(null, $this->request(['it'])));
    }

    public function testVisitorWithEnglishBrowserGetsEnglish(): void
    {
        $this->assertSame('en-US', LanguageBootstrap::resolve(null, $this->request(['en-US', 'en'])));
        // A British browser sends en-GB followed by the bare en tag.
        $this->assertSame('en-US', LanguageBootstrap::resolve(null, $this->request(['en-GB', 'en'])));
    }

    public function testVisitorWithoutAMatchingLanguageFallsBackToItalian(): void
    {
        $this->assertSame('it-IT', LanguageBootstrap::resolve(null, $this->request([])));
        $this->assertSame('it-IT', LanguageBootstrap::resolve(null, $this->request(['fr-FR', 'de'])));
    }

    public function testManagerPreferenceWinsOverBrowser(): void
    {
        $this->assertSame('en-US', LanguageBootstrap::resolve('en-US', $this->request(['it-IT'])));
        $this->assertSame('it-IT', LanguageBootstrap::resolve('it-IT', $this->request(['en-US'])));
    }

    public function testUnsupportedSavedLanguageFallsBackToBrowser(): void
    {
        $this->assertSame('en-US', LanguageBootstrap::resolve('xx-XX', $this->request(['en-US'])));
        $this->assertSame('it-IT', LanguageBootstrap::resolve('', $this->request([])));
    }

    public function testBootstrapAppliesBrowserLanguageToVisitor(): void
    {
        Yii::$app->user->setIdentity(null);
        Yii::$app->request->setAcceptableLanguages(['en-US', 'en']);

        (new LanguageBootstrap())->bootstrap(Yii::$app);

        $this->assertSame('en-US', Yii::$app->language);

        Yii::$app->request->setAcceptableLanguages(['it-IT', 'it']);
        (new LanguageBootstrap())->bootstrap(Yii::$app);

        $this->assertSame('it-IT', Yii::$app->language);
    }

    public function testBootstrapAppliesManagerPreference(): void
    {
        $manager = new User();
        $manager->language = 'en-US';
        Yii::$app->user->setIdentity($manager);
        Yii::$app->request->setAcceptableLanguages(['it-IT', 'it']);

        (new LanguageBootstrap())->bootstrap(Yii::$app);

        $this->assertSame('en-US', Yii::$app->language);

        $manager->language = 'it-IT';
        Yii::$app->request->setAcceptableLanguages(['en-US', 'en']);
        (new LanguageBootstrap())->bootstrap(Yii::$app);

        $this->assertSame('it-IT', Yii::$app->language);
    }
}
