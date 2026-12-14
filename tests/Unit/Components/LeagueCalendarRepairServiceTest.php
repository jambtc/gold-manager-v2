<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\LeagueCalendarRepairService;
use app\models\Fixture;
use Yii;

final class LeagueCalendarRepairServiceTest extends \Codeception\Test\Unit
{
    private const COMP_ID = 995251;
    private const TEAM_IDS = [995251, 995252, 995253, 995254];

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        $db = Yii::$app->db;
        foreach (self::TEAM_IDS as $teamId) {
            $db->createCommand()->insert('{{%team}}', [
                'id' => $teamId,
                'name' => '_repair_' . $teamId,
                'country_code' => 'GB',
                'is_cpu' => 1,
                'budget' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();
        }
        $db->createCommand()->insert('{{%competition}}', [
            'id' => self::COMP_ID,
            'name' => '_repair_league_',
            'type' => 'league',
            'season' => 1,
            'country_code' => 'GB',
            'tier' => 2,
            'group_number' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();
        foreach (self::TEAM_IDS as $teamId) {
            $db->createCommand()->insert('{{%standing}}', [
                'competition_id' => self::COMP_ID,
                'team_id' => $teamId,
                'points' => 0,
                'played' => 0,
                'won' => 0,
                'drawn' => 0,
                'lost' => 0,
                'goals_for' => 0,
                'goals_against' => 0,
                'clean_sheets' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();
        }

        // Calendar originally generated for teams A/B/C. D was added afterwards.
        $pairs = [
            [995251, 995252], [995252, 995253], [995253, 995251],
            [995252, 995251], [995253, 995252], [995251, 995253],
        ];
        foreach ($pairs as $round => [$homeId, $awayId]) {
            $db->createCommand()->insert('{{%fixture}}', [
                'competition_id' => self::COMP_ID,
                'home_team_id' => $homeId,
                'away_team_id' => $awayId,
                'match_date' => $now + (($round + 1) * 86400),
                'status' => Fixture::STATUS_SCHEDULED,
                'season' => 1,
                'language' => 'en-GB',
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();
        }
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    public function testAddsOnlyMissingTeamFixturesToExistingRounds(): void
    {
        $originalIds = array_map('intval', Fixture::find()
            ->select('id')
            ->where(['competition_id' => self::COMP_ID])
            ->column());

        $result = LeagueCalendarRepairService::repairUnstarted(self::COMP_ID);

        $this->assertSame(['added' => 6, 'total' => 12, 'expected' => 12], $result);
        $this->assertSame(6, (int) Fixture::find()
            ->where(['id' => $originalIds])
            ->count(), 'Existing fixture IDs must be preserved.');

        $rows = Yii::$app->db->createCommand(
            'SELECT match_date, COUNT(*) matches,
                    COUNT(DISTINCT home_team_id) + COUNT(DISTINCT away_team_id) participants
             FROM {{%fixture}}
             WHERE competition_id = :competition AND season = 1
             GROUP BY match_date',
            [':competition' => self::COMP_ID]
        )->queryAll();
        $this->assertCount(6, $rows);
        foreach ($rows as $row) {
            $this->assertSame(2, (int) $row['matches']);
            $this->assertSame(4, (int) $row['participants']);
        }

        $orderedPairs = (int) Yii::$app->db->createCommand(
            "SELECT COUNT(DISTINCT CONCAT(home_team_id, ':', away_team_id))
             FROM {{%fixture}} WHERE competition_id = :competition AND season = 1",
            [':competition' => self::COMP_ID]
        )->queryScalar();
        $this->assertSame(12, $orderedPairs);
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%fixture}}', ['competition_id' => self::COMP_ID])->execute();
        $db->createCommand()->delete('{{%standing}}', ['competition_id' => self::COMP_ID])->execute();
        $db->createCommand()->delete('{{%competition}}', ['id' => self::COMP_ID])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => self::TEAM_IDS])->execute();
    }
}
