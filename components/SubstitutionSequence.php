<?php

declare(strict_types=1);

namespace app\components;

use app\models\Fixture;
use app\models\FormationSlot;
use app\models\MatchCommand;
use app\models\MatchEvent;
use app\models\MatchState;
use app\models\Player;
use Yii;

/** Shared durable command queue for PHP fallback; Go follows the same batch/event contract. */
final class SubstitutionSequence
{
    public const MAX_SUBS = 5;

    /** Accept all pairs under the same row lock used by both engines; retries reuse durable commands.
     * @param array<mixed> $pairs
     * @return array<string,mixed>
     */
    public static function accept(Fixture $fixture, int $teamId, array $pairs, string $requestId): array
    {
        if (!preg_match('/^[a-zA-Z0-9_.:-]{8,96}$/D', $requestId) || !array_is_list($pairs)
            || count($pairs) < 1 || count($pairs) > self::MAX_SUBS) {
            return self::reject('Invalid substitution batch.');
        }
        $orders = []; $seen = [];
        foreach ($pairs as $index => $pair) {
            if (!is_array($pair) || count($pair) !== 2 || !isset($pair['out_id'], $pair['in_id'])) {
                return self::reject('Invalid substitution batch.', $index);
            }
            $order = [];
            foreach (['out_id' => 'out', 'in_id' => 'in'] as $key => $field) {
                $id = $pair[$key];
                if (!(is_int($id) || (is_string($id) && preg_match('/^[1-9][0-9]{0,9}$/D', $id)))
                    || (int) $id <= 0 || (int) $id > 2147483647 || isset($seen[(int) $id])) {
                    return self::reject('Invalid or repeated player in substitution batch.', $index);
                }
                $order[$field] = (int) $id; $seen[(int) $id] = true;
            }
            $orders[] = $order;
        }
        $side = self::side($fixture, $teamId);
        if ($side === null) { return self::reject('You do not control this match.', null, 403); }
        $transaction = Yii::$app->db->beginTransaction();
        try {
            Yii::$app->db->createCommand('SELECT fixture_id FROM match_state WHERE fixture_id = :id FOR UPDATE', [':id' => $fixture->id])->queryScalar();
            $state = MatchState::findOne(['fixture_id' => $fixture->id]);
            if (!$state) { $transaction->rollBack(); return self::reject('Match is not ready yet.', null, 409); }
            $previous = MatchCommand::find()->where(['fixture_id' => $fixture->id, 'team_id' => $teamId,
                'command_type' => MatchCommand::TYPE_SUBSTITUTION, 'request_id' => $requestId])->orderBy(['id' => SORT_ASC])->all();
            if ($previous) {
                $original = array_map(static function (MatchCommand $command): array {
                    $payload = json_decode((string) $command->payload, true) ?: [];
                    return ['out' => (int) ($payload['out'] ?? 0), 'in' => (int) ($payload['in'] ?? 0)];
                }, $previous);
                if ($original !== $orders) {
                    $transaction->rollBack(); return self::reject('Request key already used for different substitutions.', null, 409);
                }
                $result = self::accepted($fixture, $state, $teamId, $previous);
                $transaction->commit(); return $result;
            }
            $fixture->refresh();
            if ((int) $fixture->status !== Fixture::STATUS_PLAYING || !in_array(strtolower((string) $state->phase), [
                'first_half', 'half_time', 'second_half', 'extra_time_wait', 'extra_time', 'extra_time_half_time', 'extra_time_second',
            ], true)) {
                $transaction->rollBack(); return self::reject('Substitutions are not available in this phase.', null, 409);
            }
            $summary = self::summary($fixture, $state, $teamId);
            if (count($orders) > $summary['subs_remaining']) {
                $transaction->rollBack(); return self::reject('No substitutions left.', null, 409);
            }
            $reserved = [];
            foreach ($summary['pending_substitutions'] as $pending) { $reserved[$pending['out_id']] = $reserved[$pending['in_id']] = true; }
            foreach ($orders as $index => $order) {
                if (isset($reserved[$order['out']]) || isset($reserved[$order['in']])
                    || self::pair($fixture, $state, $teamId, $order + ['batch_id' => 0, 'pair_index' => $index]) === null) {
                    $transaction->rollBack(); return self::reject('A selected player is no longer available for this substitution.', $index, 409);
                }
            }
            $commands = []; $batch = 0;
            foreach ($orders as $index => $order) {
                $command = new MatchCommand(['fixture_id' => $fixture->id, 'team_id' => $teamId,
                    'command_type' => MatchCommand::TYPE_SUBSTITUTION, 'minute_submitted' => $state->current_minute,
                    'request_id' => $requestId, 'request_source' => 'web',
                    'payload' => json_encode($order + ['batch_id' => $batch, 'pair_index' => $index])]);
                if (!$command->save()) { throw new \RuntimeException('Cannot persist substitution batch'); }
                if ($index === 0) {
                    $batch = (int) $command->id;
                    $command->payload = json_encode($order + ['batch_id' => $batch, 'pair_index' => $index]);
                    if (!$command->save(false, ['payload'])) { throw new \RuntimeException('Cannot persist substitution group'); }
                }
                $commands[] = $command;
            }
            $result = self::accepted($fixture, $state, $teamId, $commands);
            $transaction->commit(); return $result;
        } catch (\Throwable $error) { $transaction->rollBack(); throw $error; }
    }

