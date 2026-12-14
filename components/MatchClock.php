<?php

declare(strict_types=1);

namespace app\components;

use app\models\MatchEvent;
use app\models\MatchState;

/** SIP-0274: durable event ledger, shared clock contract with Go. */
final class MatchClock
{
    public static function format(int $minute, int $added = 0): string
    {
        return (string) max(0, $minute) . ($added > 0 ? '+' . $added : '');
    }

    public static function periodEnd(string $phase): int
    {
        return match (strtolower($phase)) {
            'first_half' => 45,
            'second_half' => 90,
            'extra_time', 'extra_time_first' => 105,
            'extra_time_second' => 120,
            default => 0,
        };
    }

    public static function weight(string $type): int
    {
        return match ($type) {
            'goal', 'substitution', 'red_card' => 60,
            'yellow_card' => 30,
            'foul', 'freekick', 'penalty_awarded' => 15,
            default => 0,
        };
    }

    /** @param array<array<string, mixed>> $events */
    public static function seconds(array $events): int
    {
        $seconds = 0;
        $stops = [];
        foreach ($events as $event) {
            $weight = self::weight((string) $event['type']);
            if (in_array($event['type'], ['goal', 'substitution'], true)) {
                $seconds += $weight;
                continue;
            }
            $key = implode(':', [(int) $event['minute'], (int) ($event['added_minute'] ?? 0),
                (string) ($event['team_side'] ?? ''), (int) ($event['player_id'] ?? 0)]);
            $stops[$key] = max($stops[$key] ?? 0, $weight);
        }
        return $seconds + array_sum($stops);
    }

    public static function sync(MatchState $state): void
    {
        $end = self::periodEnd($state->phase);
        if ((int) $state->clock_version === 0 || $end === 0) {
            return;
        }
        if ((int) $state->clock_period_end !== $end) {
            $state->clock_period_end = $end;
            $state->added_minute = 0;
        }
        $events = MatchEvent::find()->where([
            'fixture_id' => $state->fixture_id, 'clock_period_end' => $end,
        ])->orderBy(['id' => SORT_ASC])->asArray()->all();
        $state->stoppage_seconds = self::seconds($events);
        $restarted = [];
        foreach ($events as $event) {
            if ($event['type'] === 'goal_restart') {
                $restarted[(int) $event['source_event_id']] = true;
            }
            if ((int) $event['minute'] === $end) {
                $state->added_minute = max((int) $state->added_minute, (int) $event['added_minute']);
            }
        }
        $state->restart_goal_id = null;
        $state->restart_side = null;
        foreach ($events as $event) {
            if ($event['type'] === 'goal' && !isset($restarted[(int) $event['id']])) {
                $state->restart_goal_id = (int) $event['id'];
                $state->restart_side = $event['team_side'] === 'home' ? 'away' : 'home';
                break;
            }
        }
    }

    public static function ready(MatchState $state): bool
    {
        return (int) $state->current_minute >= self::periodEnd($state->phase)
            && (int) $state->added_minute >= (int) ceil((int) $state->stoppage_seconds / 60)
            && $state->restart_goal_id === null;
    }

    public static function advance(MatchState $state): void
    {
        $end = self::periodEnd($state->phase);
        if ((int) $state->current_minute >= $end) {
            $state->current_minute = $end;
            $state->added_minute++;
        } else {
            $state->current_minute++;
        }
    }
}
