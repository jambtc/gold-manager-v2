<?php

declare(strict_types=1);

namespace app\components;

use app\models\Fixture;
use app\models\Formation;
use app\models\MatchEvent;
use app\models\MatchState;
use app\models\Player;
use Yii;
use yii\db\Expression;

/**
 * Read-only data shaping for the live/replay polling endpoints.
 * Shared between FixtureController (authenticated) and PublicController
 * (guest spectator) — callers are responsible for resolving and
 * authorizing the $fixtureId they pass in.
 */
final class FixtureLiveDataService
{
    private function __construct()
    {
    }

    public static function getEventsPayload(int $fixtureId, int $lastEventId): array
    {
        $events = MatchEvent::find()
            ->where(['fixture_id' => $fixtureId])
            ->andWhere(['>', 'id', $lastEventId])
            ->orderBy(['id' => SORT_ASC])
            ->all();

        $state = MatchState::findOne(['fixture_id' => $fixtureId]);
        $fixture = Fixture::findOne($fixtureId);

        // SIP-0137: compute possession % and avg freshness for polling fallback
        $homePossessionPct = 50;
        $awayPossessionPct = 50;
        $homeAvgFreshness  = null;
        $awayAvgFreshness  = null;
        if ($state) {
            $homeTicks = (int) ($state->home_possession_ticks ?? 0);
            $awayTicks = (int) ($state->away_possession_ticks ?? 0);
            $totalTicks = $homeTicks + $awayTicks;
            if ($totalTicks > 0) {
                $homePossessionPct = (int) round($homeTicks / $totalTicks * 100);
                $awayPossessionPct = 100 - $homePossessionPct;
            }
            $homeAvgFreshness = self::avgFreshnessForSide($fixtureId, 'home', $state);
            $awayAvgFreshness = self::avgFreshnessForSide($fixtureId, 'away', $state);
        }

        return [
            'success' => true,
            'events'  => array_map([self::class, 'serializeEvent'], $events),
            'state' => $state ? [
                'minute'              => $state->current_minute,
                'added_minute'        => (int) $state->added_minute,
                'stoppage_seconds'    => (int) $state->stoppage_seconds,
                'phase'               => $state->phase,
                'home_score'          => $state->home_score,
                'away_score'          => $state->away_score,
                'home_penalties'      => $fixture?->home_penalties,
                'away_penalties'      => $fixture?->away_penalties,
                'home_possession_pct' => $homePossessionPct,
                'away_possession_pct' => $awayPossessionPct,
                'home_avg_freshness'  => $homeAvgFreshness,
                'away_avg_freshness'  => $awayAvgFreshness,
            ] : null,
        ];
    }

    /**
     * @param int[] $eventIds
     */
    public static function getEventUpdatesPayload(int $fixtureId, array $eventIds): array
    {
        if (empty($eventIds)) {
            return ['success' => true, 'events' => []];
        }

        $events = MatchEvent::find()
            ->where(['fixture_id' => $fixtureId, 'id' => $eventIds])
            ->orderBy(['id' => SORT_ASC])
            ->all();

        return [
            'success' => true,
            'events'  => array_map([self::class, 'serializeEvent'], $events),
        ];
    }

