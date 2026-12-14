<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\LeagueCalendarRepairService;
use app\models\Fixture;
use Yii;

/**
 * rebuildUnstarted: ricostruisce un doppio girone pulito da un calendario malformato (con
 * doppioni/self-match), e rifiuta se la stagione è già iniziata.
 */
final class LeagueCalendarRebuildTest extends \Codeception\Test\Unit
{
    private const COMP_ID = 995081;
    private const SEASON = 3;
    private const TEAM_BASE = 9950810;

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        $db = Yii::$app->db;

        $db->createCommand()->insert('{{%competition}}', [
            'id' => self::COMP_ID, 'name' => '_cal_rebuild_', 'type' => 'league',
            'tier' => 2, 'group_number' => 1, 'season' => self::SEASON,
            'country_code' => 'IT', 'created_at' => $now, 'updated_at' => $now,
        ])->execute();

        for ($i = 1; $i <= 4; $i++) {
            $teamId = self::TEAM_BASE + $i;
            $db->createCommand()->insert('{{%team}}', [
                'id' => $teamId, 'name' => "_cal_t{$i}", 'is_cpu' => 1, 'budget' => 0,
                'created_at' => $now, 'updated_at' => $now,
            ])->execute();
            $db->createCommand()->insert('{{%standing}}', [
                'competition_id' => self::COMP_ID, 'team_id' => $teamId,
                'points' => 0, 'played' => 0, 'won' => 0, 'drawn' => 0, 'lost' => 0,
                'goals_for' => 0, 'goals_against' => 0, 'clean_sheets' => 0,
                'created_at' => $now, 'updated_at' => $now,
            ])->execute();
        }
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    public function testRebuildsCleanDoubleRoundRobin(): void
    {
        // Calendario malformato: pochi match, uno contro sé stessa, tutti programmati.
        $this->insertFixture(self::TEAM_BASE + 1, self::TEAM_BASE + 1, time() + 86400); // self-match
        $this->insertFixture(self::TEAM_BASE + 2, self::TEAM_BASE + 3, time() + 2 * 86400);

        $result = LeagueCalendarRepairService::rebuildUnstarted(self::COMP_ID);

        $this->assertTrue($result['rebuilt']);
        $this->assertSame(12, $result['total'], '4 squadre → doppio girone = 12 partite.');

        $self = (int) Fixture::find()
            ->where(['competition_id' => self::COMP_ID, 'season' => self::SEASON])
            ->andWhere('home_team_id = away_team_id')->count();
        $this->assertSame(0, $self, 'Nessuna squadra contro sé stessa.');

        $rounds = (int) Fixture::find()
            ->select('match_date')->distinct()
            ->where(['competition_id' => self::COMP_ID, 'season' => self::SEASON])->count();
        $this->assertSame(6, $rounds, '4 squadre → 6 giornate.');

        // La stagione è stampata sulle nuove fixture.
        $seasons = Fixture::find()->select('season')->distinct()
            ->where(['competition_id' => self::COMP_ID])->column();
        $this->assertSame([self::SEASON], array_map('intval', $seasons));
    }

    public function testRefusesWhenSeasonAlreadyStarted(): void
    {
        $this->insertFixture(self::TEAM_BASE + 1, self::TEAM_BASE + 2, time() - 86400, Fixture::STATUS_FINISHED);

        $this->expectException(\DomainException::class);
        LeagueCalendarRepairService::rebuildUnstarted(self::COMP_ID);
    }

    private function insertFixture(int $home, int $away, int $matchDate, int $status = Fixture::STATUS_SCHEDULED): void
    {
        Yii::$app->db->createCommand()->insert('{{%fixture}}', [
            'competition_id' => self::COMP_ID, 'home_team_id' => $home, 'away_team_id' => $away,
            'match_date' => $matchDate, 'status' => $status, 'season' => self::SEASON,
            'language' => 'it-IT', 'created_at' => time(), 'updated_at' => time(),
        ])->execute();
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%fixture}}', ['competition_id' => self::COMP_ID])->execute();
        $db->createCommand()->delete('{{%standing}}', ['competition_id' => self::COMP_ID])->execute();
        $db->createCommand()->delete('{{%competition}}', ['id' => self::COMP_ID])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => range(self::TEAM_BASE + 1, self::TEAM_BASE + 4)])->execute();
    }
}
