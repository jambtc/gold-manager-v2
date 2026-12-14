<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\FixtureLiveDataService;
use app\models\Competition;
use app\models\Fixture;
use app\models\Formation;
use app\models\MatchState;
use app\models\Team;
use Codeception\Test\Unit;
use Yii;

final class FixtureTacticPayloadTest extends Unit
{
    public function testLiveUsesSnapshotStylesButReplayDoesNotInventKickoffStyles(): void
    {
        $transaction = Yii::$app->db->beginTransaction();
        try {
            $competition = new Competition(['name' => '_test_tactic_payload_', 'type' => 'friendly',
                'season' => 1, 'tier' => 'C', 'group_number' => 1, 'country_code' => 'IT']);
            self::assertTrue($competition->save(false));
            $teams = [];
            $snapshots = [];
            foreach (['home' => 'ultra_defensive', 'away' => 'ultra_offensive'] as $side => $tactic) {
                $team = new Team(['name' => '_test_tactic_' . $side, 'is_cpu' => 1, 'country_code' => 'IT']);
                self::assertTrue($team->save(false));
                $teams[$side] = $team;
                $active = new Formation(['team_id' => $team->id, 'name' => '4-4-2', 'is_active' => 1, 'tactic' => 'balanced']);
                self::assertTrue($active->save(false));
                $snapshot = new Formation(['team_id' => $team->id, 'name' => '4-4-2', 'is_active' => 0, 'tactic' => $tactic]);
                self::assertTrue($snapshot->save(false));
                $snapshots[$side] = $snapshot;
            }
            $fixture = new Fixture(['competition_id' => $competition->id, 'home_team_id' => $teams['home']->id,
                'away_team_id' => $teams['away']->id, 'match_date' => time(), 'status' => Fixture::STATUS_PLAYING]);
            self::assertTrue($fixture->save(false));
            $state = new MatchState(['fixture_id' => $fixture->id, 'phase' => 'first_half', 'current_minute' => 20,
                'home_formation_id' => $snapshots['home']->id, 'away_formation_id' => $snapshots['away']->id]);
            self::assertTrue($state->save(false));
            $payload = FixtureLiveDataService::getFormationsPayload((int) $fixture->id);
            self::assertSame('ultra_defensive', $payload['home']['tactic']);
            self::assertSame('ultra_offensive', $payload['away']['tactic']);
            $state->phase = 'finished';
            self::assertTrue($state->save(false));
            $fixture->status = Fixture::STATUS_FINISHED;
            self::assertTrue($fixture->save(false));
            $replay = FixtureLiveDataService::getFormationsPayload((int) $fixture->id);
            self::assertSame('balanced', $replay['home']['tactic']);
            self::assertSame('balanced', $replay['away']['tactic']);
        } finally {
            $transaction->rollBack();
        }
    }
}
