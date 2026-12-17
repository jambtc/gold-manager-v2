<?php

declare(strict_types=1);

namespace app\tests\Functional;

use app\components\LeagueIntegrity;
use app\models\NewsItem;
use app\models\User;
use app\tests\Support\FunctionalTester;
use Yii;

final class LeagueIntegrityCest
{
    private function account(string $role): int
    {
        $suffix = bin2hex(random_bytes(6));
        Yii::$app->db->createCommand()->insert('user', [
            'username' => 'audit-' . $suffix,
            'password_hash' => Yii::$app->security->generatePasswordHash('test-only', 4),
            'auth_key' => $suffix,
            'role' => $role, 'status' => User::STATUS_ACTIVE,
            'created_at' => time(), 'updated_at' => time(),
        ])->execute();
        return (int) Yii::$app->db->getLastInsertID();
    }

    public function guest(FunctionalTester $I): void
    {
        $I->amOnRoute('admin/standing-health');
        $I->dontSeeElement('table.table-gm');
    }

    public function manager(FunctionalTester $I): void
    {
        $I->amLoggedInAs($this->account(User::ROLE_MANAGER));
        $I->amOnRoute('admin/standing-health');
        $I->seeResponseCodeIs(403);
    }

    public function admin(FunctionalTester $I): void
    {
        $admin = $this->account(User::ROLE_ADMIN);
        $I->amLoggedInAs($admin);
        Yii::$app->db->createCommand()->insert('competition', [
            'name' => '<b>test303</b>', 'type' => 'league', 'season' => 93, 'tier' => 3,
            'group_number' => 33, 'country_code' => 'GB', 'created_at' => time(), 'updated_at' => time(),
        ])->execute();
        $I->amOnRoute('admin/standing-health');
        $I->seeResponseCodeIs(200);
        $I->see('0 / 16');
        $I->seeInSource('&lt;b&gt;test303&lt;/b&gt;');
        $I->dontSeeInSource('<b>test303</b>');
        $I->dontSeeElement('form[action*="rebuild-standing"]');
        $I->amOnRoute('admin/competitions');
        $I->seeResponseCodeIs(200);
        $I->seeElement('a[href*="standing-health"]');
        LeagueIntegrity::notifyAdmins();
        LeagueIntegrity::notifyAdmins();
        $I->assertSame(1, (int) NewsItem::find()->where(['user_id' => $admin, 'link_url' => '/admin/standing-health'])->count());
    }
}
