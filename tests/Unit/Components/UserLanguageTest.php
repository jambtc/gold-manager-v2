<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\AccountRetentionService;
use app\components\NewsService;
use app\components\NotificationService;
use app\components\UserLanguage;
use app\jobs\AccountRetentionMailJob;
use app\models\NewsItem;
use app\models\User;
use Codeception\Test\Unit;
use Yii;
use yii\db\Transaction;
use yii\mail\MailerInterface;
use yii\queue\Queue;

/**
 * News and emails built by console commands and queue jobs follow the
 * recipient's saved language, whatever the application language is.
 */
final class UserLanguageTest extends Unit
{
    private ?Transaction $_transaction = null;
    private string $_language = 'en-US';
    private mixed $_queue = null;
    private ?MailerInterface $_mailer = null;

    protected function _before(): void
    {
        $this->_transaction = Yii::$app->db->beginTransaction();
        $this->_language = Yii::$app->language;
        $this->_queue = Yii::$app->has('queue') ? Yii::$app->get('queue') : null;
        $this->_mailer = Yii::$app->mailer;
    }

    protected function _after(): void
    {
        Yii::$app->language = $this->_language;
        Yii::$app->set('queue', $this->_queue);
        Yii::$app->set('mailer', $this->_mailer);
        $this->_transaction?->rollBack();
    }

    private function user(string $language, int $lastSeen = 0): int
    {
        $now = time();
        Yii::$app->db->createCommand()->insert('{{%user}}', [
            'username' => 'user-language-' . bin2hex(random_bytes(6)),
            'email' => 'user-language-' . bin2hex(random_bytes(6)) . '@example.test',
            'password_hash' => 'test-only',
            'auth_key' => 'test-only',
            'role' => User::ROLE_MANAGER,
            'status' => User::STATUS_ACTIVE,
            'language' => $language,
            'created_at' => $lastSeen ?: $now,
            'updated_at' => $lastSeen ?: $now,
            'last_login_at' => $lastSeen ?: $now,
        ])->execute();

        return (int) Yii::$app->db->getLastInsertID();
    }

    public function testSavedLanguageIsUsedAndMissingOrUnknownFallsBackToItalian(): void
    {
        $this->assertSame('en-US', UserLanguage::of($this->user('en-US')));
        $this->assertSame('it-IT', UserLanguage::of($this->user('it-IT')));
        $this->assertSame('it-IT', UserLanguage::of($this->user('fr-FR')));
        $this->assertSame('it-IT', UserLanguage::of($this->user('')));
        $this->assertSame('it-IT', UserLanguage::of(null));
        $this->assertSame('it-IT', UserLanguage::of(0));
        $this->assertSame('it-IT', UserLanguage::of(PHP_INT_MAX));
    }

    public function testApplicationLanguageIsRestoredAfterwardsEvenOnError(): void
    {
        Yii::$app->language = 'en-US';
        $seen = UserLanguage::run($this->user('it-IT'), static fn (): string => Yii::$app->language);
        $this->assertSame('it-IT', $seen);
        $this->assertSame('en-US', Yii::$app->language);

        $caught = '';
        try {
            UserLanguage::run($this->user('it-IT'), static function (): void {
                throw new \RuntimeException('boom');
            });
        } catch (\RuntimeException $e) {
            $caught = $e->getMessage();
        }
        $this->assertSame('boom', $caught, 'The exception must reach the caller.');
        $this->assertSame('en-US', Yii::$app->language);
    }

    /** @return array<string,array{string}> */
    public static function consoleLanguages(): array
    {
        return ['console in English' => ['en-US'], 'console in Italian' => ['it-IT']];
    }

    /** @dataProvider consoleLanguages */
    public function testNewsFollowsTheRecipientLanguage(string $consoleLanguage): void
    {
        Yii::$app->language = $consoleLanguage;
        $english = $this->user('en-US');
        $italian = $this->user('it-IT');
        $noPreference = $this->user('');

        foreach ([$english, $italian, $noPreference] as $userId) {
            NotificationService::preMatch($userId, 'Alpha', 'Beta', 1, '/fixture/view?id=1');
        }

        $this->assertSame('Alpha vs Beta — kick-off in 15 min', $this->latestTitle($english));
        $this->assertSame("Alpha vs Beta — calcio d'inizio tra 15 min", $this->latestTitle($italian));
        $this->assertSame("Alpha vs Beta — calcio d'inizio tra 15 min", $this->latestTitle($noPreference));
        $this->assertSame($consoleLanguage, Yii::$app->language);
    }

