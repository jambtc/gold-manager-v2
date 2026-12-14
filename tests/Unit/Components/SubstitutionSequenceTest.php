<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\SubstitutionSequence;
use app\models\{Competition, Fixture, Formation, FormationSlot, MatchCommand, MatchEvent, MatchState, Player, Team};
use Codeception\Test\Unit;
use Yii;

final class SubstitutionSequenceTest extends Unit
{
    private function fixture(string $phase = 'first_half', int $minute = 44, int $starterCount = 3): array
    {
        $competition = new Competition(['name' => '_sub_sequence_', 'type' => 'friendly', 'season' => 1,
            'tier' => 'C', 'group_number' => 1, 'country_code' => 'IT']);
        self::assertTrue($competition->save(false));
        $teams = []; $forms = []; $players = [];
        foreach (['home', 'away'] as $side) {
            $team = new Team(['name' => '_sub_' . $side, 'is_cpu' => 0, 'country_code' => 'IT']);
            self::assertTrue($team->save(false));
            $teams[$side] = $team;
            $form = new Formation(['team_id' => $team->id, 'name' => '4-4-2', 'is_active' => 0]);
            self::assertTrue($form->save(false)); $forms[$side] = $form;
            for ($i = 0; $i < $starterCount * 2; $i++) {
                $p = new Player(['team_id' => $team->id, 'name' => '_sub_' . $side . $i, 'position' => 'MF',
                    'age' => 25, 'condition' => 100, 'injury_weeks' => 0, 'suspended_matches' => 0, 'is_youth' => 0]);
                self::assertTrue($p->save(false)); $players[$side][] = $p;
                if ($i < $starterCount) { self::assertTrue((new FormationSlot(['formation_id' => $form->id, 'player_id' => $p->id, 'zone' => 1038 + $i]))->save(false)); }
            }
        }
        $fixture = new Fixture(['competition_id' => $competition->id, 'home_team_id' => $teams['home']->id,
            'away_team_id' => $teams['away']->id, 'match_date' => time(), 'status' => Fixture::STATUS_PLAYING]);
        self::assertTrue($fixture->save(false));
        $state = new MatchState(['fixture_id' => $fixture->id, 'phase' => $phase, 'current_minute' => $minute,
            'clock_version' => 1, 'clock_period_end' => 45, 'half_time_ticks' => 14, 'stoppage_seconds' => 0,
            'added_minute' => 0, 'home_subs_used' => 0, 'away_subs_used' => 0,
            'home_formation_id' => $forms['home']->id, 'away_formation_id' => $forms['away']->id]);
        self::assertTrue($state->save(false));
        return [$fixture, $state, $players, $forms];
    }

    private function order(Fixture $fixture, array $players, string $side, int $index): MatchCommand
    {
        $command = new MatchCommand(['fixture_id' => $fixture->id, 'team_id' => $players[$side][0]->team_id,
            'command_type' => 'substitution', 'minute_submitted' => 44,
            'payload' => json_encode(['out' => $players[$side][$index]->id, 'in' => $players[$side][$index + 3]->id])]);
        self::assertTrue($command->save());
        return $command;
    }

    private function pairs(array $players, string $side, int $count, int $starters = 3): array
    {
        return array_map(static fn(int $i): array => ['out_id' => (int) $players[$side][$i]->id,
            'in_id' => (int) $players[$side][$i + $starters]->id], range(0, $count - 1));
    }

