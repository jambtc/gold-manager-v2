<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\DigestBuilder;
use app\models\Competition;
use app\models\Fixture;
use app\models\Team;
use Codeception\Test\Unit;
use Yii;
use yii\db\Transaction;

/**
 * Issue #76: the digest's "next match" (News + Telegram) must agree with
 * SeasonStatusService::forTeam()'s next_fixture (shown on the Dashboard), which
 * only looks at league/cup/playoff competitions. A Youth (Primavera) fixture
 * reuses the senior team's id and can be scheduled earlier the same day, so a
 * plain "earliest scheduled fixture" query (no competition-type filter) used to
 * pick it over the real next senior match.
 */
final class DigestBuilderNextMatchTest extends Unit
{
    private ?Transaction $_transaction = null;
    private int $_teamId;
    private int $_opponentId;

    protected function _before(): void
    {
        $this->_transaction = Yii::$app->db->beginTransaction();
        $db = Yii::$app->db;
        $t = time();

        $db->createCommand()->insert('{{%team}}', [
            'name' => 'DigestNextMatch-' . bin2hex(random_bytes(6)), 'is_cpu' => 1, 'is_active' => 0,
            'budget' => 0, 'created_at' => $t, 'updated_at' => $t,
        ])->execute();
        $this->_teamId = (int) $db->getLastInsertID();

        $db->createCommand()->insert('{{%team}}', [
            'name' => 'DigestNextMatchOpponent-' . bin2hex(random_bytes(6)), 'is_cpu' => 1, 'is_active' => 0,
            'budget' => 0, 'created_at' => $t, 'updated_at' => $t,
        ])->execute();
        $this->_opponentId = (int) $db->getLastInsertID();
    }

    protected function _after(): void
    {
        $this->_transaction?->rollBack();
    }

    private function competition(string $type): int
    {
        $competition = new Competition(['name' => 'DigestNextMatch ' . $type, 'season' => 1, 'type' => $type]);
        $this->assertTrue($competition->save(false));

        return (int) $competition->id;
    }

    private function fixture(int $competitionId, int $matchDate): void
    {
        $fixture = new Fixture([
            'competition_id' => $competitionId, 'home_team_id' => $this->_teamId, 'away_team_id' => $this->_opponentId,
            'match_date' => $matchDate, 'status' => Fixture::STATUS_SCHEDULED,
        ]);
        $this->assertTrue($fixture->save(false));
    }

    public function testNextMatchSkipsAnEarlierYouthFixtureForTheLaterLeagueOne(): void
    {
        // Primavera match one hour from now: earlier, but the wrong competition type.
        $this->fixture($this->competition(Competition::TYPE_YOUTH), time() + 3600);
        // League match two hours from now: later, but the one that must win.
        $leagueMatchDate = time() + 7200;
        $this->fixture($this->competition(Competition::TYPE_LEAGUE), $leagueMatchDate);

        $team = Team::findOne($this->_teamId);
        $digest = DigestBuilder::build($team);
        $body = json_decode($digest->body, true);

        $this->assertNotNull($body['nextFixture']);
        $this->assertSame($leagueMatchDate, $body['nextFixture']['matchDate']);
    }

    public function testNextMatchStillPicksTheOnlyFixtureWhenItIsLeague(): void
    {
        $leagueMatchDate = time() + 3600;
        $this->fixture($this->competition(Competition::TYPE_LEAGUE), $leagueMatchDate);

        $team = Team::findOne($this->_teamId);
        $digest = DigestBuilder::build($team);
        $body = json_decode($digest->body, true);

        $this->assertSame($leagueMatchDate, $body['nextFixture']['matchDate']);
    }

    public function testNextMatchIsNullWhenOnlyAYouthFixtureIsScheduled(): void
    {
        $this->fixture($this->competition(Competition::TYPE_YOUTH), time() + 3600);

        $team = Team::findOne($this->_teamId);
        $digest = DigestBuilder::build($team);
        $body = json_decode($digest->body, true);

        $this->assertNull($body['nextFixture']);
    }
}
