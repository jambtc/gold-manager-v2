<?php

declare(strict_types=1);

namespace app\components;

use app\models\Fixture;
use app\models\Formation;
use app\models\FormationSlot;
use app\models\MatchState;
use app\models\Player;
use Yii;

final class FormationStrengthHelper
{
    /**
     * Strength shown by the UI. SIP-0215 phase 6: derived from StrengthProfile v2, the
     * same contract the Go match engine scores with — a badge that promised something the
     * engine never used was the whole point of this phase.
     *
     * @param bool $live true = effective strength now (form/freshness/condition applied),
     *                   false = base strength of the XI, readiness aside.
     * @return array{
     *   overall:int, dept:array<string,int>, quadrant:array<string,int>, starters:int,
     *   lane:array<string,array<string,int>>, shot:int, cross:int,
     *   mode:string, version:string, players:array<int,array<string,mixed>>
     * }
     */
    public static function calculate(
        Formation $formation,
        array $slots,
        bool $withStaff = true,
        bool $live = true,
        bool $includeUnavailable = false
    ): array
    {
        $staffProfile = $withStaff ? StaffMatchProfile::forTeamId((int) $formation->team_id) : null;
        // SIP-0215: the match style is a real lever again — it trades one department for
        // another inside the profile, so the badge moves for a reason the engine honours.
        $evaluated = self::engineProfileV2WithSlots(
            $slots,
            $live,
            null,
            $staffProfile,
            (string) ($formation->tactic ?? 'balanced'),
            $includeUnavailable
        );
        $profile = $evaluated['profile'];

        $quadTotals = [];
        $quadCount = [];
        foreach (QuadrantHelper::ALL as $q) {
            $quadTotals[$q] = 0.0;
            $quadCount[$q] = 0;
        }

        $players = [];
        foreach ($evaluated['slots'] as $row) {
            $b = $row['breakdown'];
            $quad = (string) $row['quadrant'];
            if ($quad !== '' && isset($quadTotals[$quad])) {
                $quadTotals[$quad] += (float) $b['score'];
                $quadCount[$quad]++;
            }
            $players[(int) $row['player_id']] = [
                'score' => (int) round((float) $b['score']),
                'base' => (int) round((float) $b['base']),
                'role_fit' => (float) $b['role_fit'],
                'lane_fit' => (float) $b['lane_fit'],
                'experience' => (float) $b['experience'],
                'readiness' => (float) $b['readiness'],
                'staff_multiplier' => (float) $b['staff_multiplier'],
                'lane' => (string) $b['lane'],
                'expected_role' => (string) $b['expected_role'],
                'quadrant' => $quad,
            ];
        }

        $quadrant = [];
        foreach (QuadrantHelper::ALL as $q) {
            $quadrant[$q] = $quadCount[$q] > 0 ? (int) round($quadTotals[$q] / $quadCount[$q]) : 0;
        }

        $lane = [];
        foreach (['def' => 'DF', 'mid' => 'MF', 'att' => 'FW'] as $key => $_role) {
            foreach (['l', 'c', 'r', 'overall'] as $l) {
                $lane[$key][$l] = (int) round((float) ($profile[$key][$l] ?? 0));
            }
        }

        return [
            'overall' => (int) round((float) ($profile['overall'] ?? 0)),
            'dept' => [
                'GK' => (int) round((float) ($profile['gk'] ?? 0)),
                'DF' => (int) round((float) ($profile['def']['overall'] ?? 0)),
                'MF' => (int) round((float) ($profile['mid']['overall'] ?? 0)),
                // Kept for shape compatibility: expectedRoleForZone never yields WG, so
                // this has always been 0 and no view reads it.
                'WG' => 0,
                'FW' => (int) round((float) ($profile['att']['overall'] ?? 0)),
            ],
            'quadrant' => $quadrant,
            'starters' => (int) ($profile['starters'] ?? 0),
            'lane' => $lane,
            'shot' => (int) round((float) ($profile['shot'] ?? 0)),
            'cross' => (int) round((float) ($profile['cross'] ?? 0)),
            'mode' => (string) ($profile['mode'] ?? ($live ? 'live' : 'base')),
            'version' => (string) ($profile['version'] ?? ''),
            'players' => $players,
        ];
    }


    public static function forTeam(int $teamId): array
    {
        $formation = Formation::activeForTeam((int) $teamId);
        if (!$formation) {
            return self::emptyStrength();
        }
        $slots = FormationSlot::find()->with('player')->where(['formation_id' => $formation->id])->all();
        return self::calculate($formation, $slots);
    }

    public static function forTeamLive(int $teamId): array
    {
        return self::toLiveShape(self::forTeam($teamId));
    }

