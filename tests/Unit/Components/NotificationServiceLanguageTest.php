<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\NotificationService;
use app\models\NewsItem;
use app\models\User;
use Codeception\Test\Unit;
use Yii;
use yii\db\Transaction;

/**
 * Injury, discipline and transfer notifications are written in the
 * recipient's language: news title, body and the queued Telegram text.
 * Nothing is sent: the Telegram text is only read back from the queue table,
 * and everything is rolled back.
 */
final class NotificationServiceLanguageTest extends Unit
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
        $suffix = bin2hex(random_bytes(6));
        Yii::$app->db->createCommand()->insert('{{%user}}', [
            'username' => 'notif-language-' . $suffix,
            'email' => 'notif-language-' . $suffix . '@example.test',
            'password_hash' => 'test-only',
            'auth_key' => 'test-only',
            'role' => User::ROLE_MANAGER,
            'status' => User::STATUS_ACTIVE,
            'language' => $language,
            // Fake values: the delivery row is only queued, never dispatched.
            'telegram_enabled' => 1,
            'telegram_chat_id' => 'test-only',
            'telegram_bot_token' => 'test-only',
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();

        return (int) Yii::$app->db->getLastInsertID();
    }

    /** @return array{string,string,string} title, body, Telegram text */
    private function latest(int $userId): array
    {
        $news = NewsItem::find()->where(['user_id' => $userId])->orderBy(['id' => SORT_DESC])->one();
        $telegram = (new \yii\db\Query())
            ->select('telegram_text')
            ->from('{{%notification_delivery}}')
            ->where(['user_id' => $userId])
            ->orderBy(['id' => SORT_DESC])
            ->scalar();

        return [(string) $news?->title, (string) $news?->body, (string) $telegram];
    }

    /** @return array<string,array{string}> */
    public static function consoleLanguages(): array
    {
        return ['console in English' => ['en-US'], 'console in Italian' => ['it-IT']];
    }

    /** @dataProvider consoleLanguages */
    public function testEnglishRecipientGetsEnglishTexts(string $consoleLanguage): void
    {
        Yii::$app->language = $consoleLanguage;
        $userId = $this->user('en-US');

        NotificationService::injury($userId, 'Rossi', 'hamstring', 3);
        $this->assertSame([
            'Rossi injured: hamstring',
            'Out for 3 week(s)',
            '🏥 <b>Rossi</b> injured (hamstring) — out for 3 week(s)',
        ], $this->latest($userId));

        NotificationService::discipline($userId, 'Rossi', 'red card', 2);
        $this->assertSame([
            'Rossi suspended (red card)',
            'Misses 2 match(es)',
            '🟥 <b>Rossi</b> suspended (red card) — misses 2 match(es)',
        ], $this->latest($userId));

        NotificationService::transferOffer($userId, 'Rossi', 'Beta FC', 1250000);
        $this->assertSame([
            'Offer for Rossi: €1,250,000',
            'From Beta FC',
            '💰 <b>Offer received</b> for Rossi from Beta FC: €1,250,000',
        ], $this->latest($userId));

        NotificationService::transferCompleted($userId, 'Rossi', 'sold', 900000);
        $this->assertSame(['Sold: Rossi — €900,000', '', '💸 <b>Sold</b> Rossi for €900,000'], $this->latest($userId));

        NotificationService::transferCompleted($userId, 'Bianchi', 'bought', 500000);
        $this->assertSame(['Bought: Bianchi — €500,000', '', '🤝 <b>Bought</b> Bianchi for €500,000'], $this->latest($userId));

        NotificationService::friendlyChallenge($userId, 'Gamma');
        $this->assertSame([
            'Friendly challenge from Gamma',
            '',
            '📩 <b>Friendly challenge</b> received from Gamma',
        ], $this->latest($userId));

        $this->assertSame($consoleLanguage, Yii::$app->language, 'The application language must be restored.');
    }

    /** @dataProvider consoleLanguages */
    public function testItalianRecipientGetsItalianTexts(string $consoleLanguage): void
    {
        Yii::$app->language = $consoleLanguage;
        $userId = $this->user('it-IT');

        NotificationService::injury($userId, 'Rossi', 'stiramento', 3);
        $this->assertSame([
            'Rossi infortunato: stiramento',
            'Fuori 3 settimane',
            '🏥 <b>Rossi</b> infortunato (stiramento) — fuori 3 settimane',
        ], $this->latest($userId));

        NotificationService::discipline($userId, 'Rossi', 'espulsione', 2);
        $this->assertSame([
            'Rossi squalificato (espulsione)',
            'Salta 2 gara/e',
            '🟥 <b>Rossi</b> squalificato (espulsione) — salta 2 gara/e',
        ], $this->latest($userId));

        NotificationService::transferOffer($userId, 'Rossi', 'Beta FC', 1250000);
        $this->assertSame([
            'Offerta per Rossi: €1,250,000',
            'Da Beta FC',
            '💰 <b>Offerta ricevuta</b> per Rossi da Beta FC: €1,250,000',
        ], $this->latest($userId));

        $this->assertSame($consoleLanguage, Yii::$app->language, 'The application language must be restored.');
    }

    public function testValuesAreInsertedAsTheyAre(): void
    {
        Yii::$app->language = 'en-US';
        $userId = $this->user('en-US');

        // Curly braces and quotes in a name must not be read as placeholders.
        NotificationService::friendlyChallenge($userId, "O'Neil {name}");
        $this->assertSame("Friendly challenge from O'Neil {name}", $this->latest($userId)[0]);
    }

    public function testUserChosenNamesAreEscapedInTelegramHtml(): void
    {
        Yii::$app->language = 'en-US';
        $userId = $this->user('en-US');

        NotificationService::friendlyChallenge($userId, '<a href="https://x.test">FC</a> & Co');
        [$title, , $telegram] = $this->latest($userId);
        $this->assertSame('Friendly challenge from <a href="https://x.test">FC</a> & Co', $title, 'The in-app title is escaped when rendered, not here.');
        $this->assertSame('📩 <b>Friendly challenge</b> received from &lt;a href="https://x.test"&gt;FC&lt;/a&gt; &amp; Co', $telegram);

        NotificationService::preMatch($userId, '<b>Home</b>', 'Away & Co', 1, '');
        $this->assertStringEndsWith("\n&lt;b&gt;Home&lt;/b&gt; vs Away &amp; Co", $this->latest($userId)[2]);

        NotificationService::matchResult($userId, '⚽', 'A <i>2</i>', 'Type <x>', '');
        $this->assertSame("⚽ <b>Full time:</b> A &lt;i&gt;2&lt;/i&gt;\nType &lt;x&gt;", $this->latest($userId)[2]);
    }
}