    public static function getFormationsPayload(int $fixtureId): array
    {
        $fixture = Fixture::findOne($fixtureId);
        if (!$fixture) {
            return ['success' => false];
        }

        $state = MatchState::findOne(['fixture_id' => $fixtureId]);

        // Substituted player IDs from match_event
        $subEvents = MatchEvent::find()
            ->where(['fixture_id' => $fixtureId, 'type' => 'substitution'])
            ->all();
        $subbedOff = ['home' => [], 'away' => []];
        $redCarded = ['home' => [], 'away' => []];
        foreach ($subEvents as $ev) {
            $d = $ev->detail ? (json_decode($ev->detail, true) ?? []) : [];
            if (!empty($d['out'])) $subbedOff[$ev->team_side][] = (int)$d['out'];
        }
        $redEvents = MatchEvent::find()
            ->where(['fixture_id' => $fixtureId, 'type' => 'red_card'])
            ->andWhere(['not', ['player_id' => null]])
            ->all();
        foreach ($redEvents as $ev) {
            if (isset($redCarded[$ev->team_side])) {
                $redCarded[$ev->team_side][] = (int)$ev->player_id;
            }
        }
        $redCarded['home'] = array_values(array_unique($redCarded['home']));
        $redCarded['away'] = array_values(array_unique($redCarded['away']));

        $phase = strtolower((string)($state->phase ?? ''));
        $isPreKickoff = ((int)$fixture->status === Fixture::STATUS_SCHEDULED) || $phase === '' || $phase === 'not_started';

        // Replay of a finished match must show who STARTED, not who ended it: formation_slot is
        // mutated in place on substitution (no history), so a finished fixture's slots already hold
        // the post-substitution XI even for a minute-0 view. Resolve each slot back to the kickoff
        // player via the match_event substitution trail — see FixtureViewHelper::kickoffSubstitutionMap.
        $isFinished = (int)$fixture->status === Fixture::STATUS_FINISHED;
        $kickoffMap = ['home' => [], 'away' => []];
        if ($isFinished) {
            $kickoffMap['home'] = FixtureViewHelper::kickoffSubstitutionMap($fixtureId, 'home');
            $kickoffMap['away'] = FixtureViewHelper::kickoffSubstitutionMap($fixtureId, 'away');
        }

        $kitPalette = MatchKitService::palette($fixture, $state);
        $buildSide = function(string $side) use ($fixture, $state, $subbedOff, $redCarded, $subEvents, $isPreKickoff, $isFinished, $kickoffMap, $kitPalette) {
            $team = $side === 'home' ? $fixture->homeTeam : $fixture->awayTeam;

            $snapshotFormId = $side === 'home'
                ? $state?->home_formation_id
                : $state?->away_formation_id;

            // Before kickoff, always read current active formation so live pre-match reflects latest manager changes.
            if ($isPreKickoff) {
                $formation = \app\models\Formation::find()
                    ->where(['team_id' => $team->id, 'is_active' => 1])
                    ->orderBy(['updated_at' => SORT_DESC, 'id' => SORT_DESC])
                    ->one();
            } else {
                $formation = $snapshotFormId
                    ? \app\models\Formation::findOne($snapshotFormId)
                    : \app\models\Formation::find()
                        ->where(['team_id' => $team->id, 'is_active' => 1])
                        ->orderBy(['updated_at' => SORT_DESC, 'id' => SORT_DESC])
                        ->one();
            }

            $module = '?';
            if ($formation && preg_match('/(\d-\d-\d(?:-\d)?)/', (string)$formation->name, $m)) {
                $module = $m[1];
            }

            $captainId = $formation ? (int)($formation->captain_player_id ?? 0) : 0;

            $players = [];
            if ($formation) {
                $slots = \app\models\FormationSlot::find()
                    ->with('player')
                    ->where(['formation_id' => $formation->id])
                    ->andWhere(new Expression(PitchZoneHelper::onPitchSql('zone')))
                    ->all();
                foreach ($slots as $slot) {
                    if (!$slot->player) continue;
                    $p = $slot->player;
                    if (isset($kickoffMap[$side][(int) $p->id])) {
                        $kickoffPlayer = Player::findOne($kickoffMap[$side][(int) $p->id]);
                        if ($kickoffPlayer) {
                            $p = $kickoffPlayer;
                        }
                    }
                    if ((int) $p->is_youth === 1) continue;
                    $displayZone = PitchZoneHelper::toLegacyDisplayZone((int) $slot->zone);
                    if (!PitchZoneHelper::isLegacyZone($displayZone) && $displayZone !== PitchZoneHelper::DISPLAY_GK_ZONE) {
                        continue;
                    }
                    $players[] = [
                        // Keep exact display zone (1..63 + 64 GK) for 7x9 render parity with formation/view.
                        'zone'       => $displayZone,
                        'player_id'  => (int)$p->id,
                        'name'       => $p->name,
                        'number'     => (int)$p->number,
                        'position'   => $p->position,
                        'subbed_off' => in_array((int)$p->id, $subbedOff[$side], true),
                        // Sent off stays in the lineup (same pattern as subbed_off above) instead of
                        // vanishing from the payload — a kickoff/roster view still needs to show they
                        // started; the pitch renderer is what decides not to draw them, same as a sub.
                        'red_carded' => in_array((int)$p->id, $redCarded[$side], true),
                        'is_captain' => (int)$p->id === $captainId,
                        'injured'    => (int)$p->injury_weeks > 0,
                    ];
                }
            }

            // A finished match whose saved lineup lost starters (#138): complete the kickoff XI
            // from who actually played, so the replay does not start with 4 players.
            if ($isFinished) {
                $missing = FixtureViewHelper::missingKickoffStarters(
                    (int) $fixture->id, (int) $team->id, $side, $formation,
                    array_column($players, 'player_id'), array_column($players, 'zone')
                );
                foreach ($missing as $row) {
                    $p = $row['player'];
                    $players[] = [
                        'zone'       => $row['zone'],
                        'player_id'  => (int) $p->id,
                        'name'       => $p->name,
                        'number'     => (int) $p->number,
                        'position'   => $p->position,
                        'subbed_off' => in_array((int) $p->id, $subbedOff[$side], true),
                        'red_carded' => in_array((int) $p->id, $redCarded[$side], true),
                        'is_captain' => (int) $p->id === $captainId,
                        'injured'    => (int) $p->injury_weeks > 0,
                    ];
                }
            }

            // Inject incoming players from committed substitution events.
            // Legacy Go events may leave the outgoing player in its slot. Version 1 updates
            // the slot atomically; playerIds prevents this compatibility path duplicating it.
            // Skipped for a finished match's kickoff view above: the slot already shows the
            // starting player there by design, injecting the substitute would duplicate them.
            $playerZones = array_column($players, 'zone', 'player_id');
            $playerIds   = array_column($players, 'player_id');
            foreach (($isFinished ? [] : $subbedOff[$side]) as $outId) {
                $zone = $playerZones[$outId] ?? null;
                if (!$zone) continue;
                // Find the in-player for this substitution event
                foreach ($subEvents as $ev) {
                    if ($ev->team_side !== $side) continue;
                    $d = $ev->detail ? (json_decode($ev->detail, true) ?? []) : [];
                    if ((int)($d['out'] ?? 0) !== $outId) continue;
                    $inId = (int)($d['in'] ?? 0);
                    if (!$inId || in_array($inId, $playerIds, true)) break;
                    $inPlayer = Player::findOne($inId);
                    if (!$inPlayer) break;
                    $players[] = [
                        'zone'       => $zone,
                        'player_id'  => (int)$inPlayer->id,
                        'name'       => $inPlayer->name,
                        'number'     => (int)$inPlayer->number,
                        'position'   => $inPlayer->position,
                        'subbed_off' => false,
                        'red_carded' => in_array($inId, $redCarded[$side], true),
                        'is_captain' => (int)$inPlayer->id === $captainId,
                        'injured'    => (int)$inPlayer->injury_weeks > 0,
                    ];
                    $playerIds[] = $inId;
                    break;
                }
            }

            return [
                'team_name'   => $team->name ?? '?',
                'module'      => $module,
                // Finished snapshots hold the final tactic, not a reliable kickoff tactic.
                'tactic'      => $isFinished ? 'balanced' : (string) ($formation->tactic ?? 'balanced'),
                'color_left'  => $kitPalette[$side]['crest_left'],
                'color_right' => $kitPalette[$side]['crest_right'],
                'kit' => $kitPalette[$side],
                'goalkeeper_kit' => $kitPalette['gk'][$side],
                'players'     => $players,
            ];
        };

        return [
            'success' => true,
            'home'    => $buildSide('home'),
            'away'    => $buildSide('away'),
        ];
    }