    public static function forFormationId(
        ?int $formationId,
        ?int $fallbackTeamId = null,
        bool $live = true,
        bool $includeUnavailable = false
    ): array
    {
        $formation = $formationId ? Formation::findOne($formationId) : null;
        if (!$formation && $fallbackTeamId) {
            return self::forTeam($fallbackTeamId);
        }

        if (!$formation) {
            return self::emptyStrength();
        }

        $slots = FormationSlot::find()
            ->with('player')
            ->where(['formation_id' => $formation->id])
            ->all();

        return self::calculate($formation, $slots, true, $live, $includeUnavailable);
    }

    public static function forFixtureSide(Fixture $fixture, ?MatchState $state, string $side): array
    {
        $side = $side === 'away' ? 'away' : 'home';
        $teamId = $side === 'home'
            ? (int) $fixture->home_team_id
            : (int) $fixture->away_team_id;
        $snapshotFormationId = $state
            ? (int) ($side === 'home' ? $state->home_formation_id : $state->away_formation_id)
            : 0;

        if ((int) $fixture->status === Fixture::STATUS_SCHEDULED) {
            return self::forTeam($teamId);
        }

        if ($state && (int) $fixture->status === Fixture::STATUS_FINISHED) {
            $payload = $side === 'home'
                ? $state->home_strength_profile
                : $state->away_strength_profile;
            if (is_string($payload) && $payload !== '') {
                try {
                    $profile = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
                    if (is_array($profile)) {
                        return self::fromEngineProfileV2($profile, 'kickoff');
                    }
                } catch (\JsonException) {
                    // Old/corrupt snapshots fall back to the immutable formation.
                }
            }
        }

        if ($snapshotFormationId > 0) {
            $strength = self::forFormationId($snapshotFormationId, $teamId, true, true);
            if ((int) $fixture->status === Fixture::STATUS_FINISHED) {
                $strength['mode'] = 'legacy_snapshot_estimate';
            }
            return $strength;
        }

        return self::forTeam($teamId);
    }

    public static function forFixtureSideLive(Fixture $fixture, ?MatchState $state, string $side): array
    {
        return self::toLiveShape(self::forFixtureSide($fixture, $state, $side));
    }

    public static function toLiveShape(array $s): array
    {
        $d = $s['dept'] ?? [];
        return [
            'po'  => (int) ($d['GK'] ?? 0),
            'def' => (int) ($d['DF'] ?? 0),
            'mid' => (int) ($d['MF'] ?? 0),
            'att' => (int) ($d['FW'] ?? 0),
            'ovr' => (int) ($s['overall'] ?? 0),
            'mode' => (string) ($s['mode'] ?? 'live'),
            'version' => (string) ($s['version'] ?? ''),
        ];
    }

    public static function strengthTitle(array $strength): string
    {
        return match ((string) ($strength['mode'] ?? 'live')) {
            'kickoff' => Yii::t('app', 'Strength at kickoff - frozen match engine value'),
            'legacy_snapshot_estimate' => Yii::t('app', 'Historical strength estimate - kickoff profile unavailable'),
            default => Yii::t('app', 'Effective strength (live) — match engine value'),
        };
    }

    private static function emptyStrength(): array
    {
        $lane = ['l' => 0, 'c' => 0, 'r' => 0, 'overall' => 0];

        return [
            'overall' => 0,
            'dept' => ['GK' => 0, 'DF' => 0, 'MF' => 0, 'WG' => 0, 'FW' => 0],
            'quadrant' => [],
            'starters' => 0,
            'lane' => ['def' => $lane, 'mid' => $lane, 'att' => $lane],
            'shot' => 0,
            'cross' => 0,
            'mode' => 'live',
            'version' => '',
            'players' => [],
        ];
    }

    /**
     * Convert the shared engine payload into the stable UI contract.
     *
     * @param array<string,mixed> $profile
     * @return array<string,mixed>
     */
    public static function fromEngineProfileV2(array $profile, ?string $mode = null): array
    {
        $lane = [];
        foreach (['def', 'mid', 'att'] as $line) {
            foreach (['l', 'c', 'r', 'overall'] as $key) {
                $lane[$line][$key] = (int) round((float) ($profile[$line][$key] ?? 0));
            }
        }

        return [
            'overall' => (int) round((float) ($profile['overall'] ?? 0)),
            'dept' => [
                'GK' => (int) round((float) ($profile['gk'] ?? 0)),
                'DF' => $lane['def']['overall'],
                'MF' => $lane['mid']['overall'],
                'WG' => 0,
                'FW' => $lane['att']['overall'],
            ],
            'quadrant' => [],
            'starters' => (int) ($profile['starters'] ?? 0),
            'lane' => $lane,
            'shot' => (int) round((float) ($profile['shot'] ?? 0)),
            'cross' => (int) round((float) ($profile['cross'] ?? 0)),
            'mode' => $mode ?? (string) ($profile['mode'] ?? 'live'),
            'version' => (string) ($profile['version'] ?? ''),
            'players' => [],
        ];
    }