    public function testBatchAtomicIdempotenceAndSequentialConsumption(): void
    {
        $tx = Yii::$app->db->beginTransaction();
        try {
            [$fixture, $state, $players] = $this->fixture();
            $pairs = $this->pairs($players, 'home', 3); $team = (int) $fixture->home_team_id;
            $accepted = SubstitutionSequence::accept($fixture, $team, $pairs, 'batch-request-1');
            self::assertTrue($accepted['success']); self::assertSame(0, $accepted['subs_used']);
            self::assertSame(3, $accepted['subs_pending']); self::assertSame(2, $accepted['subs_remaining']);
            self::assertSame([0, 1, 2], array_column($accepted['pairs'], 'pair_index'));
            self::assertSame($accepted['batch_id'], SubstitutionSequence::accept($fixture, $team, $pairs, 'batch-request-1')['batch_id']);
            self::assertSame(3, (int) MatchCommand::find()->where(['fixture_id' => $fixture->id])->count());
            self::assertFalse(SubstitutionSequence::accept($fixture, $team, array_reverse($pairs), 'batch-request-1')['success']);
            for ($i = 0; $i < 3; $i++) {
                $events = SubstitutionSequence::tick($fixture, $state);
                self::assertSame($accepted['batch_id'], end($events)->getDetailArray()['batch_id']);
                self::assertSame($i, end($events)->getDetailArray()['pair_index']);
            }
            $replayed = SubstitutionSequence::accept($fixture, $team, $pairs, 'batch-request-1');
            self::assertSame(['executed', 'executed', 'executed'], array_column($replayed['pairs'], 'status'));
            self::assertSame(3, $replayed['subs_used']); self::assertSame(0, $replayed['subs_pending']);
            self::assertSame(180, (int) $state->stoppage_seconds);
        } finally { $tx->rollBack(); }
    }

    public function testInvalidBatchDoesNotPartiallyPersistAndReservationsAreCounted(): void
    {
        $tx = Yii::$app->db->beginTransaction();
        try {
            [$fixture, $state, $players] = $this->fixture();
            $team = (int) $fixture->home_team_id; $pairs = $this->pairs($players, 'home', 2);
            $bad = $pairs; $bad[1]['in_id'] = (int) $players['away'][3]->id;
            $result = SubstitutionSequence::accept($fixture, $team, $bad, 'invalid-request-1');
            self::assertFalse($result['success']); self::assertSame(1, $result['pair_index']);
            self::assertSame(0, (int) MatchCommand::find()->where(['fixture_id' => $fixture->id])->count());
            $state->home_subs_used = 3; $state->save(false);
            self::assertTrue(SubstitutionSequence::accept($fixture, $team, $pairs, 'valid-request-1')['success']);
            $next = $this->pairs($players, 'home', 3)[2];
            self::assertFalse(SubstitutionSequence::accept($fixture, $team, [$next], 'over-limit-request')['success']);
            self::assertTrue(SubstitutionSequence::accept($fixture, (int) $fixture->away_team_id, $this->pairs($players, 'away', 1), 'valid-request-1')['success']);
        } finally { $tx->rollBack(); }
    }

    public function testLowConditionDoesNotPreventAcceptanceOrExecution(): void
    {
        foreach ([0, 1, 29, 30, 100] as $condition) {
            $tx = Yii::$app->db->beginTransaction();
            try {
                [$fixture, $state, $players, $forms] = $this->fixture();
                $incoming = $players['home'][3];
                $incoming->condition = $condition;
                self::assertTrue($incoming->save(false));
                $result = SubstitutionSequence::accept(
                    $fixture,
                    (int) $fixture->home_team_id,
                    $this->pairs($players, 'home', 1),
                    'condition-request-' . $condition
                );
                self::assertTrue($result['success'], 'Condition alone must not reject a substitution');
                $events = SubstitutionSequence::tick($fixture, $state);
                self::assertSame('substitution', end($events)->type);
                self::assertSame((int) $incoming->id, (int) end($events)->player_id);
                self::assertTrue(FormationSlot::find()->where(['formation_id' => $forms['home']->id,
                    'player_id' => $incoming->id])->exists());
            } finally {
                $tx->rollBack();
            }
        }
    }

