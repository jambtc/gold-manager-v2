<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use Codeception\Test\Unit;

/**
 * SIP-0298: mailer and sender settings come from the environment, the same for web and console.
 */
final class MailerConfigTest extends Unit
{
    private const VARS = ['SMTP_HOST', 'SMTP_PORT', 'SMTP_USER', 'SMTP_PASS', 'SMTP_SCHEME', 'GM_ADMIN_EMAIL', 'GM_SENDER_EMAIL', 'GM_SENDER_NAME', 'GM_PRIVACY_URL'];

    /** @var array<string,string|false> */
    private array $_saved = [];

    protected function _before(): void
    {
        foreach (self::VARS as $name) {
            $this->_saved[$name] = getenv($name);
            putenv($name);
        }
    }

    protected function _after(): void
    {
        foreach ($this->_saved as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
    }

    public function testWithoutSmtpHostMailIsWrittenToFiles(): void
    {
        $mailer = require dirname(__DIR__, 3) . '/config/mailer.php';

        $this->assertTrue($mailer['useFileTransport']);
        $this->assertArrayNotHasKey('transport', $mailer);
    }

    public function testSmtpRelayComesFromTheEnvironment(): void
    {
        putenv('SMTP_HOST=smtp-relay.example.test');
        putenv('SMTP_USER=relay-user');
        putenv('SMTP_PASS=relay-pass');

        $mailer = require dirname(__DIR__, 3) . '/config/mailer.php';

        $this->assertFalse($mailer['useFileTransport']);
        $this->assertSame('smtp', $mailer['transport']['scheme']);
        $this->assertSame('smtp-relay.example.test', $mailer['transport']['host']);
        $this->assertSame(587, $mailer['transport']['port']);
        $this->assertSame('relay-user', $mailer['transport']['username']);
        $this->assertSame('relay-pass', $mailer['transport']['password']);
    }

    public function testConsoleApplicationHasTheSameMailer(): void
    {
        $console = require dirname(__DIR__, 3) . '/config/console.php';

        $this->assertSame(\yii\symfonymailer\Mailer::class, $console['components']['mailer']['class']);
    }

    public function testSenderAndContactsComeFromTheEnvironment(): void
    {
        $defaults = require dirname(__DIR__, 3) . '/config/params.php';
        $this->assertSame('Gold Manager', $defaults['senderName']);
        $this->assertSame('', $defaults['privacyUrl']);

        putenv('GM_ADMIN_EMAIL=contact@example.test');
        putenv('GM_SENDER_EMAIL=sender@example.test');
        putenv('GM_SENDER_NAME=Sender Name');
        putenv('GM_PRIVACY_URL=https://example.test/privacy');
        $params = require dirname(__DIR__, 3) . '/config/params.php';

        $this->assertSame('contact@example.test', $params['adminEmail']);
        $this->assertSame('sender@example.test', $params['senderEmail']);
        $this->assertSame('Sender Name', $params['senderName']);
        $this->assertSame('https://example.test/privacy', $params['privacyUrl']);
    }
}