    public static function serializeEvent(MatchEvent $event): array
    {
        $detail = $event->detail ? (json_decode($event->detail, true) ?? []) : [];
        $scorerName = isset($detail['scorer_name']) ? (string) $detail['scorer_name'] : null;
        if (($scorerName === null || $scorerName === '') && (int) $event->player_id > 0) {
            $scorerName = (string) (Player::find()
                ->select('name')
                ->where(['id' => (int) $event->player_id])
                ->scalar() ?? '');
        }

        return [
            'id'            => $event->id,
            'minute'        => $event->minute,
            'added_minute'  => (int) $event->added_minute,
            'source_event_id' => $event->source_event_id,
            'type'          => $event->type,
            'team_side'     => $event->team_side,
            'detail'        => $event->detail,
            'suspense_text' => $detail['suspense_text'] ?? null,
            'description'   => isset($detail['description'])
                ? CommentaryTemplateService::harmonizeSuspenseDescription(
                    (string) ($detail['suspense_text'] ?? ''),
                    (string) $detail['description']
                )
                : null,
            'home_score'    => $detail['home_score'] ?? ($detail['home'] ?? null),
            'away_score'    => $detail['away_score'] ?? ($detail['away'] ?? null),
            'home_penalties'=> isset($detail['home_penalties']) ? (int) $detail['home_penalties'] : null,
            'away_penalties'=> isset($detail['away_penalties']) ? (int) $detail['away_penalties'] : null,
            'scorer_name'   => $scorerName ?: null,
            'out_name'      => $detail['out_name'] ?? null,
            'in_name'       => $detail['in_name'] ?? null,
            'sequence_version' => $detail['sequence_version'] ?? null,
            'batch_id' => $detail['batch_id'] ?? null,
            'pair_index' => $detail['pair_index'] ?? null,
            'pairs' => $detail['pairs'] ?? null,
            'in' => $detail['in'] ?? null,
            'sub_out_id' => $detail['out'] ?? null,
            'sub_in' => $detail['sub_in'] ?? null,
            'player_name'   => $detail['player_name'] ?? null,
            'injury_type'   => $detail['injury_type'] ?? null,
            'tactic'        => $detail['tactic'] ?? null,
            'marking'       => $detail['marking'] ?? null,
            'offside_trap'  => $detail['offside_trap'] ?? null,
            'trained_tactic'=> $detail['trained_tactic'] ?? null,
            'kickoff_team'  => $detail['kickoff_team'] ?? null,
            'talent'        => $detail['talent'] ?? null,
            'talent_level'  => isset($detail['talent_level']) ? (int) $detail['talent_level'] : null,
            'weather'       => $detail['weather'] ?? null,
            'field_condition' => $detail['field_condition'] ?? null,
            'spectators'    => $detail['spectators'] ?? null,
        ];
    }

