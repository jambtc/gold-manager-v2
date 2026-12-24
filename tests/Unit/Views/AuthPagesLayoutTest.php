<?php

declare(strict_types=1);

namespace app\tests\Unit\Views;

/**
 * Issue #36 (auth part) and #37: guards on the login / register / password pages.
 */
final class AuthPagesLayoutTest extends \Codeception\Test\Unit
{
    private function source(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/' . $path);
    }

    public function testAuthCardHasNoDecorationOverTheContent(): void
    {
        $css = $this->source('web/css/site.css');
        $this->assertDoesNotMatchRegularExpression('/\.auth-card::?(before|after)/', $css);
    }

    public function testErrorMessagesShowWheneverTheyHaveText(): void
    {
        $css = $this->source('web/css/site.css');
        $this->assertStringContainsString('.auth-input-group .invalid-feedback:not(:empty)', $css);
    }

    public function testRegisterUsernameRuleIsAHintNotALongPlaceholder(): void
    {
        $src = $this->source('views/site/register.php');
        $this->assertStringNotContainsString("'placeholder'      => Yii::t('app', 'Choose a username", $src);
        $this->assertStringContainsString("->hint(Yii::t('app', 'Choose a username (letters, numbers, _)'))", $src);
    }

    public function testLoginLabelMatchesWhatTheLoginAccepts(): void
    {
        $login = $this->source('views/site/login.php');
        $this->assertStringContainsString("->label(Yii::t('app', 'Username or email'))", $login);
        $form = $this->source('models/LoginForm.php');
        $this->assertStringContainsString('findByEmailOrUsername', $form);
        $this->assertStringNotContainsString("'Incorrect email or password.'", $form);
    }
}
