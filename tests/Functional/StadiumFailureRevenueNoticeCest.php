<?php

declare(strict_types=1);

namespace app\tests\Functional;

use app\models\Stadium;
use app\models\Team;
use app\models\TeamTransaction;
use app\models\User;
use app\tests\Support\FunctionalTester;
use Yii;

/**
 * Issue #77: a stadium with an active failure must say so next to every revenue
 * estimate (ticket-price preview and the 100%/70%/40% scenario table), otherwise
 * the shown number silently differs from the naive capacity x price x factor math.
 */
final class StadiumFailureRevenueNoticeCest
{
    private ?User $_user = null;
    private ?Team $_team = null;
    private ?Stadium $_stadium = null;

    public function _before(FunctionalTester $I): void
    {
        $this->_user = new User([
            'username' => 'failnotice_test_' . bin2hex(random_bytes(4)),
            'password_hash' => Yii::$app->security->generatePasswordHash(bin2hex(random_bytes(16))),
            'auth_key' => Yii::$app->security->generateRandomString(),
            'role' => User::ROLE_MANAGER,
            'status' => User::STATUS_ACTIVE,
            'created_at' => time(),
            'updated_at' => time(),
        ]);
        $I->assertTrue($this->_user->save(false));

        $this->_team = new Team([
            'name' => 'FailNotice Functional ' . bin2hex(random_bytes(4)),
            'user_id' => (int) $this->_user->id,
            'is_cpu' => 0,
            'is_active' => 1,
            'budget' => 1000000,
            'country_code' => 'IT',
        ]);
        $I->assertTrue($this->_team->save(false));

        $this->_stadium = new Stadium([
            'team_id' => (int) $this->_team->id,
            'name' => 'Stadio di ' . $this->_team->name,
            'capacity' => 10000,
            'level' => 1,
            'upgrade_cost' => 500000,
            'ticket_price' => 15,
            'season_revenue' => 0,
        ]);
        $I->assertTrue($this->_stadium->save(false));
        $I->amLoggedInAs($this->_user);
    }

    public function _after(): void
    {
        if ($this->_team !== null && !$this->_team->isNewRecord) {
            TeamTransaction::deleteAll(['team_id' => (int) $this->_team->id]);
            Stadium::deleteAll(['team_id' => (int) $this->_team->id]);
            $this->_team->delete();
        }
        $this->_user?->delete();
    }

    public function noticeIsHiddenWithoutAnActiveFailure(FunctionalTester $I): void
    {
        $I->amOnRoute('stadium/view');
        $I->seeResponseCodeIsSuccessful();
        $I->dontSee(Yii::t('app', 'Failure active: revenue −{percent}% until repaired', ['percent' => 25]));
        $I->seeInSource('data-revenue-multiplier="1"');
    }

    public function noticeShowsTheSamePenaltyAsTheRevenueEstimate(FunctionalTester $I): void
    {
        putenv('GM_STADIUM_FAILURE_REVENUE_PENALTY=0.25');
        $this->_stadium->failure_active = 1;
        $I->assertTrue($this->_stadium->save(false));

        $I->amOnRoute('stadium/view');
        $I->seeResponseCodeIsSuccessful();
        $I->see(Yii::t('app', 'Failure active: revenue −{percent}% until repaired', ['percent' => 25]));
        $I->seeInSource('data-revenue-multiplier="0.75"');

        putenv('GM_STADIUM_FAILURE_REVENUE_PENALTY');
    }
}
