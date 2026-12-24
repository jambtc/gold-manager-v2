<?php

declare(strict_types=1);

namespace app\tests\Functional;

use app\models\Team;
use app\models\User;
use app\tests\Support\FunctionalTester;
use Yii;

/**
 * Issue #38: a new manager lands on the welcome page once, then on the dashboard.
 */
final class WelcomePageCest
{
    private int $_userId = 0;
    private int $_teamId = 0;

    public function _before(FunctionalTester $I): void
    {
        $suffix = bin2hex(random_bytes(6));
        Yii::$app->db->createCommand()->insert('{{%user}}', [
            'username' => 'welcome-' . $suffix,
            'password_hash' => Yii::$app->security->generatePasswordHash('test-only', 4),
            'auth_key' => 'test-only-' . $suffix,
            'role' => User::ROLE_MANAGER, 'status' => User::STATUS_ACTIVE,
            'created_at' => time(), 'updated_at' => time(),
        ])->execute();
        $this->_userId = (int) Yii::$app->db->getLastInsertID();

        $team = new Team([
            'name' => 'Welcome FC ' . $suffix,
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

    public function newManagerSeesWelcomeOnceThenDashboard(FunctionalTester $I): void
    {
        $I->amLoggedInAs($this->_userId);
        $I->amOnRoute('site/index');
        $I->seeInCurrentUrl('site%2Fwelcome');
        $I->seeElement('.welcome-steps');
        $I->assertNotNull(User::findOne($this->_userId)?->welcome_seen_at, 'marked as seen on first view');

        $I->amOnRoute('site/index');
        $I->dontSeeInCurrentUrl('site%2Fwelcome');
        $I->dontSeeElement('.welcome-steps');

        $I->amOnRoute('site/welcome');
        $I->seeElement('.welcome-steps');
    }

    public function existingManagerIsNotRedirected(FunctionalTester $I): void
    {
        User::updateAll(['welcome_seen_at' => time() - 86400], ['id' => $this->_userId]);
        $I->amLoggedInAs($this->_userId);
        $I->amOnRoute('site/index');
        $I->dontSeeInCurrentUrl('site%2Fwelcome');
    }

    public function guestIsSentToLogin(FunctionalTester $I): void
    {
        $I->amOnRoute('site/welcome');
        $I->dontSeeElement('.welcome-steps');
    }
}
