<?php

declare(strict_types=1);

namespace app\tests\Functional;

use app\models\Competition;
use app\models\CupParticipant;
use app\models\CupTie;
use app\models\CupTournament;
use app\models\Fixture;
use app\models\Team;
use app\models\User;
use app\tests\Support\FunctionalTester;

final class CupViewCest
{
    private ?Team $team = null;
    private ?Team $opponent = null;
    private ?Competition $competition = null;
    private ?CupTournament $cup = null;
    private ?Fixture $fixture = null;

    public function _before(FunctionalTester $I): void
    {
        $user = User::findByUsername('admin');
        $I->assertNotNull($user, 'Admin test user must exist.');

        $this->team = new Team([
            'name' => 'Cup Functional ' . bin2hex(random_bytes(4)),
            'user_id' => (int) $user->id,
            'is_cpu' => 0,
            'budget' => 1000000,
            'country_code' => 'IT',
        ]);
        $I->assertTrue($this->team->save(false), 'Temporary test team must be created.');

        $this->opponent = new Team([
            'name' => 'Cup Opponent ' . bin2hex(random_bytes(4)),
            'is_cpu' => 1,
            'budget' => 1000000,
            'country_code' => 'IT',
        ]);
        $I->assertTrue($this->opponent->save(false), 'Temporary opponent must be created.');

        $this->competition = new Competition([
            'name' => 'Cup Functional Competition ' . bin2hex(random_bytes(4)),
            'type' => Competition::TYPE_CUP,
            'season' => 9998,
            'tier' => Competition::TIER_A,
            'group_number' => 1,
            'country_code' => 'IT',
        ]);
        $I->assertTrue($this->competition->save(false), 'Temporary cup competition must be created.');

        $this->cup = new CupTournament([
            'competition_id' => (int) $this->competition->id,
            'scope' => CupTournament::SCOPE_NATIONAL,
            'country_code' => 'IT',
            'season' => 9998,
            'status' => CupTournament::STATUS_IN_PROGRESS,
            'current_round' => 1,
            'total_rounds' => 1,
        ]);
        $I->assertTrue($this->cup->save(false), 'Temporary cup tournament must be created.');

        foreach ([$this->team, $this->opponent] as $seed => $team) {
            $participant = new CupParticipant([
                'cup_id' => (int) $this->cup->id,
                'team_id' => (int) $team->id,
                'qualification_rank' => $seed + 1,
                'seed' => $seed + 1,
                'created_at' => time(),
            ]);
            $I->assertTrue($participant->save(false), 'Temporary participant must be created.');
        }

        $this->fixture = new Fixture([
            'competition_id' => (int) $this->competition->id,
            'home_team_id' => (int) $this->team->id,
            'away_team_id' => (int) $this->opponent->id,
            'match_date' => time() + 86400,
            'status' => Fixture::STATUS_SCHEDULED,
            'language' => 'en-US',
        ]);
        $I->assertTrue($this->fixture->save(false), 'Temporary cup fixture must be created.');

        $tie = new CupTie([
            'cup_id' => (int) $this->cup->id,
            'round_no' => 1,
            'tie_order' => 1,
            'home_team_id' => (int) $this->team->id,
            'away_team_id' => (int) $this->opponent->id,
            'fixture_id' => (int) $this->fixture->id,
            'status' => CupTie::STATUS_SCHEDULED,
        ]);
        $I->assertTrue($tie->save(false), 'Temporary cup tie must be created.');

        $I->amLoggedInAs($user);
    }

    public function _after(): void
    {
        if ($this->cup !== null) {
            CupTie::deleteAll(['cup_id' => (int) $this->cup->id]);
            CupParticipant::deleteAll(['cup_id' => (int) $this->cup->id]);
            $this->cup->delete();
        }
        $this->fixture?->delete();
        $this->competition?->delete();
        $this->opponent?->delete();
        $this->team?->delete();
    }

    public function calendarIsDefaultAndBracketIsSelectable(FunctionalTester $I): void
    {
        $I->amOnRoute('cup/national');
        $I->seeResponseCodeIsSuccessful();
        $I->see('Calendar', '.btn-gold');
        $I->see('Bracket');
        $I->seeElement('.cup-calendar-table');
        $I->see($this->team->name, '.cup-calendar-table');
        $I->see($this->opponent->name, '.cup-calendar-table');

        $I->click('Bracket');
        $I->seeInCurrentUrl('mode=bracket');
        $I->see('Bracket', '.btn-gold');
        $I->seeElement('.cup-bracket-scroll');

        $I->amOnRoute('cup/champions');
        $I->seeResponseCodeIsSuccessful();
        $I->see('Calendar', '.btn-gold');
    }
}
