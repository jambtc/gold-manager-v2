<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\commands\EconomyController;
use app\components\CountryContext;
use app\components\FriendlyChallengeService;
use app\models\Competition;
use app\models\FriendlyChallenge;
use app\models\NewsItem;
use app\models\Team;
use app\models\User;
use Codeception\Test\Unit;
use Yii;
use yii\db\Transaction;

/**
 * News written by console commands (friendly expiry, promotion/relegation)
 * come out in the language saved on the recipient's account.
 */
final class ConsoleNewsLanguageTest extends Unit
{
    private ?Transaction $_transaction = null;
    private string $_language = 'en-US';

    protected function _before(): void
    {
        $this->_transaction = Yii::$app->db->beginTransaction();
        $this->_language = Yii::$app->language;
    }

    protected function _after(): void
    {
        Yii::$app->language = $this->_language;
        $this->_transaction?->rollBack();
    }

    private function user(string $language): int
    {
        $now = time();
        Yii::$app->db->createCommand()->insert('{{%user}}', [
            'username' => 'console-news-' . bin2hex(random_bytes(6)),
            'email' => 'console-news-' . bin2hex(random_bytes(6)) . '@example.test',
            'password_hash' => 'test-only',
            'auth_key' => 'test-only',
            'role' => User::ROLE_MANAGER,
            'status' => User::STATUS_ACTIVE,
            'language' => $language,
            'created_at' => $now,
            'updated_at' => $now,
            'last_login_at' => $now,
        ])->execute();

        return (int) Yii::$app->db->getLastInsertID();
    }

    private function team(?int $userId): int
    {
        $now = time();
        Yii::$app->db->createCommand()->insert('{{%team}}', [
            'user_id' => $userId, 'is_cpu' => $userId === null ? 1 : 0,
            'name' => 'console-news-' . bin2hex(random_bytes(4)),
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();

        return (int) Yii::$app->db->getLastInsertID();
    }

    /** @return array{title:string,body:string} */
    private function latestNews(int $userId): array
    {
        $row = NewsItem::find()
            ->select(['title', 'body'])
            ->where(['user_id' => $userId])
            ->orderBy(['id' => SORT_DESC])
            ->asArray()
            ->one();

        return ['title' => (string) ($row['title'] ?? ''), 'body' => (string) ($row['body'] ?? '')];
    }

    public function testExpiredFriendlyNewsFollowsTheChallengerLanguage(): void
    {
        Yii::$app->language = 'it-IT';
        $english = $this->user('en-US');
        $italian = $this->user('it-IT');
        $opponent = $this->team(null);
        $old = time() - 2 * 86400;
        foreach ([$english, $italian] as $userId) {
            Yii::$app->db->createCommand()->insert('{{%friendly_challenge}}', [
                'challenger_id' => $this->team($userId),
                'challenged_id' => $opponent,
                'status' => FriendlyChallenge::STATUS_PENDING,
                'proposed_at' => $old + 3600,
                'created_at' => $old,
            ])->execute();
        }

        FriendlyChallengeService::expirePendingChallenges();

        $this->assertSame(
            ['title' => 'Friendly challenge expired', 'body' => 'Your challenge received no reply within 24 hours.'],
            $this->latestNews($english)
        );
        $this->assertSame(
            ['title' => 'Sfida amichevole scaduta', 'body' => 'La tua sfida non ha ricevuto risposta entro 24 ore.'],
            $this->latestNews($italian)
        );
        $this->assertSame('it-IT', Yii::$app->language);
    }

    public function testDivisionMoveNewsFollowsTheManagerLanguage(): void
    {
        Yii::$app->language = 'it-IT';
        $serieC = new Competition(['tier' => Competition::TIER_C, 'group_number' => 1, 'country_code' => CountryContext::DEFAULT_COUNTRY]);
        $serieB = new Competition(['tier' => Competition::TIER_B, 'group_number' => 1, 'country_code' => CountryContext::DEFAULT_COUNTRY]);
        $controller = new EconomyController('economy', Yii::$app);
        $publish = new \ReflectionMethod($controller, 'publishDivisionMoveNews');

        $english = $this->user('en-US');
        $italian = $this->user('it-IT');
        $publish->invoke($controller, new Team(['user_id' => $english, 'name' => 'Alpha']), $serieC, $serieB, true);
        $publish->invoke($controller, new Team(['user_id' => $italian, 'name' => 'Beta']), $serieB, $serieC, false);

        $this->assertSame(
            ['title' => 'Promoted to Serie B', 'body' => 'Alpha moves up from Serie C to Serie B.'],
            $this->latestNews($english)
        );
        $this->assertSame(
            ['title' => 'Retrocessione in Serie C', 'body' => 'Beta scende da Serie B a Serie C.'],
            $this->latestNews($italian)
        );
        $this->assertSame('it-IT', Yii::$app->language);
    }
}
