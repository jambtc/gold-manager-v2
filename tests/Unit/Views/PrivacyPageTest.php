<?php

declare(strict_types=1);

namespace app\tests\Unit\Views;

use Codeception\Test\Unit;
use Yii;

/**
 * SIP-0298: the in-app privacy page shows the configured contact and links the full notice.
 */
final class PrivacyPageTest extends Unit
{
    /** @var array<string,mixed> */
    private array $_params = [];

    protected function _before(): void
    {
        $this->_params = Yii::$app->params;
    }

    protected function _after(): void
    {
        Yii::$app->params = $this->_params;
    }

    public function testShowsTheConfiguredContactAndFullNoticeLink(): void
    {
        Yii::$app->params['adminEmail'] = 'privacy@example.test';
        Yii::$app->params['privacyUrl'] = 'https://example.test/privacy#game';

        $html = Yii::$app->view->renderFile('@app/views/site/privacy.php');

        $this->assertStringContainsString('href="mailto:privacy@example.test"', $html);
        $this->assertStringContainsString('href="https://example.test/privacy#game"', $html);
    }

    public function testNoLinkWithoutAPrivacyUrl(): void
    {
        Yii::$app->params['adminEmail'] = 'privacy@example.test';
        Yii::$app->params['privacyUrl'] = '';

        $html = Yii::$app->view->renderFile('@app/views/site/privacy.php');

        $this->assertStringNotContainsString('full privacy notice', $html);
    }

    public function testContactIsEncoded(): void
    {
        Yii::$app->params['adminEmail'] = '<b>x</b>@example.test';

        $html = Yii::$app->view->renderFile('@app/views/site/privacy.php');

        $this->assertStringNotContainsString('<b>x</b>', $html);
    }
}