    public function testLowConditionDoesNotBypassInjuryOrSuspension(): void
    {
        $tx = Yii::$app->db->beginTransaction();
        try {
            [$fixture, , $players] = $this->fixture();
            $incoming = $players['home'][3];
            foreach ([[1, 0], [0, 1]] as [$injury, $suspension]) {
                $incoming->condition = 0;
                $incoming->injury_weeks = $injury;
                $incoming->suspended_matches = $suspension;
                self::assertTrue($incoming->save(false));
                $result = SubstitutionSequence::accept(
                    $fixture,
                    (int) $fixture->home_team_id,
                    $this->pairs($players, 'home', 1),
                    'medical-request-' . $injury
                );
                self::assertFalse($result['success']);
                self::assertSame(0, (int) MatchCommand::find()->where(['fixture_id' => $fixture->id])->count());
            }
        } finally {
            $tx->rollBack();
        }
    }

    public function testStrictShapeCategoryPhasesAndFullCapacity(): void
    {
        $tx = Yii::$app->db->beginTransaction();
        try {
            [$fixture, $state, $players] = $this->fixture('first_half', 30, 5);
            $pairs = $this->pairs($players, 'home', 5, 5); $team = (int) $fixture->home_team_id;
            foreach ([[], ['out_id' => 1], [['out_id' => 1.5, 'in_id' => 2]], [['out_id' => '1x', 'in_id' => 2]], [$pairs[0], $pairs[0]]] as $bad) {
                self::assertFalse(SubstitutionSequence::accept($fixture, $team, $bad, 'shape-request-1')['success']);
            }
            self::assertFalse(SubstitutionSequence::accept($fixture, $team, $pairs, 'bad key!')['success']);
            self::assertFalse(SubstitutionSequence::accept($fixture, -1, $pairs, 'foreign-manager')['success']);
            $players['home'][5]->is_youth = 1; $players['home'][5]->save(false);
            self::assertFalse(SubstitutionSequence::accept($fixture, $team, $pairs, 'youth-request-1')['success']);
            $players['home'][5]->is_youth = 0; $players['home'][5]->save(false);
            foreach (['not_started', 'shootout_wait', 'shootout', 'finished'] as $phase) {
                $state->phase = $phase; $state->save(false);
                self::assertFalse(SubstitutionSequence::accept($fixture, $team, $pairs, 'phase-request-1')['success']);
            }
            $state->phase = 'extra_time'; $state->save(false);
            $result = SubstitutionSequence::accept($fixture, $team, $pairs, 'maximum-request-1');
            self::assertTrue($result['success']); self::assertSame(0, $result['subs_remaining']); self::assertCount(5, $result['pairs']);
        } finally { $tx->rollBack(); }
    }

    public function testAcceptanceFailureRollsBackEveryCommand(): void
    {
        $tx = Yii::$app->db->beginTransaction(); $count = 0;
        $deny = static function ($event) use (&$count): void { if (++$count === 2) { $event->isValid = false; } };
        try {
            [$fixture, , $players] = $this->fixture();
            \yii\base\Event::on(MatchCommand::class, MatchCommand::EVENT_BEFORE_INSERT, $deny);
            try {
                SubstitutionSequence::accept($fixture, (int) $fixture->home_team_id, $this->pairs($players, 'home', 3), 'rollback-request');
                self::fail('Failed command must reject the entire group');
            } catch (\RuntimeException $error) { self::assertSame('Cannot persist substitution batch', $error->getMessage()); }
            self::assertSame(0, (int) MatchCommand::find()->where(['fixture_id' => $fixture->id])->count());
        } finally { \yii\base\Event::off(MatchCommand::class, MatchCommand::EVENT_BEFORE_INSERT, $deny); $tx->rollBack(); }
    }

