<?php

declare(strict_types=1);

namespace app\tests\Functional;

use app\models\Competition;
use app\models\Fixture;
use app\models\Standing;
use app\models\Team;
use app\models\User;
use app\tests\Support\FunctionalTester;
use Yii;
use yii\helpers\Url;

/**
 * Issue #71: /public/replay redirected silently to the home when the Serie A
 * leader had no finished match yet (season start). Both guests and logged-in
 * managers landed there with no explanation. Sergio chose option 1: a flash
 * message on the redirect, same destination as today.
 */
final class PublicReplayNoFixtureFlashCest
{
    private ?User $_user = null;
    private ?Team $_team = null;
    private ?Competition $_emptyCompetition = null;
    private ?Competition $_matchCompetition = null;
    private ?Team $_homeTeam = null;
    private ?Team $_awayTeam = null;
    private ?Standing $_standing = null;
    private ?Fixture $_fixture = null;

    public function _before(FunctionalTester $I): void
    {
        // Season 9999 always outranks the real Serie A competition (orderBy season DESC, id DESC),
        // so the helper resolves to this empty one first without touching any live data.
        $this->_emptyCompetition = new Competition([
            'name' => 'PublicReplayFlash-' . bin2hex(random_bytes(4)),
            'type' => Competition::TYPE_LEAGUE,
            'season' => 9999,
            'tier' => Competition::TIER_A,
            'group_number' => 1,
            'country_code' => 'IT',
        ]);
        $I->assertTrue($this->_emptyCompetition->save(false));
    }

    public function _after(): void
    {
        // Deleted first so a failed assertion earlier in a test never leaves a stray
        // season=9999 fixture/competition behind for other replay tests to trip over.
        $this->_fixture?->delete();
        $this->_standing?->delete();
        $this->_awayTeam?->delete();
        $this->_homeTeam?->delete();
        $this->_matchCompetition?->delete();
        $this->_emptyCompetition?->delete();
        if ($this->_team !== null && !$this->_team->isNewRecord) {
            $this->_team->delete();
        }
        $this->_user?->delete();
    }

    public function guestSeesTheFlashAndLandsOnTheSameRedirectAsToday(FunctionalTester $I): void
    {
        $I->amOnRoute('public/replay');
        $I->seeResponseCodeIsSuccessful();
        $I->seeCurrentUrlEquals(Url::to(['/site/index']));
        $I->seeInSource(Yii::t('app', 'Replay unavailable: the league leader has no finished matches yet.'));
    }

    public function authenticatedManagerSeesTheFlashAndLandsOnTheSameRedirectAsToday(FunctionalTester $I): void
    {
        $this->_user = new User([
            'username' => 'replayflash_test_' . bin2hex(random_bytes(4)),
            'password_hash' => Yii::$app->security->generatePasswordHash(bin2hex(random_bytes(16))),
            'auth_key' => Yii::$app->security->generateRandomString(),
            'role' => User::ROLE_MANAGER,
            'status' => User::STATUS_ACTIVE,
            'welcome_seen_at' => time(),
            'created_at' => time(),
            'updated_at' => time(),
        ]);
        $I->assertTrue($this->_user->save(false));
        $this->_team = new Team([
            'name' => 'ReplayFlash Functional ' . bin2hex(random_bytes(4)),
            'user_id' => (int) $this->_user->id,
            'is_cpu' => 0,
            'is_active' => 1,
            'budget' => 1000000,
            'country_code' => 'IT',
        ]);
        $I->assertTrue($this->_team->save(false));
        $I->amLoggedInAs($this->_user);

        $I->amOnRoute('public/replay');
        $I->seeResponseCodeIsSuccessful();
        $I->seeCurrentUrlEquals(Url::to(['/site/index']));
        $I->seeInSource(Yii::t('app', 'Replay unavailable: the league leader has no finished matches yet.'));
    }

    public function aFinishedLeaderMatchRendersTheReplayWithoutAnyFlash(FunctionalTester $I): void
    {
        $this->_emptyCompetition->delete();
        $this->_emptyCompetition = null;

        $this->_matchCompetition = new Competition([
            'name' => 'PublicReplayFlash-withmatch-' . bin2hex(random_bytes(4)),
            'type' => Competition::TYPE_LEAGUE,
            'season' => 9999,
            'tier' => Competition::TIER_A,
            'group_number' => 1,
            'country_code' => 'IT',
        ]);
        $I->assertTrue($this->_matchCompetition->save(false));

        $this->_homeTeam = new Team(['name' => 'ReplayFlash Home ' . bin2hex(random_bytes(4)), 'is_cpu' => 1, 'budget' => 1000000, 'country_code' => 'IT']);
        $I->assertTrue($this->_homeTeam->save(false));
        $this->_awayTeam = new Team(['name' => 'ReplayFlash Away ' . bin2hex(random_bytes(4)), 'is_cpu' => 1, 'budget' => 1000000, 'country_code' => 'IT']);
        $I->assertTrue($this->_awayTeam->save(false));

        $this->_standing = new Standing(['competition_id' => (int) $this->_matchCompetition->id, 'team_id' => (int) $this->_homeTeam->id, 'points' => 10]);
        $I->assertTrue($this->_standing->save(false));

        $this->_fixture = new Fixture([
            'competition_id' => (int) $this->_matchCompetition->id,
            'home_team_id' => (int) $this->_homeTeam->id,
            'away_team_id' => (int) $this->_awayTeam->id,
            'home_score' => 2,
            'away_score' => 0,
            'status' => Fixture::STATUS_FINISHED,
            'language' => 'en-US',
            'match_date' => 1_800_000_000,
        ]);
        $I->assertTrue($this->_fixture->save(false));

        $I->amOnRoute('public/replay');
        $I->seeResponseCodeIsSuccessful();
        $I->dontSeeInSource(Yii::t('app', 'Replay unavailable: the league leader has no finished matches yet.'));
    }
}
