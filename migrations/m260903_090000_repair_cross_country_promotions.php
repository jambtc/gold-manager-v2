<?php

declare(strict_types=1);

use app\components\YouthLeagueService;
use app\models\Team;
use yii\db\Migration;
use yii\db\Query;

final class m260903_090000_repair_cross_country_promotions extends Migration
{
    public function safeUp(): void
    {
        $mismatches = (new Query())
            ->select([
                'standing_id' => 's.id',
                'team_id' => 't.id',
                'team_country' => 't.country_code',
                'source_competition_id' => 'c.id',
                'source_country' => 'c.country_code',
                'tier' => 'c.tier',
                'group_number' => 'c.group_number',
            ])
            ->from(['s' => '{{%standing}}'])
            ->innerJoin(['t' => '{{%team}}'], 't.id = s.team_id')
            ->innerJoin(['c' => '{{%competition}}'], 'c.id = s.competition_id')
            ->where(['c.type' => 'league', 't.is_cpu' => 0])
            ->andWhere('t.country_code <> c.country_code')
            ->all($this->db);

        $repairedTeamIds = [];
        foreach ($mismatches as $row) {
            $target = (new Query())
                ->from('{{%competition}}')
                ->where([
                    'type' => 'league',
                    'country_code' => (string) $row['team_country'],
                    'tier' => (int) $row['tier'],
                    'group_number' => (int) $row['group_number'],
                ])
                ->orderBy(['season' => SORT_DESC, 'id' => SORT_ASC])
                ->one($this->db);
            if (!$target) {
                echo "    > No domestic target for team #{$row['team_id']}; skipped.\n";
                continue;
            }

            $cpuStanding = (new Query())
                ->select(['standing_id' => 's.id', 'team_id' => 't.id'])
                ->from(['s' => '{{%standing}}'])
                ->innerJoin(['t' => '{{%team}}'], 't.id = s.team_id')
                ->where([
                    's.competition_id' => (int) $target['id'],
                    't.is_cpu' => 1,
                    't.user_id' => null,
                ])
                ->orderBy(['s.points' => SORT_ASC, 's.id' => SORT_ASC])
                ->one($this->db);
            if (!$cpuStanding) {
                echo "    > No CPU swap candidate for team #{$row['team_id']}; skipped.\n";
                continue;
            }

            // Target calendar may already exist because league rollovers run independently.
            $this->update('{{%fixture}}', ['home_team_id' => (int) $row['team_id']], [
                'competition_id' => (int) $target['id'],
                'home_team_id' => (int) $cpuStanding['team_id'],
                'status' => 0,
            ]);
            $this->update('{{%fixture}}', ['away_team_id' => (int) $row['team_id']], [
                'competition_id' => (int) $target['id'],
                'away_team_id' => (int) $cpuStanding['team_id'],
                'status' => 0,
            ]);

            $this->update('{{%standing}}', [
                'competition_id' => (int) $target['id'],
            ], ['id' => (int) $row['standing_id']]);
            $this->update('{{%standing}}', [
                'competition_id' => (int) $row['source_competition_id'],
            ], ['id' => (int) $cpuStanding['standing_id']]);

            // CPU fills the foreign vacancy. Human-controlled team identity never changes country.
            $this->update('{{%team}}', [
                'country_code' => (string) $row['source_country'],
            ], ['id' => (int) $cpuStanding['team_id']]);

            $repairedTeamIds[] = (int) $row['team_id'];
            $repairedTeamIds[] = (int) $cpuStanding['team_id'];
            echo "    > Team #{$row['team_id']} restored to {$row['team_country']} competition #{$target['id']}.\n";
        }

        if ($repairedTeamIds === []) {
            return;
        }

        // Drop only future youth rows made invalid by the old cross-country membership.
        $this->execute(
            "DELETE f FROM {{%fixture}} f
             INNER JOIN {{%competition}} c ON c.id = f.competition_id AND c.type = 'youth'
             INNER JOIN {{%team}} h ON h.id = f.home_team_id
             INNER JOIN {{%team}} a ON a.id = f.away_team_id
             WHERE f.status = 0
               AND (h.country_code <> c.country_code OR a.country_code <> c.country_code)"
        );
        $this->execute(
            "DELETE s FROM {{%standing}} s
             INNER JOIN {{%competition}} c ON c.id = s.competition_id AND c.type = 'youth'
             INNER JOIN {{%team}} t ON t.id = s.team_id
             WHERE t.country_code <> c.country_code"
        );

        $service = new YouthLeagueService();
        foreach (array_unique($repairedTeamIds) as $teamId) {
            $team = Team::findOne($teamId);
            if ($team !== null) {
                $service->ensureForTeam($team);
            }
        }
    }

    public function safeDown(): bool
    {
        echo "m260903_090000_repair_cross_country_promotions cannot be reverted safely.\n";
        return false;
    }
}