    /** @return array<string,mixed> */
    public static function summary(Fixture $fixture, MatchState $state, int $teamId): array
    {
        $side = self::side($fixture, $teamId);
        if ($side === null) { throw new \InvalidArgumentException('Team does not participate'); }
        $pending = [];
        foreach (MatchCommand::find()->where(['fixture_id' => $fixture->id, 'team_id' => $teamId,
            'command_type' => MatchCommand::TYPE_SUBSTITUTION, 'processed' => 0])->orderBy(['id' => SORT_ASC])->all() as $command) {
            $payload = json_decode((string) $command->payload, true) ?: [];
            $pending[] = self::pendingPair($teamId, $payload);
        }
        foreach (json_decode((string) $state->{"pending_{$side}_actions"}, true) ?: [] as $action) {
            if (($action['type'] ?? '') === 'substitution') { $pending[] = self::pendingPair($teamId, $action); }
        }
        $used = (int) $state->{"{$side}_subs_used"};
        return ['subs_used' => $used, 'max_subs' => self::MAX_SUBS, 'subs_pending' => count($pending),
            'subs_remaining' => max(0, self::MAX_SUBS - $used - count($pending)), 'pending_substitutions' => $pending];
    }

    /** @param array<string,mixed> $order @return array<string,mixed> */
    private static function pendingPair(int $teamId, array $order): array
    {
        $out = (int) ($order['out'] ?? 0); $in = (int) ($order['in'] ?? 0);
        return ['batch_id' => (int) ($order['batch_id'] ?? 0), 'pair_index' => (int) ($order['pair_index'] ?? 0),
            'out_id' => $out, 'in_id' => $in, 'status' => 'pending',
            'out_name' => (string) (Player::find()->select('name')->where(['id' => $out, 'team_id' => $teamId])->scalar() ?: '?'),
            'in_name' => (string) (Player::find()->select('name')->where(['id' => $in, 'team_id' => $teamId])->scalar() ?: '?')];
    }

    /** @param list<MatchCommand> $commands @return array<string,mixed> */
    private static function accepted(Fixture $fixture, MatchState $state, int $teamId, array $commands): array
    {
        $events = MatchEvent::find()->where(['fixture_id' => $fixture->id, 'type' => 'substitution'])->all();
        $executed = [];
        foreach ($events as $event) {
            $detail = $event->getDetailArray();
            $executed[(int) ($detail['batch_id'] ?? 0) . ':' . (int) ($detail['pair_index'] ?? 0)] = true;
        }
        $pairs = [];
        foreach ($commands as $command) {
            $pair = self::pendingPair($teamId, json_decode((string) $command->payload, true) ?: []);
            if ((int) $command->processed !== 0) {
                $pair['status'] = isset($executed[$pair['batch_id'] . ':' . $pair['pair_index']]) ? 'executed' : 'cancelled';
            }
            $pairs[] = $pair;
        }
        $message = in_array('pending', array_column($pairs, 'status'), true) ? 'Substitutions accepted and queued.' : 'Substitution batch already processed.';
        return ['success' => true, 'batch_id' => $pairs[0]['batch_id'], 'pairs' => $pairs,
            'message' => Yii::t('app', $message)] + self::summary($fixture, $state, $teamId);
    }

    /** @return array<string,mixed> */
    private static function reject(string $message, ?int $index = null, int $status = 400): array
    {
        return ['success' => false, 'message' => Yii::t('app', $message), 'pair_index' => $index, 'http_status' => $status];
    }

