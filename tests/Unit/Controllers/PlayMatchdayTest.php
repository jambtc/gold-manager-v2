<?php

declare(strict_types=1);

namespace app\tests\Unit\Controllers;

use app\commands\GameController;
use app\models\Fixture;
use app\models\Standing;
use Yii;

/**
 * SIP-0251: game/play-matchday avanza il campionato giornata per giornata (dev/test).
 * Verificata la modalità 'zero' (deterministica): selezione giornata, count e classifica.
 */
final class PlayMatchdayTest extends \Codeception\Test\Unit
{
    private const COMP_ID = 995021;
    private const HOME_ID = 995021;
    private const AWAY_ID = 995022;

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        $db  = Yii::$app->db;

        foreach ([[self::HOME_ID, '_pm_home_'], [self::AWAY_ID, '_pm_away_']] as [$id, $name]) {
            $db->createCommand()->insert('{{%team}}', [
                'id' => $id, 'name' => $name, 'is_cpu' => 1,
                'budget' => 0, 'created_at' => $now, 'updated_at' => $now,
            ])->execute();
        }
        $db->createCommand()->insert('{{%competition}}', [
            'id' => self::COMP_ID, 'name' => '_pm_league_', 'type' => 'league',
            'season' => 1, 'country_code' => 'IT', 'tier' => 3, 'group_number' => 1,
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        foreach ([self::HOME_ID, self::AWAY_ID] as $tid) {
            $db->createCommand()->insert('{{%standing}}', [
                'competition_id' => self::COMP_ID, 'team_id' => $tid,
                'points' => 0, 'played' => 0, 'won' => 0, 'drawn' => 0, 'lost' => 0,
                'goals_for' => 0, 'goals_against' => 0, 'clean_sheets' => 0,
                'created_at' => $now, 'updated_at' => $now,
            ])->execute();
        }
        $day = 86400;
        // Giornata 1 (giorno +1) e giornata 2 (giorno +2).
        $this->insertFixture(self::HOME_ID, self::AWAY_ID, $now + $day);
        $this->insertFixture(self::AWAY_ID, self::HOME_ID, $now + 2 * $day);
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    public function testZeroModePlaysOneMatchdayThenTheRest(): void
    {
        $controller = new GameController('game', Yii::$app);

        // Una sola giornata: solo la fixture del primo giorno chiude 0-0.
        $controller->actionPlayMatchday(1, 'zero', self::COMP_ID);

        $finished = Fixture::find()
            ->where(['competition_id' => self::COMP_ID, 'status' => Fixture::STATUS_FINISHED])
            ->count();
        $this->assertSame(1, (int) $finished, 'Una giornata → una sola fixture finita.');

        $home = Standing::findOne(['competition_id' => self::COMP_ID, 'team_id' => self::HOME_ID]);
        $this->assertSame(1, (int) $home->played);
        $this->assertSame(1, (int) $home->drawn);
        $this->assertSame(1, (int) $home->points);
        $this->assertSame(1, (int) $home->clean_sheets);

        // Fino a fine stagione: chiude anche la seconda giornata.
        $controller->actionPlayMatchday(0, 'zero', self::COMP_ID);

        $scheduled = Fixture::find()
            ->where(['competition_id' => self::COMP_ID, 'status' => Fixture::STATUS_SCHEDULED])
            ->count();
        $this->assertSame(0, (int) $scheduled, 'Nessuna fixture programmata residua.');

        $home = Standing::findOne(['competition_id' => self::COMP_ID, 'team_id' => self::HOME_ID]);
        $this->assertSame(2, (int) $home->played);
        $this->assertSame(2, (int) $home->points);
    }

    public function testInvalidModeIsRejected(): void
    {
        $controller = new GameController('game', Yii::$app);
        $exit = $controller->actionPlayMatchday(1, 'bogus', self::COMP_ID);
        $this->assertSame(\yii\console\ExitCode::USAGE, $exit);
    }

    public function testOldSeasonScheduledFixtureIsIgnored(): void
    {
        $this->insertFixture(self::HOME_ID, self::AWAY_ID, time() + 60, 0);

        $fixtures = \app\components\MatchdayRunner::nextMatchdayFixtures(self::COMP_ID);

        $this->assertNotEmpty($fixtures);
        foreach ($fixtures as $fixture) {
            $this->assertSame(1, (int) $fixture->season);
        }
    }

    private function insertFixture(int $home, int $away, int $matchDate, int $season = 1): void
    {
        Yii::$app->db->createCommand()->insert('{{%fixture}}', [
            'competition_id' => self::COMP_ID,
            'home_team_id' => $home,
            'away_team_id' => $away,
            'match_date' => $matchDate,
            'status' => Fixture::STATUS_SCHEDULED,
            'season' => $season,
            'language' => 'it-IT',
            'created_at' => time(),
            'updated_at' => time(),
        ])->execute();
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%fixture}}', ['competition_id' => self::COMP_ID])->execute();
        $db->createCommand()->delete('{{%standing}}', ['competition_id' => self::COMP_ID])->execute();
        $db->createCommand()->delete('{{%competition}}', ['id' => self::COMP_ID])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => [self::HOME_ID, self::AWAY_ID]])->execute();
    }
}
