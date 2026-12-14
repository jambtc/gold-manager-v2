<?php

declare(strict_types=1);

use app\components\CupCompetitionService;
use app\components\PromotionRelegationService;
use app\components\WorldSeeder;
use app\components\seeders\FixtureSeeder;
use app\models\Competition;
use app\models\Fixture;
use app\models\Standing;
use app\models\Team;
use yii\db\Migration;
use yii\db\Query;

final class m260903_200000_three_up_three_down_rollover extends Migration
{
    public function safeUp(): void
    {
        $this->addColumn('{{%team}}', 'is_active', 'TINYINT(1) NOT NULL DEFAULT 1 AFTER `is_cpu`');
        $this->createIndex('idx-team-active-cpu', '{{%team}}', ['is_active', 'is_cpu']);

        $this->createTable('{{%division_movement_run}}', [
            'id' => $this->primaryKey(),
            'country_code' => $this->string(2)->notNull(),
            'season' => $this->integer()->notNull(),
            'status' => $this->string(20)->notNull(),
            'details_json' => $this->text(),
            'created_at' => $this->integer()->notNull(),
            'updated_at' => $this->integer()->notNull(),
        ]);
        $this->createIndex('uq-division-movement-country-season', '{{%division_movement_run}}', ['country_code', 'season'], true);

        $this->repairRolledSeasons();
        $this->rebuildUnstartedChampions();
    }

    public function safeDown(): void
    {
        $this->dropTable('{{%division_movement_run}}');
        $this->dropIndex('idx-team-active-cpu', '{{%team}}');
        $this->dropColumn('{{%team}}', 'is_active');
    }