    private static function side(Fixture $fixture, int $teamId): ?string
    {
        return $teamId === (int) $fixture->home_team_id ? 'home' : ($teamId === (int) $fixture->away_team_id ? 'away' : null);
    }
    /**
     * @param list<MatchEvent> $cancelled Control events emitted without consuming match time.
     * @return list<MatchEvent>|null Null means no valid substitution consumed a tick.
     */
    public static function tick(Fixture $fixture, MatchState $state, array &$cancelled = []): ?array
    {
        $end = MatchClock::periodEnd($state->phase);
        if ($end === 0 && !in_array($state->phase, ['half_time', 'extra_time_wait', 'extra_time_half_time'], true)) {
            return null;
        }
        $transaction = Yii::$app->db->beginTransaction();
        $cancelledCount = count($cancelled);
        try {
            Yii::$app->db->createCommand('SELECT fixture_id FROM match_state WHERE fixture_id = :id FOR UPDATE', [':id' => $fixture->id])->queryScalar();
            // Preserve existing pending set pieces/tactics; normalize only substitutions.
            foreach (['home', 'away'] as $side) {
                $field = "pending_{$side}_actions";
                $remaining = [];
                foreach (json_decode((string) $state->$field, true) ?: [] as $action) {
                    if (($action['type'] ?? '') !== 'substitution') { $remaining[] = $action; continue; }
                    $command = new MatchCommand(['fixture_id' => $fixture->id,
                        'team_id' => $side === 'home' ? $fixture->home_team_id : $fixture->away_team_id,
                        'command_type' => MatchCommand::TYPE_SUBSTITUTION, 'minute_submitted' => $state->current_minute,
                        'payload' => json_encode(['out' => (int) ($action['out'] ?? 0), 'in' => (int) ($action['in'] ?? 0)])]);
                    if (!$command->save()) { throw new \RuntimeException('Cannot persist substitution order'); }
                }
                $state->$field = json_encode($remaining);
            }
            $rows = Yii::$app->db->createCommand("SELECT id, team_id, payload FROM match_command WHERE fixture_id = :id AND command_type = 'substitution' AND processed = 0 ORDER BY id ASC LIMIT 20 FOR UPDATE", [':id' => $fixture->id])->queryAll();
            if (!$rows) { $state->save(false); $transaction->commit(); return null; }
            $first = json_decode((string) $rows[0]['payload'], true) ?: [];
            $batch = (int) (($first['batch_id'] ?? 0) ?: $rows[0]['id']);
            foreach ($rows as $index => &$row) {
                $order = json_decode((string) $row['payload'], true) ?: [];
                if (empty($first['batch_id']) && empty($order['batch_id'])) {
                    $order['batch_id'] = $batch;
                    $order['pair_index'] = $index;
                    $row['payload'] = json_encode($order);
                    Yii::$app->db->createCommand()->update('match_command', ['payload' => $row['payload']], ['id' => $row['id']])->execute();
                }
            }
            unset($row);
            foreach ($rows as $row) {
                $order = json_decode((string) $row['payload'], true) ?: [];
                if ((int) ($order['batch_id'] ?? 0) !== $batch) { continue; }
                $pair = self::pair($fixture, $state, (int) $row['team_id'], $order);
                if ($pair === null) {
                    if (!empty($order['batch_started'])) {
                        $side = (int) $row['team_id'] === (int) $fixture->home_team_id ? 'home' : 'away';
                        $cancelled[] = self::event($fixture, $state, 'substitution_cancelled', $side,
                            ['sequence_version' => 1, 'batch_id' => $batch, 'pair_index' => (int) ($order['pair_index'] ?? 0),
                                'out' => (int) ($order['out'] ?? 0), 'in' => (int) ($order['in'] ?? 0)]);
                    }
                    Yii::$app->db->createCommand()->update('match_command', ['processed' => 1, 'executed_at_minute' => $state->current_minute], ['id' => $row['id']])->execute();
                    continue;
                }
                if ($end !== 0) {
                    if (empty($order['batch_started'])) {
                        MatchClock::advance($state);
                    }
                    $state->stoppage_seconds += 60;
                } else {
                    $state->half_time_ticks++;
                }
                $events = [];
                if (empty($order['batch_started'])) {
                    $pairs = [];
                    $reserved = [];
                    $remaining = [(int) $fixture->home_team_id => 5 - (int) $state->home_subs_used,
                        (int) $fixture->away_team_id => 5 - (int) $state->away_subs_used];
                    foreach ($rows as $waiting) {
                        $pending = json_decode((string) $waiting['payload'], true) ?: [];
                        if ((int) ($pending['batch_id'] ?? 0) !== $batch) { continue; }
                        $data = self::pair($fixture, $state, (int) $waiting['team_id'], $pending);
                        if ($data !== null && !isset($reserved[$pending['out']]) && !isset($reserved[$pending['in']])
                            && ($remaining[(int) $waiting['team_id']] ?? 0) > 0) {
                            $pairs[] = $data;
                            $reserved[$pending['out']] = $reserved[$pending['in']] = true;
                            $remaining[(int) $waiting['team_id']]--;
                        } else {
                            Yii::$app->db->createCommand()->update('match_command', ['processed' => 1,
                                'executed_at_minute' => $state->current_minute], ['id' => $waiting['id']])->execute();
                        }
                        $pending['batch_started'] = true;
                        Yii::$app->db->createCommand()->update('match_command', ['payload' => json_encode($pending)], ['id' => $waiting['id']])->execute();
                    }
                    $pair['pairs'] = $pairs;
                    $events[] = self::event($fixture, $state, 'substitution_batch_start', $pair['team_side'], ['sequence_version' => 1, 'batch_id' => $batch, 'pairs' => $pairs]);
                }
                $side = $pair['team_side'];
                $form = "{$side}_formation_id";
                if (FormationSlot::updateAll(['player_id' => $order['in']], ['formation_id' => $state->$form, 'player_id' => $order['out']]) !== 1) {
                    throw new \RuntimeException('Substitution slot changed');
                }
                $subs = "{$side}_subs_used";
                $state->$subs++;
                $pair['description'] = Yii::t('app', '{out} leaves the pitch; {in} comes on.', ['out' => $pair['out_name'], 'in' => $pair['in_name']]);
                $events[] = self::event($fixture, $state, 'substitution', $side, $pair);
                Yii::$app->db->createCommand()->update('match_command', ['processed' => 1, 'executed_at_minute' => $state->current_minute], ['id' => $row['id']])->execute();
                if (!$state->save(false)) { throw new \RuntimeException('Cannot save substitution state'); }
                $transaction->commit();
                return array_merge($cancelled, $events);
            }
            $state->save(false);
            $transaction->commit();
            return self::tick($fixture, $state, $cancelled);
        } catch (\Throwable $error) {
            $transaction->rollBack();
            $state->refresh();
            $cancelled = array_slice($cancelled, 0, $cancelledCount);
            throw $error;
        }
    }