    /**
     * Build StrengthProfile v2 from normalized formation slots.
     *
     * @param FormationSlot[] $slots
     * @param array<int,array{quadrant_bonus:float,cell_bonus:float}>|null $experienceByPlayer
     * @return array<string,mixed>
     */
    public static function engineProfileV2(
        array $slots,
        bool $live = true,
        ?array $experienceByPlayer = null,
        ?array $staffProfile = null,
        string $style = 'balanced',
        bool $includeUnavailable = false
    ): array {
        return self::engineProfileV2WithSlots(
            $slots,
            $live,
            $experienceByPlayer,
            $staffProfile,
            $style,
            $includeUnavailable
        )['profile'];
    }

    /**
     * Same profile as engineProfileV2(), plus the per-slot detail behind it.
     *
     * The UI needs the per-player numbers (quadrant map, tooltips) and must not re-derive
     * them with a second formula: both come from StrengthProfileV2 (SIP-0215 phase 6).
     *
     * @return array{profile:array<string,mixed>, slots:array<int,array<string,mixed>>}
     */
    public static function engineProfileV2WithSlots(
        array $slots,
        bool $live = true,
        ?array $experienceByPlayer = null,
        ?array $staffProfile = null,
        string $style = 'balanced',
        bool $includeUnavailable = false
    ): array {
        $normalized = [];
        $assignments = [];

        foreach ($slots as $slot) {
            $player = $slot->player;
            if (!$player || (!$includeUnavailable && !self::isAvailable($player))) {
                continue;
            }

            $zone = PitchZoneHelper::normalizeToCurrent((int) $slot->zone);
            if (!PitchZoneHelper::isCurrentZone($zone)) {
                continue;
            }
            $playerId = (int) $player->id;
            $displayZone = PitchZoneHelper::toLegacyDisplayZone($zone);
            $assignments[$playerId] = [
                'quadrant' => QuadrantHelper::zoneToQuadrant($zone),
                'display_zone' => $displayZone,
            ];
            $normalized[] = [
                'player_id' => $playerId,
                'player_role' => (string) $player->position,
                'expected_role' => self::expectedRoleForZone($zone),
                'lane' => PitchZoneHelper::laneCode($zone),
                'foot' => (string) ($player->foot ?? ''),
                'skills' => [
                    'po' => (float) $player->skill_po,
                    'df' => (float) $player->skill_df,
                    'cn' => (float) $player->skill_cn,
                    'pa' => (float) $player->skill_pa,
                    'rg' => (float) $player->skill_rg,
                    'cr' => (float) $player->skill_cr,
                    'tc' => (float) $player->skill_tc,
                    'tr' => (float) $player->skill_tr,
                ],
                'form' => (float) $player->form,
                'freshness' => (float) $player->freshness,
                'condition' => (float) $player->condition,
            ];
        }

        if ($experienceByPlayer === null) {
            $experienceByPlayer = (new PlayerExperienceService())->getBonusMapForAssignments($assignments);
        }

        $detail = [];
        foreach ($normalized as &$slot) {
            $playerId = (int) $slot['player_id'];
            $bonus = $experienceByPlayer[$playerId] ?? [];
            $slot['quadrant_bonus'] = (float) ($bonus['quadrant_bonus'] ?? 0.0);
            $slot['cell_bonus'] = (float) ($bonus['cell_bonus'] ?? 0.0);
            unset($slot['player_id']);

            $detail[] = [
                'player_id' => $playerId,
                'quadrant' => (string) ($assignments[$playerId]['quadrant'] ?? ''),
                'display_zone' => (int) ($assignments[$playerId]['display_zone'] ?? 0),
                'breakdown' => StrengthProfileV2::slotBreakdown($slot, $live, $staffProfile, $style),
            ];
        }
        unset($slot);

        return [
            'profile' => StrengthProfileV2::evaluate($normalized, $live, $staffProfile, $style),
            'slots' => $detail,
        ];
    }

    public static function expectedRoleForZone(int $zone): string
    {
        $coords = PitchZoneHelper::coords($zone);
        if ($coords['is_gk']) {
            return 'GK';
        }

        $row = $coords['row'];
        if ($row >= 2 && $row <= 4) {
            return 'DF';
        }
        if ($row >= 8 && $row <= 10) {
            return 'FW';
        }

        return 'MF';
    }

    public static function isAvailable(Player $player): bool
    {
        return (int) ($player->injury_weeks ?? 0) <= 0 && (int) ($player->suspended_matches ?? 0) <= 0;
    }

    /**
     * Issue #151: whether a goalkeeper stands in the goal zone (10 or 64). Without one the engine
     * puts the best saver in goal at kick-off; Tactics only warns about it.
     *
     * @param FormationSlot[] $slots with the player relation
     */
    public static function hasKeeperInGoal(array $slots): bool
    {
        foreach ($slots as $slot) {
            if (!PitchZoneHelper::isGoalkeeperZone((int) $slot->zone)) {
                continue;
            }
            $player = $slot->player;
            if ($player !== null && strtoupper((string) $player->position) === 'GK') {
                return true;
            }
        }
        return false;
    }


}