    public function testOutgoingAndLaterReplacedSubstituteDisappearFromBothRosterLists(): void
    {
        $tx = Yii::$app->db->beginTransaction(); $previousIdentity = Yii::$app->user->identity;
        try {
            [$fixture, $state, $players] = $this->fixture();
            $suffix = bin2hex(random_bytes(6));
            $user = new \app\models\User(['username' => '_sub_' . $suffix, 'email' => $suffix . '@example.test',
                'password_hash' => Yii::$app->security->generatePasswordHash($suffix), 'auth_key' => $suffix, 'status' => 10,
                'created_at' => time(), 'updated_at' => time()]);
            self::assertTrue($user->save(false));
            $team = Team::findOne($fixture->home_team_id); $team->user_id = $user->id; $team->save(false);
            Yii::$app->user->setIdentity($user);
            self::assertTrue(SubstitutionSequence::accept($fixture, (int) $team->id, $this->pairs($players, 'home', 1), 'first-roster-change')['success']);
            SubstitutionSequence::tick($fixture, $state);
            self::assertTrue(SubstitutionSequence::accept($fixture, (int) $team->id, [['out_id' => (int) $players['home'][3]->id,
                'in_id' => (int) $players['home'][4]->id]], 'second-roster-change')['success']);
            SubstitutionSequence::tick($fixture, $state);
            $controller = new \app\controllers\LiveActionController('live-action', Yii::$app);
            $players['home'][5]->condition = 0;
            self::assertTrue($players['home'][5]->save(false));
            $roster = $controller->actionRoster((int) $fixture->id)->data;
            $lowCondition = array_values(array_filter(
                $roster['bench'],
                static fn(array $player): bool => (int) $player['id'] === (int) $players['home'][5]->id
            ));
            self::assertCount(1, $lowCondition);
            self::assertSame(0, $lowCondition[0]['condition']);
            $ids = array_map('intval', array_column(array_merge($roster['starters'], $roster['bench']), 'id'));
            self::assertNotContains((int) $players['home'][0]->id, $ids);
            self::assertNotContains((int) $players['home'][3]->id, $ids);
            self::assertContains((int) $players['home'][4]->id, array_map('intval', array_column($roster['starters'], 'id')));
            self::assertFalse(SubstitutionSequence::accept($fixture, (int) $team->id, [['out_id' => (int) $players['home'][1]->id,
                'in_id' => (int) $players['home'][3]->id]], 'reentry-not-allowed')['success']);
        } finally { Yii::$app->user->setIdentity($previousIdentity); $tx->rollBack(); }
    }

    public function testOnePairPerTickMixedBatchRecoveryAndRetry(): void
    {
        $tx = Yii::$app->db->beginTransaction();
        try {
            [$fixture, $state, $players, $forms] = $this->fixture();
            foreach ([['home', 0], ['away', 0], ['home', 1]] as [$side, $index]) { $this->order($fixture, $players, $side, $index); }
            foreach ([['home', 45, 0], ['away', 45, 0], ['home', 45, 0]] as $i => [$side, $minute, $added]) {
                $events = SubstitutionSequence::tick($fixture, $state);
                self::assertCount($i === 0 ? 2 : 1, $events);
                $event = end($events);
                self::assertSame('substitution', $event->type);
                self::assertSame($side, $event->team_side);
                self::assertSame($minute, (int) $state->current_minute);
                self::assertSame($added, (int) $state->added_minute);
                self::assertSame(($i + 1) * 60, (int) $state->stoppage_seconds);
                self::assertSame(1, $event->getDetailArray()['sequence_version']);
                self::assertSame(3, (int) FormationSlot::find()->where(['formation_id' => $forms[$side]->id])->count());
            }
            self::assertNull(SubstitutionSequence::tick($fixture, $state));
            self::assertSame(180, (int) $state->stoppage_seconds);
            self::assertSame(2, (int) $state->home_subs_used);
            self::assertSame(1, (int) $state->away_subs_used);
            self::assertSame(1, (int) MatchEvent::find()->where(['fixture_id' => $fixture->id, 'type' => 'substitution_batch_start'])->count());
        } finally { $tx->rollBack(); }
    }