    /**
     * SIP-0137: average freshness of active on-pitch players for a side.
     * Mirrors avgFreshnessForSide() in the Go engine.
     * Returns null when no lineup is available yet.
     */
    public static function avgFreshnessForSide(int $fixtureId, string $side, MatchState $state): ?int
    {
        // SIP-0209 #15: once frozen at full time, use the snapshot so the report
        // does not drift with post-match daily freshness updates.
        $frozen = $side === 'home' ? $state->home_avg_freshness : $state->away_avg_freshness;
        if ($frozen !== null) {
            return (int) $frozen;
        }

        $formationId = $side === 'home' ? $state->home_formation_id : $state->away_formation_id;

        return self::avgFreshnessForFormation($formationId);
    }

    /**
     * SIP-0217 Fase C (§8): avg freshness of a team's ACTIVE formation, for the pre-kickoff
     * value shown before a MatchState exists. Same query as avgFreshnessForSide() (extracted),
     * only the formation source differs (active formation vs match state).
     */
    public static function avgFreshnessForTeamFormation(int $teamId): ?int
    {
        return self::avgFreshnessForFormation(Formation::activeForTeam($teamId)?->id);
    }

    /**
     * Shared on-pitch freshness query. Single source for both callers above.
     */
    private static function avgFreshnessForFormation(?int $formationId): ?int
    {
        if (!$formationId) {
            return null;
        }

        $avg = (float) Yii::$app->db->createCommand(
            'SELECT COALESCE(AVG(p.freshness), -1)
             FROM formation_slot fs
             JOIN player p ON p.id = fs.player_id
             WHERE fs.formation_id = :fid
               AND fs.player_id IS NOT NULL
               AND ' . PitchZoneHelper::onPitchSql('fs.zone') . '',
            [':fid' => (int) $formationId]
        )->queryScalar();

        return $avg < 0 ? null : (int) round($avg);
    }
}