    /** @param array<string,mixed> $order @return array<string,mixed>|null */
    private static function pair(Fixture $fixture, MatchState $state, int $team, array $order): ?array
    {
        $side = $team === (int) $fixture->home_team_id ? 'home' : ($team === (int) $fixture->away_team_id ? 'away' : null);
        if ($side === null || (int) $state->{"{$side}_subs_used"} >= self::MAX_SUBS) { return null; }
        $out = (int) ($order['out'] ?? 0); $in = (int) ($order['in'] ?? 0);
        if ($out <= 0 || $in <= 0 || $out === $in) { return null; }
        $formation = (int) $state->{"{$side}_formation_id"};
        $slot = FormationSlot::findOne(['formation_id' => $formation, 'player_id' => $out]);
        $outPlayer = Player::findOne(['id' => $out, 'team_id' => $team, 'is_youth' => 0]);
        $inPlayer = Player::findOne(['id' => $in, 'team_id' => $team, 'is_youth' => 0]);
        if (!$slot || !\app\models\Formation::find()->where(['id' => $formation, 'team_id' => $team])->exists()
            || !PitchZoneHelper::isOnPitch((int) $slot->zone) || !$outPlayer || !$inPlayer
            || (int) $inPlayer->injury_weeks > 0 || (int) $inPlayer->suspended_matches > 0
            || FormationSlot::find()->where(['formation_id' => $formation, 'player_id' => $in])->exists()
            || MatchEvent::find()->where(['fixture_id' => $fixture->id, 'type' => 'red_card', 'player_id' => [$out, $in]])->exists()) { return null; }
        foreach (MatchEvent::find()->where(['fixture_id' => $fixture->id, 'type' => 'substitution'])->all() as $event) {
            $history = $event->getDetailArray();
            if ((int) ($history['out'] ?? 0) === $in || (int) ($history['in'] ?? 0) === $in) { return null; }
        }
        return ['sequence_version' => 1, 'batch_id' => (int) $order['batch_id'], 'pair_index' => (int) $order['pair_index'],
            'out' => $out, 'in' => $in, 'out_name' => $outPlayer->name, 'in_name' => $inPlayer->name,
            'out_number' => (int) $outPlayer->number, 'in_number' => (int) $inPlayer->number,
            'zone' => (int) $slot->zone, 'team_side' => $side,
            'sub_in' => ['player_id' => $in, 'name' => $inPlayer->name, 'number' => (int) $inPlayer->number,
                'position' => $inPlayer->position, 'zone' => (int) $slot->zone]];
    }

    /** @param array<string,mixed> $detail */
    private static function event(Fixture $fixture, MatchState $state, string $type, string $side, array $detail): MatchEvent
    {
        $event = new MatchEvent(['fixture_id' => $fixture->id, 'minute' => $state->current_minute,
            'added_minute' => (int) $state->added_minute, 'clock_period_end' => MatchClock::periodEnd($state->phase),
            'type' => $type, 'team_side' => $side, 'player_id' => $detail['in'] ?? null, 'detail' => json_encode($detail)]);
        if (!$event->save(false)) { throw new \RuntimeException('Cannot persist substitution event'); }
        return $event;
    }
}