    private function repairRolledSeasons(): void
    {
        $countries = (new Query())->select('country_code')->distinct()->from('{{%competition}}')
            ->where(['type' => Competition::TYPE_LEAGUE])->andWhere(['>', 'season', 1])->column($this->db);
        foreach ($countries as $country) {
            $competitions = Competition::find()->where([
                'type' => Competition::TYPE_LEAGUE,
                'country_code' => (string) $country,
                'group_number' => 1,
            ])->andWhere(['>', 'season', 1])->indexBy('tier')->all();
            if (count($competitions) !== 3) {
                continue;
            }
            $currentSeason = (int) reset($competitions)->season;
            if (array_filter($competitions, static fn(Competition $c): bool => (int) $c->season !== $currentSeason)) {
                continue;
            }
            $competitionIds = array_map(static fn(Competition $c): int => (int) $c->id, $competitions);
            $started = (int) Fixture::find()->where(['competition_id' => $competitionIds, 'season' => $currentSeason])
                ->andWhere(['!=', 'status', Fixture::STATUS_SCHEDULED])->count();
            if ($started > 0) {
                echo "    > {$country} S{$currentSeason}: current season already started; automatic repair skipped.\n";
                continue;
            }

            $completedSeason = $currentSeason - 1;
            $ranked = [];
            foreach ($competitions as $tier => $competition) {
                $ranked[(int) $tier] = array_map('intval', (new Query())->select('team_id')
                    ->from('{{%standing_archive}}')->where([
                        'competition_id' => (int) $competition->id,
                        'season' => $completedSeason,
                    ])->orderBy(['final_position' => SORT_ASC])->column($this->db));
            }
            try {
                $plan = PromotionRelegationService::buildPlan($ranked);
            } catch (\Throwable $e) {
                echo "    > {$country} S{$currentSeason}: incomplete archives; repair skipped ({$e->getMessage()}).\n";
                continue;
            }

            $allArchived = array_merge(...array_values($ranked));
            $currentC = array_map('intval', Standing::find()->select('team_id')
                ->where(['competition_id' => (int) $competitions[Competition::TIER_C]->id])->column());
            $freshC = array_values(array_diff($currentC, $allArchived));
            $replacementIds = array_slice($freshC, 0, PromotionRelegationService::MOVEMENT_COUNT);

            foreach ($plan['retired_c'] as $teamId) {
                $team = Team::findOne($teamId);
                if ($team === null) {
                    continue;
                }
                $userId = $team->user_id !== null ? (int) $team->user_id : null;
                $team->is_active = 0;
                $team->user_id = null;
                $team->is_cpu = 1;
                $team->save(false, ['is_active', 'user_id', 'is_cpu', 'updated_at']);

                if (count($replacementIds) < PromotionRelegationService::MOVEMENT_COUNT) {
                    $new = (new WorldSeeder())->seedCpuTeamForCompetition($competitions[Competition::TIER_C], 3_000_000);
                    if ($userId !== null) {
                        $new->user_id = $userId;
                        $new->is_cpu = 0;
                        $new->save(false, ['user_id', 'is_cpu', 'updated_at']);
                    }
                    $replacementIds[] = (int) $new->id;
                } elseif ($userId !== null) {
                    // Reuse a replacement generated by the old one-up/one-down rollover.
                    foreach ($replacementIds as $replacementId) {
                        $new = Team::findOne($replacementId);
                        if ($new !== null && $new->user_id === null) {
                            $new->user_id = $userId;
                            $new->is_cpu = 0;
                            $new->save(false, ['user_id', 'is_cpu', 'updated_at']);
                            break;
                        }
                    }
                }
            }

            while (count($replacementIds) < PromotionRelegationService::MOVEMENT_COUNT) {
                $replacementIds[] = (int) (new WorldSeeder())
                    ->seedCpuTeamForCompetition($competitions[Competition::TIER_C], 3_000_000)->id;
            }

            $n = PromotionRelegationService::MOVEMENT_COUNT;
            $desired = [
                Competition::TIER_A => array_merge(array_slice($ranked[Competition::TIER_A], 0, -$n), $plan['promoted_b']),
                Competition::TIER_B => array_merge($plan['relegated_a'], array_slice($ranked[Competition::TIER_B], $n, -$n), $plan['promoted_c']),
                Competition::TIER_C => array_merge($plan['relegated_b'], array_slice($ranked[Competition::TIER_C], $n, -$n), array_slice($replacementIds, 0, $n)),
            ];

            foreach ($competitions as $tier => $competition) {
                $kickoff = (int) Fixture::find()->where([
                    'competition_id' => (int) $competition->id,
                    'season' => $currentSeason,
                ])->min('match_date');
                Fixture::deleteAll(['competition_id' => (int) $competition->id, 'season' => $currentSeason]);
                Standing::deleteAll(['competition_id' => (int) $competition->id]);
                $teams = Team::find()->where(['id' => $desired[(int) $tier]])->indexBy('id')->all();
                $ordered = [];
                foreach ($desired[(int) $tier] as $teamId) {
                    if (isset($teams[$teamId])) {
                        $ordered[] = $teams[$teamId];
                        $standing = new Standing(['competition_id' => (int) $competition->id, 'team_id' => $teamId]);
                        $standing->save(false);
                    }
                }
                (new FixtureSeeder())->seed($ordered, $competition, $kickoff ?: null, 604800, $currentSeason);
            }

            $this->upsert('{{%division_movement_run}}', [
                'country_code' => (string) $country,
                'season' => $completedSeason,
                'status' => 'completed',
                'details_json' => json_encode($plan + ['replacement_ids' => $replacementIds, 'repair' => true]),
                'created_at' => time(),
                'updated_at' => time(),
            ], ['status' => 'completed', 'details_json' => json_encode($plan + ['replacement_ids' => $replacementIds, 'repair' => true]), 'updated_at' => time()]);
            echo "    > {$country} S{$currentSeason}: A/B/C memberships repaired with three-up/three-down.\n";
        }
    }

    private function rebuildUnstartedChampions(): void
    {
        $cups = (new Query())->select(['ct.id', 'ct.competition_id'])->from(['ct' => '{{%cup_tournament}}'])
            ->where(['ct.scope' => 'champions', 'ct.status' => 'in_progress'])->all($this->db);
        foreach ($cups as $cup) {
            $fixtureIds = array_map('intval', (new Query())->select('fixture_id')->from('{{%cup_tie}}')
                ->where(['cup_id' => (int) $cup['id']])->andWhere(['not', ['fixture_id' => null]])->column($this->db));
            if ($fixtureIds !== [] && Fixture::find()->where(['id' => $fixtureIds])
                ->andWhere(['!=', 'status', Fixture::STATUS_SCHEDULED])->exists()) {
                echo "    > Champions #{$cup['id']} already started; rebuild skipped.\n";
                continue;
            }
            $this->delete('{{%cup_tournament}}', ['id' => (int) $cup['id']]);
            if ($fixtureIds !== []) {
                Fixture::deleteAll(['id' => $fixtureIds]);
            }
            $this->delete('{{%competition}}', ['id' => (int) $cup['competition_id']]);
            echo "    > Unstarted Champions #{$cup['id']} removed for winner-only regeneration.\n";
        }
        CupCompetitionService::progressAll();
    }
}
