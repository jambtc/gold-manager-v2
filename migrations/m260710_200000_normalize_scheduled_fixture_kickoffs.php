<?php

declare(strict_types=1);

use app\components\FixtureScheduleHelper;
use app\models\Fixture;
use app\models\FriendlyChallenge;
use yii\db\Migration;

final class m260710_200000_normalize_scheduled_fixture_kickoffs extends Migration
{
    public function safeUp(): void
    {
        $rows = $this->db->createCommand(
            "SELECT f.id, f.match_date, c.type
             FROM {{%fixture}} f
             INNER JOIN {{%competition}} c ON c.id = f.competition_id
             WHERE f.status = :scheduled
               AND c.type IN ('league', 'friendly', 'youth')",
            [':scheduled' => Fixture::STATUS_SCHEDULED]
        )->queryAll();

        $now = time();
        $friendlyFixtureTimes = [];
        $counts = ['league' => 0, 'friendly' => 0, 'youth' => 0];

        foreach ($rows as $row) {
            $fixtureId = (int) $row['id'];
            $type = (string) $row['type'];
            $current = (int) $row['match_date'];
            $target = FixtureScheduleHelper::normalizeForCompetitionType($current, $type);

            if ($type === 'friendly') {
                $friendlyFixtureTimes[$fixtureId] = $target;
            }
            if ($target === $current) {
                continue;
            }

            $this->db->createCommand()->update('{{%fixture}}', [
                'match_date' => $target,
                'updated_at' => $now,
            ], ['id' => $fixtureId])->execute();
            $counts[$type]++;
        }

        $challengeRows = $this->db->createCommand(
            "SELECT id, fixture_id, proposed_at
             FROM {{%friendly_challenge}}
             WHERE status IN (:pending, :accepted)",
            [
                ':pending' => FriendlyChallenge::STATUS_PENDING,
                ':accepted' => FriendlyChallenge::STATUS_ACCEPTED,
            ]
        )->queryAll();

        $challengeCount = 0;
        foreach ($challengeRows as $row) {
            $fixtureId = $row['fixture_id'] !== null ? (int) $row['fixture_id'] : null;
            if ($fixtureId !== null && !isset($friendlyFixtureTimes[$fixtureId])) {
                continue;
            }

            $target = $fixtureId !== null
                ? $friendlyFixtureTimes[$fixtureId]
                : FixtureScheduleHelper::normalizeKickoff((int) $row['proposed_at'], false);

            if ($target === (int) $row['proposed_at']) {
                continue;
            }

            $this->db->createCommand()->update(
                '{{%friendly_challenge}}',
                ['proposed_at' => $target],
                ['id' => (int) $row['id']]
            )->execute();
            $challengeCount++;
        }

        echo sprintf(
            "    > Kickoffs normalized (Europe/Rome): league 15:00=%d, friendly 15:00=%d, youth 14:00=%d, challenges=%d.\n",
            $counts['league'],
            $counts['friendly'],
            $counts['youth'],
            $challengeCount
        );
    }

    public function safeDown(): bool
    {
        echo "m260710_200000_normalize_scheduled_fixture_kickoffs cannot restore previous kickoff timestamps.\n";
        return false;
    }
}