    public function testIntervalUsesPauseAndNewCommandsCannotMutateStartedBatch(): void
    {
        $tx = Yii::$app->db->beginTransaction();
        try {
            [$fixture, $state, $players] = $this->fixture('half_time', 45);
            $first = $this->order($fixture, $players, 'home', 0);
            $second = $this->order($fixture, $players, 'home', 1);
            SubstitutionSequence::tick($fixture, $state);
            $new = $this->order($fixture, $players, 'away', 0);
            $events = SubstitutionSequence::tick($fixture, $state);
            self::assertSame((int) $first->id, end($events)->getDetailArray()['batch_id']);
            $events = SubstitutionSequence::tick($fixture, $state);
            self::assertCount(2, $events);
            self::assertSame((int) $new->id, end($events)->getDetailArray()['batch_id']);
            self::assertSame(45, (int) $state->current_minute);
            self::assertSame(0, (int) $state->added_minute);
            self::assertSame(0, (int) $state->stoppage_seconds);
            self::assertSame(17, (int) $state->half_time_ticks);
            $second->refresh(); self::assertSame(1, (int) $second->processed);
        } finally { $tx->rollBack(); }
    }

    public function testBatchSharesOneClockAcrossAnimationTicksAndReloads(): void
    {
        foreach (
            [
                ['first_half', 6, 0, 45, 7, 0, 8, 0, 60],
                ['first_half', 45, 1, 45, 45, 2, 45, 3, 60],
                ['second_half', 90, 2, 90, 90, 3, 90, 4, 60],
                ['extra_time', 105, 0, 105, 105, 1, 105, 2, 60],
                ['extra_time_second', 120, 1, 120, 120, 2, 120, 3, 60],
                ['half_time', 45, 0, 0, 45, 0, 45, 0, 0],
            ] as [$phase, $minute, $added, $period, $expectedMinute, $expectedAdded, $nextMinute, $nextAdded, $recovery]
        ) {
            $tx = Yii::$app->db->beginTransaction();
            try {
                [$fixture, $state, $players] = $this->fixture($phase, $minute, 5);
                $state->added_minute = $added;
                $state->clock_period_end = $period ?: 45;
                self::assertTrue($state->save(false));
                $accepted = SubstitutionSequence::accept(
                    $fixture,
                    (int) $fixture->home_team_id,
                    $this->pairs($players, 'home', 4, 5),
                    'same-clock-batch'
                );
                self::assertTrue($accepted['success']);
                for ($i = 0; $i < 4; $i++) {
                    $state = MatchState::findOne(['fixture_id' => $fixture->id]);
                    $events = SubstitutionSequence::tick($fixture, $state);
                    $event = end($events);
                    self::assertSame('substitution', $event->type);
                    self::assertSame($expectedMinute, (int) $event->minute);
                    self::assertSame($expectedAdded, (int) $event->added_minute);
                    self::assertSame($i + 1, (int) $state->home_subs_used);
                    self::assertSame(($i + 1) * $recovery, (int) $state->stoppage_seconds);
                }
                $next = SubstitutionSequence::accept(
                    $fixture,
                    (int) $fixture->home_team_id,
                    [$this->pairs($players, 'home', 5, 5)[4]],
                    'next-clock-batch'
                );
                self::assertTrue($next['success']);
                $events = SubstitutionSequence::tick($fixture, $state);
                $event = end($events);
                self::assertSame($nextMinute, (int) $event->minute);
                self::assertSame($nextAdded, (int) $event->added_minute);
            } finally {
                $tx->rollBack();
            }
        }
    }

    public function testInvalidAndConflictingOrdersDoNotConsumeExtraTicks(): void
    {
        $tx = Yii::$app->db->beginTransaction();
        try {
            [$fixture, $state, $players] = $this->fixture();
            $first = $this->order($fixture, $players, 'home', 0);
            $duplicate = $this->order($fixture, $players, 'home', 0);
            $injured = $this->order($fixture, $players, 'away', 0);
            $players['away'][3]->injury_weeks = 1; $players['away'][3]->save(false);
            $events = SubstitutionSequence::tick($fixture, $state);
            self::assertCount(1, $events[0]->getDetailArray()['pairs']);
            self::assertNull(SubstitutionSequence::tick($fixture, $state));
            self::assertSame(60, (int) $state->stoppage_seconds);
            self::assertSame(45, (int) $state->current_minute);
            foreach ([$first, $duplicate, $injured] as $command) { $command->refresh(); self::assertSame(1, (int) $command->processed); }
        } finally { $tx->rollBack(); }
    }

