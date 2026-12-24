<?php

declare(strict_types=1);

namespace app\tests\Functional;

use app\models\Team;
use app\models\User;
use app\tests\Support\FunctionalTester;
use Yii;

/**
 * SIP-0308: email, language and timezone share one "Preferences" form with a
 * single Save button. An invalid/duplicate email must block the whole
 * submission (no partial apply of a valid language/timezone change), and a
 * manager with no email yet must still be able to change language/timezone
 * without being forced to set one.
 */
final class SettingsPreferencesCest
{
    private const PREFS_FORM = '//form[.//input[@name="_action" and @value="preferences"]]';

    private int $_userId = 0;
    private int $_teamId = 0;

    public function _before(FunctionalTester $I): void
    {
        $suffix = bin2hex(random_bytes(6));
        Yii::$app->db->createCommand()->insert('{{%user}}', [
            'username' => 'settings-prefs-' . $suffix,
            'password_hash' => Yii::$app->security->generatePasswordHash('test-only', 4),
            'auth_key' => 'test-only-' . $suffix,
            'role' => User::ROLE_MANAGER, 'status' => User::STATUS_ACTIVE,
            'created_at' => time(), 'updated_at' => time(),
        ])->execute();
        $this->_userId = (int) Yii::$app->db->getLastInsertID();

        $team = new Team([
            'name' => 'Settings Prefs ' . $suffix,
            'user_id' => $this->_userId,
            'is_cpu' => 0,
            'budget' => 1000000,
            'country_code' => 'IT',
        ]);
        $I->assertTrue($team->save(false));
        $this->_teamId = (int) $team->id;
    }

    public function _after(FunctionalTester $I): void
    {
        Team::deleteAll(['id' => $this->_teamId]);
        User::deleteAll(['id' => $this->_userId]);
    }

    public function managerWithClubCanSaveEmail(FunctionalTester $I): void
    {
        $email = 'manager-' . bin2hex(random_bytes(4)) . '@example.test';
        $teamName = (string) Team::findOne($this->_teamId)->name;

        $I->amLoggedInAs($this->_userId);
        $I->amOnRoute('user/settings');
        $I->submitForm(self::PREFS_FORM, ['email' => $email]);

        $I->assertSame($email, (string) User::findOne($this->_userId)->email);
        $I->assertSame($teamName, (string) Team::findOne($this->_teamId)->name);
    }

    public function savingOnlyLanguageDoesNotRequireAnEmail(FunctionalTester $I): void
    {
        $I->amLoggedInAs($this->_userId);
        $I->amOnRoute('user/settings');
        $I->submitForm(self::PREFS_FORM, ['language' => 'en-US']);

        $user = User::findOne($this->_userId);
        $I->assertSame('en-US', (string) $user->language);
        $I->assertNull($user->email);
    }

    public function savingOnlyTimezoneDoesNotTouchEmailOrLanguage(FunctionalTester $I): void
    {
        $I->amLoggedInAs($this->_userId);
        $I->amOnRoute('user/settings');
        $I->submitForm(self::PREFS_FORM, ['timezone' => 'America/New_York']);

        $user = User::findOne($this->_userId);
        $I->assertSame('America/New_York', (string) $user->timezone);
        $I->assertNull($user->email);
    }

    public function allThreeFieldsSaveTogetherInOneSubmit(FunctionalTester $I): void
    {
        $email = 'manager-' . bin2hex(random_bytes(4)) . '@example.test';

        $I->amLoggedInAs($this->_userId);
        $I->amOnRoute('user/settings');
        $I->submitForm(self::PREFS_FORM, [
            'email' => $email,
            'language' => 'en-US',
            'timezone' => 'America/New_York',
        ]);

        $user = User::findOne($this->_userId);
        $I->assertSame($email, (string) $user->email);
        $I->assertSame('en-US', (string) $user->language);
        $I->assertSame('America/New_York', (string) $user->timezone);
    }