    public function testBroadcastBuildsTheTextOncePerRecipientLanguage(): void
    {
        Yii::$app->language = 'en-US';
        $english = $this->user('en-US');
        $italian = $this->user('it-IT');
        $now = time();
        foreach ([$english, $italian] as $userId) {
            Yii::$app->db->createCommand()->insert('{{%team}}', [
                'user_id' => $userId, 'is_cpu' => 0, 'name' => 'user-language-' . $userId,
                'created_at' => $now, 'updated_at' => $now,
            ])->execute();
        }

        NewsService::broadcastLocalized(NewsItem::CAT_SYSTEM, 'i', static fn (): array => [
            Yii::t('app', 'The League has updated the prize money'),
            '',
        ]);

        $this->assertSame('The League has updated the prize money', $this->latestTitle($english));
        $this->assertSame('La Lega ha aggiornato i premi', $this->latestTitle($italian));
        $this->assertSame('en-US', Yii::$app->language);
    }

    public function testRetentionEmailFollowsTheRecipientLanguage(): void
    {
        Yii::$app->language = 'en-US';
        $longAgo = time() - 400 * 86400;
        $english = $this->user('en-US', $longAgo);
        $italian = $this->user('it-IT', $longAgo);

        /** @var array<int,AccountRetentionMailJob> $jobs */
        $jobs = [];
        $queue = $this->createMock(Queue::class);
        $queue->method('push')->willReturnCallback(static function ($job) use (&$jobs): string {
            if ($job instanceof AccountRetentionMailJob) {
                $jobs[$job->userId] = $job;
            }
            return '1';
        });
        Yii::$app->set('queue', $queue);

        AccountRetentionService::scanInactive();

        $this->assertSame('Inactive account notice — Gold Manager', $jobs[$english]->subject);
        $this->assertSame('Avviso account inattivo — Gold Manager', $jobs[$italian]->subject);

        $bodies = new \ArrayObject();
        Yii::$app->set('mailer', $this->capturingMailer($bodies));
        $jobs[$english]->execute($queue);
        $jobs[$italian]->execute($queue);

        $this->assertCount(2, $bodies);
        $this->assertStringContainsString('Privacy Policy', (string) $bodies[0]);
        $this->assertStringContainsString('Informativa sulla privacy', (string) $bodies[1]);
        $this->assertSame('en-US', Yii::$app->language);
    }

    public function testPasswordResetEmailIsRenderedInTheGivenLanguage(): void
    {
        $user = new User(['username' => 'reset<b>']);
        $render = static fn (): string => Yii::$app->view->renderFile('@app/mail/passwordResetToken.php', [
            'user' => $user,
            'resetUrl' => 'https://example.test/reset?token=a&b',
        ]);

        $english = UserLanguage::runIn('en-US', $render);
        $italian = UserLanguage::runIn('it-IT', $render);

        $this->assertStringContainsString('You asked to reset the password', $english);
        $this->assertStringContainsString('Hai richiesto il reset della password', $italian);
        $this->assertStringContainsString('Reimposta password', $italian);
        $this->assertStringNotContainsString('Ciao', $english);
        $this->assertStringContainsString('reset&lt;b&gt;', $english);
        $this->assertStringContainsString('token=a&amp;b', $english);
    }

    private function latestTitle(int $userId): string
    {
        return (string) NewsItem::find()
            ->select('title')
            ->where(['user_id' => $userId])
            ->orderBy(['id' => SORT_DESC])
            ->scalar();
    }

    /**
     * A mailer that keeps the rendered bodies in memory: nothing is sent or written.
     *
     * @param \ArrayObject<int,string> $bodies
     */
    private function capturingMailer(\ArrayObject $bodies): \yii\symfonymailer\Mailer
    {
        return new class (['viewPath' => '@app/mail', 'useFileTransport' => false, 'sink' => $bodies]) extends \yii\symfonymailer\Mailer {
            /** @var \ArrayObject<int,string>|null */
            public ?\ArrayObject $sink = null;

            protected function sendMessage($message): bool
            {
                if ($message instanceof \yii\symfonymailer\Message) {
                    $this->sink?->append((string) $message->getSymfonyEmail()->getHtmlBody());
                }

                return true;
            }
        };
    }
}
