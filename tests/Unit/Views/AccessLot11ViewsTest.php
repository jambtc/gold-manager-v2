<?php

declare(strict_types=1);

namespace app\tests\Unit\Views;

use app\models\ManagerReputation;

/**
 * SIP-0307 lot 11: guards on the access pages and the objectives page.
 */
final class AccessLot11ViewsTest extends \Codeception\Test\Unit
{
    private function source(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/' . $path);
    }

    public function testPasswordPagesShowErrorsInTheCardWithoutInlineJs(): void
    {
        foreach (['views/site/forgot-password.php', 'views/site/reset-password.php'] as $path) {
            $src = $this->source($path);
            $this->assertStringNotContainsString('registerJs(', $src, "$path registers inline JS");
            $this->assertStringNotContainsString('Swal.fire', $src, "$path still fires a toast");
            $this->assertStringContainsString('class="auth-alert" role="alert"', $src, "$path has no inline error");
            $this->assertStringContainsString('Html::encode($error)', $src, "$path must encode the error");
        }
    }

    public function testPasswordInputsHaveLinkedLabels(): void
    {
        $forgot = $this->source('views/site/forgot-password.php');
        $this->assertStringContainsString('for="forgot-email"', $forgot);
        $this->assertStringContainsString('id="forgot-email"', $forgot);

        $reset = $this->source('views/site/reset-password.php');
        foreach (['reset-password', 'reset-password-confirm'] as $id) {
            $this->assertStringContainsString('for="' . $id . '"', $reset);
            $this->assertStringContainsString('id="' . $id . '"', $reset);
        }
    }

    public function testRememberMeLabelIsARealLabel(): void
    {
        $login = $this->source('views/site/login.php');
        $this->assertStringContainsString("->label(Yii::t('app', 'Remember me'))", $login);
        $this->assertStringNotContainsString("'label'       => Yii::t('app', 'Remember me')", $login);
    }

    public function testObjectivesUsesTheRealReputationTiers(): void
    {
        $src = $this->source('views/site/objectives.php');
        foreach (['TIER_UNKNOWN', 'TIER_RISING', 'TIER_RELIABLE', 'TIER_RESPECTED', 'TIER_ELITE'] as $const) {
            $this->assertTrue(defined(ManagerReputation::class . '::' . $const), "$const is missing");
            $this->assertStringContainsString('ManagerReputation::' . $const, $src);
        }
        $this->assertStringNotContainsString("'bronze'", $src);
        $this->assertStringContainsString("Yii::t('app', '{tier} Manager'", $src);
        $this->assertStringNotContainsString("<?= \$m['icon'] ?>", $src);
        $this->assertStringNotContainsString("<?= \$def['icon'] ?>", $src);
        $this->assertStringNotContainsString("date('d M Y'", $src);
    }

    public function testForgotPasswordDoesNotRevealWhichEmailsExist(): void
    {
        $src = $this->source('controllers/SiteController.php');
        $this->assertStringNotContainsString('No account found with that email.', $src);
        $this->assertStringNotContainsString('Could not send email. Contact the administrator.', $src);
    }

    public function testAccessErrorsAreTranslated(): void
    {
        $catalogue = require dirname(__DIR__, 3) . '/messages/it-IT/app.php';
        foreach ([
            'Passwords do not match.',
            'Password must be at least 6 characters.',
            'Invalid or expired reset link.',
            'Password updated. You can now log in.',
            '{tier} Manager',
        ] as $key) {
            $this->assertNotSame('', $catalogue[$key] ?? '', "Missing translation: $key");
        }
    }
}
