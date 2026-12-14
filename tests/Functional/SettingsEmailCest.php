<?php

declare(strict_types=1);

namespace app\tests\Functional;

use app\models\Team;
use app\models\User;
use app\tests\Support\FunctionalTester;
use Yii;

/**
 * Settings: a manager with a club can add or change the email (it used to be
 * swallowed by the club form handler and never saved).
 */
final class SettingsEmailCest
{
    private const EMAIL_FORM = '//form[.//input[@name="_action" and @value="email"]]';

    private int $_userId = 0;
    private int $_teamId = 0;

    public function _before(FunctionalTester $I): void
    {
        $suffix = bin2hex(random_bytes(6));
        Yii::$app->db->createCommand()->insert('{{%user}}', [
            'username' => 'settings-email-' . $suffix,
            'password_hash' => Yii::$app->security->generatePasswordHash('test-only', 4),
            'auth_key' => 'test-only-' . $suffix,
            'role' => User::ROLE_MANAGER, 'status' => User::STATUS_ACTIVE,
            'created_at' => time(), 'updated_at' => time(),
        ])->execute();
        $this->_userId = (int) Yii::$app->db->getLastInsertID();

        $team = new Team([
            'name' => 'Settings Email ' . $suffix,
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
        $I->submitForm(self::EMAIL_FORM, ['email' => $email]);

        $I->assertSame($email, (string) User::findOne($this->_userId)->email);
        $I->assertSame($teamName, (string) Team::findOne($this->_teamId)->name);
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