    public function testFailureRollsBackSlotQueueEventsAndBudget(): void
    {
        $tx = Yii::$app->db->beginTransaction();
        $deny = static function ($event): void { if ($event->sender->type === 'substitution') { $event->isValid = false; } };
        try {
            [$fixture, $state, $players, $forms] = $this->fixture();
            $command = $this->order($fixture, $players, 'home', 0);
            \yii\base\Event::on(MatchEvent::class, MatchEvent::EVENT_BEFORE_INSERT, $deny);
            try { SubstitutionSequence::tick($fixture, $state); self::fail('Save failure must propagate'); }
            catch (\RuntimeException $error) { self::assertSame('Cannot persist substitution event', $error->getMessage()); }
            \yii\base\Event::off(MatchEvent::class, MatchEvent::EVENT_BEFORE_INSERT, $deny);
            $state->refresh(); $command->refresh();
            self::assertSame(0, (int) $command->processed);
            self::assertSame(0, (int) $state->stoppage_seconds);
            self::assertSame(0, (int) MatchEvent::find()->where(['fixture_id' => $fixture->id])->count());
            self::assertTrue(FormationSlot::find()->where(['formation_id' => $forms['home']->id, 'player_id' => $players['home'][0]->id])->exists());
            self::assertCount(2, SubstitutionSequence::tick($fixture, $state));
        } finally { \yii\base\Event::off(MatchEvent::class, MatchEvent::EVENT_BEFORE_INSERT, $deny); $tx->rollBack(); }
    }

    public function testStartedPairBecomingUnavailableEmitsCancellationWithoutTime(): void
    {
        $tx = Yii::$app->db->beginTransaction();
        try {
            [$fixture, $state, $players] = $this->fixture();
            $this->order($fixture, $players, 'home', 0);
            $this->order($fixture, $players, 'home', 1);
            SubstitutionSequence::tick($fixture, $state);
            $players['home'][4]->injury_weeks = 1;
            $players['home'][4]->save(false);
            $cancelled = [];
            self::assertNull(SubstitutionSequence::tick($fixture, $state, $cancelled));
            self::assertCount(1, $cancelled);
            self::assertSame('substitution_cancelled', $cancelled[0]->type);
            self::assertSame((int) $players['home'][4]->id, $cancelled[0]->getDetailArray()['in']);
            self::assertSame(60, (int) $state->stoppage_seconds);
            self::assertSame(1, (int) $state->home_subs_used);
        } finally { $tx->rollBack(); }
    }

    public function testEngineConsumesSubstitutionBeforePendingGoalRestart(): void
    {
        $tx = Yii::$app->db->beginTransaction();
        try {
            [$fixture, $state, $players] = $this->fixture();
            self::assertTrue((new MatchEvent(['fixture_id' => $fixture->id, 'minute' => 44, 'added_minute' => 0,
                'clock_period_end' => 45, 'type' => 'goal', 'team_side' => 'away', 'detail' => '{}']))->save(false));
            $this->order($fixture, $players, 'home', 0);
            $events = (new \app\components\MatchEngine())->advanceTick($fixture);
            self::assertSame(['substitution_batch_start', 'substitution'], array_column($events, 'type'));
            $state->refresh();
            self::assertNotNull($state->restart_goal_id);
            self::assertSame(120, (int) $state->stoppage_seconds);
            $events = (new \app\components\MatchEngine())->advanceTick($fixture);
            self::assertSame('goal_restart', $events[0]->type);
            self::assertSame('home', $events[0]->team_side);
        } finally { $tx->rollBack(); }
    }
}