    public function invalidEmailBlocksTheLanguageChangeInTheSameSubmit(FunctionalTester $I): void
    {
        $I->amLoggedInAs($this->_userId);
        $I->amOnRoute('user/settings');
        $I->submitForm(self::PREFS_FORM, [
            'email' => 'not-an-email',
            'language' => 'en-US',
        ]);

        $user = User::findOne($this->_userId);
        $I->assertNull($user->email);
        $I->assertSame('it-IT', (string) ($user->language ?? 'it-IT'));
    }

    public function emailAlreadyInUseBlocksTheTimezoneChangeInTheSameSubmit(FunctionalTester $I): void
    {
        $suffix = bin2hex(random_bytes(6));
        $otherEmail = 'taken-' . $suffix . '@example.test';
        Yii::$app->db->createCommand()->insert('{{%user}}', [
            'username' => 'settings-prefs-other-' . $suffix,
            'email' => $otherEmail,
            'password_hash' => Yii::$app->security->generatePasswordHash('test-only', 4),
            'auth_key' => 'test-only-other-' . $suffix,
            'role' => User::ROLE_MANAGER, 'status' => User::STATUS_ACTIVE,
            'created_at' => time(), 'updated_at' => time(),
        ])->execute();
        $otherUserId = (int) Yii::$app->db->getLastInsertID();

        try {
            $I->amLoggedInAs($this->_userId);
            $I->amOnRoute('user/settings');
            $I->submitForm(self::PREFS_FORM, [
                'email' => $otherEmail,
                'timezone' => 'America/New_York',
            ]);

            $user = User::findOne($this->_userId);
            $I->assertNull($user->email);
            $I->assertSame(\app\components\UserTimezoneService::DEFAULT_TIMEZONE, (string) ($user->timezone ?? \app\components\UserTimezoneService::DEFAULT_TIMEZONE));
        } finally {
            User::deleteAll(['id' => $otherUserId]);
        }
    }

    public function twoManagersWithoutAnEmailCanBothSavePreferences(FunctionalTester $I): void
    {
        // email has a UNIQUE index; coercing a never-set NULL into '' on every save
        // would make the second manager without an email collide on that index.
        $suffix = bin2hex(random_bytes(6));
        Yii::$app->db->createCommand()->insert('{{%user}}', [
            'username' => 'settings-prefs-nomail-' . $suffix,
            'password_hash' => Yii::$app->security->generatePasswordHash('test-only', 4),
            'auth_key' => 'test-only-nomail-' . $suffix,
            'role' => User::ROLE_MANAGER, 'status' => User::STATUS_ACTIVE,
            'created_at' => time(), 'updated_at' => time(),
        ])->execute();
        $otherUserId = (int) Yii::$app->db->getLastInsertID();

        try {
            $I->amLoggedInAs($this->_userId);
            $I->amOnRoute('user/settings');
            $I->submitForm(self::PREFS_FORM, ['language' => 'en-US']);
            $I->assertNull(User::findOne($this->_userId)->email);

            $I->amLoggedInAs($otherUserId);
            $I->amOnRoute('user/settings');
            $I->submitForm(self::PREFS_FORM, ['language' => 'en-US']);
            $I->assertNull(User::findOne($otherUserId)->email);
        } finally {
            User::deleteAll(['id' => $otherUserId]);
        }
    }

    public function clubFormStillSavesTheClub(FunctionalTester $I): void
    {
        $newName = 'Renamed Club ' . bin2hex(random_bytes(4));

        $I->amLoggedInAs($this->_userId);
        $I->amOnRoute('user/settings');
        $I->submitForm('//form[.//input[@name="team_name"]]', ['team_name' => $newName]);

        $I->assertSame($newName, (string) Team::findOne($this->_teamId)->name);
        $I->assertNull(User::findOne($this->_userId)->email);
    }
}
