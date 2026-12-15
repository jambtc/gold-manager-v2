<?php

declare(strict_types=1);

namespace app\components;

use app\models\Fixture;
use app\models\FixtureOpponentAnalysis;
use app\components\FormationAutoHelper;
use app\models\Formation;
use app\models\FormationSlot;
use app\models\MatchState;
use app\models\Staff;
use app\models\Team;
use Yii;

final class OpponentAnalysisService
{
    /** Smaller rating differences between sides are not worth a tactical recommendation. */
    private const CLEAR_SIDE_GAP = 3;

    private function __construct()
    {
    }

    public static function isRequestWindowOpen(Fixture $fixture, ?int $now = null): bool
    {
        $now ??= time();

        return (int) $fixture->status === Fixture::STATUS_SCHEDULED
            && (int) $fixture->match_date > $now;
    }

    /**
     * @return array{
     *   side:string,
     *   available:bool,
     *   team_id:int,
     *   team_name:string,
     *   analyst:array<string,mixed>,
     *   formation:array<string,mixed>,
     *   strength:array<string,mixed>,
     *   lineup:array<int,array<string,mixed>>,
     *   special_roles:array<string,array<string,mixed>|null>,
     *   strengths:array<int,string>,
     *   weaknesses:array<int,string>,
     *   summary:string,
     *   recent_formations:array<int,array<string,mixed>>,
     *   llm:array<string,mixed>
     * }
     */
    public static function build(Fixture $fixture, string $side, bool $askAi = false, ?Team $analystTeam = null, ?string $lang = null): array
    {
        $side = $side === 'away' ? 'away' : 'home';
        $team = self::resolveTeam($fixture, $side);
        $analyst = self::resolveAnalyst($analystTeam ?? $team);
        $coach = self::resolveHeadCoach($team);
        $lang = self::normalizeLanguage($lang ?? (string) (Yii::$app->language ?? 'it-IT'));
        $formation = self::resolveFormation($fixture, $side, $team);
        $slots = $formation
            ? self::loadSlots($formation)
            : [];

        $strength = $formation && !empty($slots)
            ? FormationStrengthHelper::calculate($formation, $slots)
            : self::fallbackStrength($team);

        $lineup = self::buildLineup($slots);
        $specialRoles = self::buildSpecialRoles($formation);
        $module = self::detectModule($formation, $lineup);
        $detailTier = self::detailTier((int) ($analyst?->efficiency ?? 0));
        $recentFormations = self::buildRecentFormations($fixture, $team, $detailTier);

        $formationInfo = [
            'id' => $formation ? (int) $formation->id : 0,
            'name' => $formation ? (string) $formation->name : Yii::t('app', 'No active formation'),
            'module' => $module,
            'tactic' => self::tacticLabel((string) ($formation?->tactic ?? 'balanced')),
            'marking' => self::markingLabel((string) ($formation?->marking ?? 'zone')),
            'offside_trap' => (int) ($formation?->offside_trap ?? 0) > 0 ? Yii::t('app', 'Yes') : Yii::t('app', 'No'),
            'trained_tactic' => self::trainedTacticLabel((string) ($formation?->trained_tactic ?? '')),
            'effort_level' => (int) ($formation?->effort_level ?? 50),
            'detail_tier' => $detailTier,
        ];

        $strengths = self::buildStrengthNotes($strength, $formationInfo, $lineup, $specialRoles, $detailTier);
        $weaknesses = self::buildWeaknessNotes($strength, $formationInfo, $lineup, $detailTier);
        $summary = self::buildSummary($team, $analyst, $formationInfo, $strength, $strengths, $weaknesses);

        $llm = [
            'enabled' => false,
            'requested' => $askAi,
            'status' => 'disabled',
            'model' => LlmConfig::model(),
            'summary' => '',
            'strengths' => [],
            'weaknesses' => [],
            'counter_measures' => [],
            'danger_players' => [],
            'coach_read' => [],
            'lineup_rationale' => [],
        ];

        // SIP-0216: the opponent-specific formation suggestions are an AI deliverable,
        // not a page-load freebie. Tier still caps how many are returned (buildBestLineup).
        $bestLineup = $askAi
            ? self::buildBestLineup($analystTeam, $strength, $detailTier, $lang)
            : ['tier' => $detailTier, 'recommendations' => []];

        if ($askAi) {
            // Deterministic maths picks the formations, the LLM only explains them
            // (SIP-0216 option 1: same anti-hallucination policy as scout/post-match).
            $llm = self::askAi(
                $team,
                $analyst,
                $formationInfo,
                $strength,
                $lineup,
                $specialRoles,
                $detailTier,
                $lang,
                $bestLineup,
                $coach,
                $recentFormations
            );
        }

        return [
            'side' => $side,
            'available' => true,
            'team_id' => (int) $team->id,
            'team_name' => (string) $team->name,
            'analyst' => [
                'name' => $analyst ? (string) $analyst->name : '',
                'role' => $analyst ? (string) $analyst->role : '',
                'ability' => (int) ($analyst?->ability ?? 0),
                'experience' => (int) ($analyst?->experience ?? 0),
                'motivation' => (int) ($analyst?->motivation ?? 0),
                'efficiency' => (int) ($analyst?->efficiency ?? 0),
                'detail_tier' => $detailTier,
                'present' => $analyst !== null,
            ],
            'coach' => [
                'name' => $coach ? (string) $coach->name : '',
                'style' => $coach ? (string) ($coach->playing_style ?? '') : '',
                'trait' => $coach ? (string) ($coach->trait ?? '') : '',
                'ability' => (int) ($coach?->ability ?? 0),
                'experience' => (int) ($coach?->experience ?? 0),
                'efficiency' => (int) ($coach?->efficiency ?? 0),
                'present' => $coach !== null,
            ],
            'formation' => $formationInfo,
            'strength' => $strength,
            'lineup' => $lineup,
            'special_roles' => $specialRoles,
            'strengths' => $strengths,
            'weaknesses' => $weaknesses,
            'summary' => $summary,
            'recent_formations' => $recentFormations,
            'llm' => $llm,
            'best_lineup' => $bestLineup,
        ];
    }

    private static function resolveTeam(Fixture $fixture, string $side): Team
    {
        return $side === 'away' ? $fixture->awayTeam : $fixture->homeTeam;
    }

    private static function resolveAnalyst(Team $team): ?Staff
    {
        return Staff::findOne(['team_id' => $team->id, 'role' => Staff::ROLE_MATCH_ANALYST]);
    }

    /**
     * The OPPONENT's head coach — the man on the touchline, not our analyst.
     *
     * Since SIP-0105 he is the one who decides when a CPU side chases a game or shuts it
     * down, so scouting him is scouting the second half.
     */
    private static function resolveHeadCoach(Team $team): ?Staff
    {
        return Staff::find()
            ->where(['team_id' => $team->id, 'role' => Staff::ROLE_HEAD_COACH])
            ->orderBy(['efficiency' => SORT_DESC])
            ->one();
    }

    private static function resolveFormation(Fixture $fixture, string $side, Team $team): ?Formation
    {
        $state = MatchState::findOne(['fixture_id' => $fixture->id]);
        $formationId = null;
        if ($state) {
            $formationId = $side === 'away'
                ? (int) ($state->away_formation_id ?? 0)
                : (int) ($state->home_formation_id ?? 0);
        }

        if ($formationId > 0) {
            $formation = self::loadFormation($formationId, $team->id);
            if ($formation) {
                return $formation;
            }
        }

        $formation = Formation::find()
            ->with(['slots.player', 'captainPlayer', 'penaltyPlayer', 'freekickPlayer', 'cornerPlayer'])
            ->where(['team_id' => $team->id, 'is_active' => 1])
            ->orderBy(['updated_at' => SORT_DESC, 'id' => SORT_DESC])
            ->one();

        if ($formation) {
            return $formation;
        }

        return Formation::find()
            ->with(['slots.player', 'captainPlayer', 'penaltyPlayer', 'freekickPlayer', 'cornerPlayer'])
            ->where(['team_id' => $team->id])
            ->orderBy(['is_active' => SORT_DESC, 'updated_at' => SORT_DESC, 'id' => SORT_DESC])
            ->one();
    }

    private static function loadFormation(int $formationId, int $teamId): ?Formation
    {
        return Formation::find()
            ->with(['slots.player', 'captainPlayer', 'penaltyPlayer', 'freekickPlayer', 'cornerPlayer'])
            ->where(['id' => $formationId, 'team_id' => $teamId])
            ->one();
    }

    /**
     * @return FormationSlot[]
     */
    private static function loadSlots(Formation $formation): array
    {
        if ($formation->isRelationPopulated('slots')) {
            return array_values(array_filter(
                $formation->slots,
                static fn(FormationSlot $slot): bool => $slot->player !== null
                    && (int) $slot->player->is_youth === 0
                    && PitchZoneHelper::isOnPitch((int) $slot->zone)
            ));
        }

        return FormationSlot::find()
            ->with('player')
            ->where(['formation_id' => $formation->id])
            ->orderBy(['zone' => SORT_ASC, 'id' => SORT_ASC])
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function buildLineup(array $slots): array
    {
        $lineup = [];
        foreach ($slots as $slot) {
            if (!$slot instanceof FormationSlot || !$slot->player) {
                continue;
            }
            $zone = PitchZoneHelper::normalizeToCurrent((int) $slot->zone);
            if (!PitchZoneHelper::isCurrentZone($zone) && $zone !== PitchZoneHelper::GK_ZONE) {
                continue;
            }
            $player = $slot->player;
            $lineup[] = [
                'zone' => $zone,
                'row' => PitchZoneHelper::row($zone),
                'lane' => PitchZoneHelper::coords($zone)['lane'],
                'name' => (string) $player->name,
                'position' => strtoupper((string) $player->position),
                'ovr' => (int) round($player->getOverallForPosition($zone)),
                'natural_ovr' => (int) round($player->getNaturalOverall()),
            ];
        }

        usort($lineup, static function (array $a, array $b): int {
            if ((int) $a['zone'] !== (int) $b['zone']) {
                return (int) $a['zone'] <=> (int) $b['zone'];
            }
            return strcmp((string) $a['name'], (string) $b['name']);
        });

        return $lineup;
    }

    /**
     * @return array<string, array<string, mixed>|null>
     */
    private static function buildSpecialRoles(?Formation $formation): array
    {
        if (!$formation) {
            return [
                'captain' => null,
                'penalty' => null,
                'freekick' => null,
                'corner' => null,
            ];
        }

        $roleHelper = new FormationRoleHelper();
        $resolved = $roleHelper->resolveRolePlayers($formation);

        $build = static function (string $role, array $data): ?array {
            $player = $data['effective_player'] ?? null;
            if (!$player) {
                return null;
            }
            return [
                'name' => (string) $player->name,
                'position' => strtoupper((string) $player->position),
                'is_auto' => (bool) ($data['is_auto'] ?? false),
            ];
        };

        return [
            'captain' => $build(FormationRoleHelper::ROLE_CAPTAIN, $resolved[FormationRoleHelper::ROLE_CAPTAIN] ?? []),
            'penalty' => $build(FormationRoleHelper::ROLE_PENALTY, $resolved[FormationRoleHelper::ROLE_PENALTY] ?? []),
            'freekick' => $build(FormationRoleHelper::ROLE_FREEKICK, $resolved[FormationRoleHelper::ROLE_FREEKICK] ?? []),
            'corner' => $build(FormationRoleHelper::ROLE_CORNER, $resolved[FormationRoleHelper::ROLE_CORNER] ?? []),
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $lineup
     */
    private static function detectModule(?Formation $formation, array $lineup): string
    {
        if ($formation) {
            if (preg_match('/\b(4-2-3-1|4-4-2|4-3-3|3-5-2|5-3-2)\b/', (string) $formation->name, $m)) {
                return $m[1];
            }
        }

        $counts = ['DF' => 0, 'MF' => 0, 'FW' => 0];
        foreach ($lineup as $row) {
            $pos = strtoupper((string) ($row['position'] ?? ''));
            if (isset($counts[$pos])) {
                $counts[$pos]++;
            }
        }

        if (($counts['DF'] + $counts['MF'] + $counts['FW']) <= 0) {
            return '—';
        }

        $shape = $counts['DF'] . '-' . $counts['MF'] . '-' . $counts['FW'];
        return match ($shape) {
            '4-4-2' => '4-4-2',
            '4-3-3' => '4-3-3',
            '3-5-2' => '3-5-2',
            '5-3-2' => '5-3-2',
            '4-5-1' => '4-2-3-1',
            default => $shape,
        };
    }

    /**
     * @param array<string, mixed> $strength
     * @param array<string, mixed> $formationInfo
     * @param array<int, array<string, mixed>> $lineup
     * @param array<string, array<string, mixed>|null> $specialRoles
     * @return string[]
     */
    private static function buildStrengthNotes(array $strength, array $formationInfo, array $lineup, array $specialRoles, int $detailTier): array
    {
        $notes = [];
        $dept = self::departments($strength);
        if ($dept !== []) {
            arsort($dept);
            $notes[] = Yii::t('app', '{line} line is the strongest.', [
                'line' => self::lineLabel((string) array_key_first($dept)),
            ]);
        }

        if (($formationInfo['tactic'] ?? '') === Yii::t('app', 'Defensive')) {
            $notes[] = Yii::t('app', 'Compact shape, low risk in transition.');
        } elseif (($formationInfo['tactic'] ?? '') === Yii::t('app', 'Offensive')) {
            $notes[] = Yii::t('app', 'High pressure and more men ahead of the ball.');
        }

        if ($detailTier >= 2) {
            foreach ($specialRoles as $role => $info) {
                if (!is_array($info) || empty($info['name'])) {
                    continue;
                }
                $notes[] = Yii::t('app', '{role}: {name}.', [
                    'role' => ucfirst((string) $role),
                    'name' => (string) $info['name'],
                ]);
            }
        }

        if (empty($notes)) {
            $notes[] = Yii::t('app', 'Basic opponent structure available.');
        }

        return array_slice(array_values(array_unique($notes)), 0, 5);
    }

    /**
     * @param array<string, mixed> $strength
     * @param array<string, mixed> $formationInfo
     * @param array<int, array<string, mixed>> $lineup
     * @return string[]
     */
    private static function buildWeaknessNotes(array $strength, array $formationInfo, array $lineup, int $detailTier): array
    {
        $notes = [];
        $dept = self::departments($strength);
        if ($dept !== []) {
            asort($dept);
            $notes[] = Yii::t('app', '{line} line is the most exposed.', [
                'line' => self::lineLabel((string) array_key_first($dept)),
            ]);
        }

        $tactic = (string) ($formationInfo['tactic'] ?? '');
        $marking = (string) ($formationInfo['marking'] ?? '');
        $offside = (string) ($formationInfo['offside_trap'] ?? '');

        if ($tactic === Yii::t('app', 'Offensive') && ($dept['FW'] ?? 0) < 60) {
            $notes[] = Yii::t('app', 'Attack volume may leave gaps behind the ball.');
        }
        if ($marking === Yii::t('app', 'Man marking') && $detailTier >= 1) {
            $notes[] = Yii::t('app', 'Man marking can be pulled out of shape.');
        }
        if ($offside === Yii::t('app', 'Yes') && ($dept['DF'] ?? 0) < 60) {
            $notes[] = Yii::t('app', 'Offside trap is risky with a weak back line.');
        }

        if ($detailTier >= 3) {
            $keyPlayer = null;
            foreach ($lineup as $item) {
                if (!is_array($item) || empty($item['name'])) {
                    continue;
                }
                if ($keyPlayer === null || (int) ($item['ovr'] ?? 0) > (int) ($keyPlayer['ovr'] ?? 0)) {
                    $keyPlayer = $item;
                }
            }
            if (is_array($keyPlayer) && !empty($keyPlayer['name'])) {
                $notes[] = Yii::t('app', '{name} is a key player to monitor.', [
                    'name' => (string) $keyPlayer['name'],
                ]);
            }
        }

        if (empty($notes)) {
            $notes[] = Yii::t('app', 'No obvious weakness detected from the available data.');
        }

        return array_slice(array_values(array_unique($notes)), 0, 5);
    }

    /**
     * @param array<string, mixed> $strength
     * @param array<string, mixed> $formationInfo
     * @param array<string, array<string, mixed>|null> $specialRoles
     * @param string[] $strengths
     * @param string[] $weaknesses
     */
    private static function buildSummary(Team $team, ?Staff $analyst, array $formationInfo, array $strength, array $strengths, array $weaknesses): string
    {
        $summary = Yii::t('app', '{team} likely uses {module} with {tactic}, {marking} and effort {effort}.', [
            'team' => (string) $team->name,
            'module' => (string) ($formationInfo['module'] ?? '—'),
            'tactic' => (string) ($formationInfo['tactic'] ?? 'balanced'),
            'marking' => (string) ($formationInfo['marking'] ?? 'zone'),
            'effort' => (int) ($formationInfo['effort_level'] ?? 50),
        ]);

        if (!empty($strengths)) {
            $items = implode(', ', array_map(fn(string $s) => rtrim($s, '.'), $strengths));
            $summary .= ' ' . Yii::t('app', 'Strong points: {items}.', ['items' => $items]);
        }
        if (!empty($weaknesses)) {
            $items = implode(', ', array_map(fn(string $s) => rtrim($s, '.'), $weaknesses));
            $summary .= ' ' . Yii::t('app', 'Watch out for: {items}.', ['items' => $items]);
        }

        return trim($summary);
    }

    /**
     * Compute the best lineup recommendations for the user's team vs this opponent.
     * Returns empty array when tier=0 or no user team.
     *
     * @param array{dept?:array<string,int>} $opponentStrength
     * @return array{tier:int, recommendations:array}
     */
    private static function buildBestLineup(?Team $userTeam, array $opponentStrength, int $tier, string $lang = 'it-IT'): array
    {
        if ($tier <= 0 || !$userTeam) {
            return ['tier' => $tier, 'recommendations' => []];
        }

        $ranking = (new FormationAutoHelper())->findBestFormation($userTeam, false, $opponentStrength)['ranking'];
        $count = min($tier, 3);
        $top = array_slice($ranking, 0, $count);

        // Translate with the caller's language rather than the ambient one: these labels
        // are built inside a queue job, where Yii::$app->language is the process default.
        $tacticLabels = [
            'ultra_defensive' => Yii::t('app', 'Ultra Defensive', [], $lang),
            'very_defensive'  => Yii::t('app', 'Very Defensive', [], $lang),
            'defensive'       => Yii::t('app', 'Defensive', [], $lang),
            'balanced'        => Yii::t('app', 'Balanced', [], $lang),
            'offensive'       => Yii::t('app', 'Offensive', [], $lang),
            'very_offensive'  => Yii::t('app', 'Very Offensive', [], $lang),
            'ultra_offensive' => Yii::t('app', 'Ultra Offensive', [], $lang),
            'all_out_attack'  => Yii::t('app', 'All-Out Attack', [], $lang),
        ];

        $recommendations = [];
        foreach ($top as $r) {
            $module  = (string) ($r['module'] ?? '4-4-2');
            $tactic  = (string) ($r['tactic'] ?? 'balanced');
            $focus   = (string) ($r['focus'] ?? '');
            $score   = (float) ($r['score'] ?? 0);
            $dept    = (array) ($r['strength']['dept'] ?? []);
            $oppDept = (array) ($opponentStrength['dept'] ?? []);

            $myAtt  = (int) ($dept['FW'] ?? 0);
            $oppDef = (int) ($oppDept['DF'] ?? 0);
            $myDef  = (int) ($dept['DF'] ?? 0);
            $oppAtt = (int) ($oppDept['FW'] ?? 0);

            $recommendations[] = [
                'module'       => $module,
                'module_name'  => (string) ($r['module_name'] ?? $module),
                'tactic'       => $tactic,
                'tactic_label' => $tacticLabels[$tactic] ?? $tactic,
                'focus'        => $focus,
                'score'        => $score,
                'my_att'       => $myAtt,
                'my_def'       => $myDef,
                'opp_att'      => $oppAtt,
                'opp_def'      => $oppDef,
            ];
        }

        return ['tier' => $tier, 'recommendations' => $recommendations];
    }

    private static function fallbackStrength(Team $team): array
    {
        return FormationStrengthHelper::forTeam((int) $team->id);
    }

    private static function detailTier(int $efficiency): int
    {
        return Staff::efficiencyTier($efficiency);
    }

    private static function recentFormationLimit(int $detailTier): int
    {
        return match (true) {
            $detailTier <= 0 => 0,
            $detailTier === 1 => 1,
            $detailTier === 2 => 2,
            $detailTier === 3 => 3,
            default => 5,
        };
    }

    /**
     * Last senior formations actually used by the opponent, newest first.
     *
     * Formation ids come from match_state, therefore each item describes the immutable
     * kickoff snapshot. The current active formation is deliberately ignored: CPU and human
     * managers may change it after a match and that must not rewrite scouting history.
     *
     * @return array<int,array{
     *   fixture_id:int,match_date:int,opponent:string,venue:string,module:string,
     *   goals_for:int,goals_against:int
     * }>
     */
    private static function buildRecentFormations(Fixture $fixture, Team $team, int $detailTier): array
    {
        $limit = self::recentFormationLimit($detailTier);
        if ($limit <= 0) {
            return [];
        }

        $rows = Yii::$app->db->createCommand(
            'SELECT fx.id AS fixture_id,
                    fx.match_date,
                    fx.home_team_id,
                    fx.away_team_id,
                    fx.home_score,
                    fx.away_score,
                    CASE WHEN fx.home_team_id = :team_id
                         THEN ms.home_formation_id ELSE ms.away_formation_id END AS formation_id,
                    CASE WHEN fx.home_team_id = :team_id
                         THEN away_team.name ELSE home_team.name END AS opponent
             FROM {{%fixture}} fx
             INNER JOIN {{%match_state}} ms ON ms.fixture_id = fx.id
             INNER JOIN {{%competition}} competition ON competition.id = fx.competition_id
             INNER JOIN {{%team}} home_team ON home_team.id = fx.home_team_id
             INNER JOIN {{%team}} away_team ON away_team.id = fx.away_team_id
             WHERE fx.status = :finished
               AND fx.id <> :fixture_id
               AND fx.match_date < :match_date
               AND (fx.home_team_id = :team_id OR fx.away_team_id = :team_id)
               AND COALESCE(competition.type, \'\') <> :youth_type
               AND ((fx.home_team_id = :team_id AND ms.home_formation_id IS NOT NULL)
                    OR (fx.away_team_id = :team_id AND ms.away_formation_id IS NOT NULL))
             ORDER BY fx.match_date DESC, fx.id DESC
             LIMIT ' . $limit,
            [
                ':team_id' => (int) $team->id,
                ':finished' => Fixture::STATUS_FINISHED,
                ':fixture_id' => (int) $fixture->id,
                ':match_date' => (int) $fixture->match_date,
                ':youth_type' => 'youth',
            ]
        )->queryAll();

        if ($rows === []) {
            return [];
        }

        $formationIds = array_values(array_unique(array_filter(array_map(
            static fn(array $row): int => (int) ($row['formation_id'] ?? 0),
            $rows
        ))));
        /** @var array<int,Formation> $formations */
        $formations = Formation::find()
            ->where(['id' => $formationIds, 'team_id' => (int) $team->id, 'is_youth' => 0])
            ->indexBy('id')
            ->all();

        $history = [];
        foreach ($rows as $row) {
            $formation = $formations[(int) ($row['formation_id'] ?? 0)] ?? null;
            if (!$formation) {
                continue;
            }

            $wasHome = (int) $row['home_team_id'] === (int) $team->id;
            $history[] = [
                'fixture_id' => (int) $row['fixture_id'],
                'match_date' => (int) $row['match_date'],
                'opponent' => (string) $row['opponent'],
                'venue' => $wasHome ? 'home' : 'away',
                'module' => FormationAutoHelper::detectModule($formation),
                'goals_for' => (int) ($wasHome ? $row['home_score'] : $row['away_score']),
                'goals_against' => (int) ($wasHome ? $row['away_score'] : $row['home_score']),
            ];
        }

        return array_slice($history, 0, $limit);
    }

    private static function lineLabel(string $role, ?string $lang = null): string
    {
        return match ($role) {
            'GK' => Yii::t('app', 'Goalkeeper', [], $lang),
            'DF' => Yii::t('app', 'Defense', [], $lang),
            'MF' => Yii::t('app', 'Midfield', [], $lang),
            'FW' => Yii::t('app', 'Attack', [], $lang),
            default => strtoupper($role),
        };
    }

    private static function sideLabel(string $side, string $lang): string
    {
        return match ($side) {
            'l' => Yii::t('app', 'left side', [], $lang),
            'r' => Yii::t('app', 'right side', [], $lang),
            default => Yii::t('app', 'centre', [], $lang),
        };
    }

    /**
     * @param string[] $sides
     */
    private static function sideList(array $sides, string $lang): string
    {
        return implode(', ', array_map(static fn(string $side): string => self::sideLabel($side, $lang), $sides));
    }

    /**
     * Rated departments only. The profile also carries a WG entry that is always 0 and would
     * otherwise be reported as the weakest line of every team.
     *
     * @param array<string, mixed> $strength
     * @return array<string, int>
     */
    private static function departments(array $strength): array
    {
        $dept = array_intersect_key((array) ($strength['dept'] ?? []), array_flip(['GK', 'DF', 'MF', 'FW']));

        return array_filter(array_map('intval', $dept));
    }

    /**
     * The rated facts of the report. They are written here and never by the model: even when
     * handed the right conclusion, it kept advising to attack the opponent's strongest flank.
     * The lane values are the ones the match engine uses.
     *
     * @param array<string, mixed> $strength
     * @return array{strengths: string[], weaknesses: string[], zones: string[]}
     */
    private static function buildFindings(array $strength, string $lang): array
    {
        $findings = ['strengths' => [], 'weaknesses' => [], 'zones' => []];

        $dept = self::departments($strength);
        if ($dept !== [] && min($dept) < max($dept)) {
            arsort($dept);
            $findings['strengths'][] = Yii::t('app', 'Strongest department: {line} ({score}).', [
                'line' => self::lineLabel((string) array_key_first($dept), $lang),
                'score' => max($dept),
            ], $lang);
            $findings['weaknesses'][] = Yii::t('app', 'Weakest department: {line} ({score}).', [
                'line' => self::lineLabel((string) array_key_last($dept), $lang),
                'score' => min($dept),
            ], $lang);
        }

        // Teams face each other: their left is our right.
        $mirror = ['l' => 'r', 'c' => 'c', 'r' => 'l'];
        foreach (['def' => 'DF', 'mid' => 'MF', 'att' => 'FW'] as $band => $role) {
            $sides = array_intersect_key((array) ($strength['lane'][$band] ?? []), $mirror);
            $sides = array_map('intval', $sides);
            if (count($sides) !== 3 || min($sides) <= 0 || max($sides) - min($sides) < self::CLEAR_SIDE_GAP) {
                continue;
            }
            $strongest = array_keys($sides, max($sides), true);
            $weakest = array_keys($sides, min($sides), true);
            $line = self::lineLabel($role, $lang);
            $findings['strengths'][] = Yii::t('app', '{line}: strongest on the {side} ({score}).', [
                'line' => $line,
                'side' => self::sideList($strongest, $lang),
                'score' => max($sides),
            ], $lang);
            $findings['weaknesses'][] = Yii::t('app', '{line}: weakest on the {side} ({score}).', [
                'line' => $line,
                'side' => self::sideList($weakest, $lang),
                'score' => min($sides),
            ], $lang);

            if ($band === 'def') {
                $findings['zones'][] = Yii::t('app', 'Zone to attack: {theirs} of their defence (for us: {ours}).', [
                    'theirs' => self::sideList($weakest, $lang),
                    'ours' => self::sideList(array_map(static fn(string $side): string => $mirror[$side], $weakest), $lang),
                ], $lang);
            } elseif ($band === 'att') {
                $findings['zones'][] = Yii::t('app', 'Zone to protect on our side: {ours}, where their attack is strongest.', [
                    'ours' => self::sideList(array_map(static fn(string $side): string => $mirror[$side], $strongest), $lang),
                ], $lang);
            }
        }

        return $findings;
    }

    /**
     * Drops the sentences that talk about a side of the pitch. The model is not given any, so
     * whatever it says about them is invented and could contradict buildFindings().
     */
    private static function withoutSides(string $text): string
    {
        $sides = '/\b(?:sinistr\w*|destr\w*|central\w*|centr(?:o|i|e|er)|fasc(?:ia|e)|lateral\w*|al[ai]|estern\w*'
            . '|left|right|flanks?|wings?|wide|sides?)\b/iu';
        $sentences = preg_split('/(?<=[.!?])\s+/u', trim($text)) ?: [];

        return implode(' ', array_filter($sentences, static fn(string $sentence): bool => preg_match($sides, $sentence) !== 1));
    }

    /**
     * Model text for one report section, as a clean list.
     *
     * @return string[]
     */
    private static function textList(mixed $raw): array
    {
        $items = array_filter((array) $raw, 'is_scalar');

        return array_values(array_filter(array_map(static fn(mixed $item): string => trim((string) $item), $items)));
    }

    /**
     * The payload as the model reads it: no side ratings to compare, words instead of internal
     * codes, and none of the fields it cannot use.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private static function readablePayload(array $payload, string $lang): array
    {
        $dept = self::departments((array) ($payload['strength'] ?? []));
        arsort($dept);
        $payload['departments'] = [];
        foreach ($dept as $role => $score) {
            $payload['departments'][self::lineLabel($role, $lang)] = $score;
        }
        unset($payload['strength'], $payload['allowed_sections']);

        $payload['lineup'] = array_map(static fn(array $row): array => [
            'name' => (string) ($row['name'] ?? ''),
            'position' => (string) ($row['position'] ?? ''),
            'ovr' => (int) ($row['ovr'] ?? 0),
        ], array_values((array) ($payload['lineup'] ?? [])));

        $roles = [];
        foreach (['captain' => 'Captain', 'penalty' => 'Penalty taker', 'freekick' => 'Free kick taker', 'corner' => 'Corner taker'] as $key => $label) {
            $name = (string) ($payload['special_roles'][$key]['name'] ?? '');
            if ($name !== '') {
                $roles[Yii::t('app', $label, [], $lang)] = $name;
            }
        }
        $payload['special_roles'] = $roles;

        return $payload;
    }

    private static function tacticLabel(string $tactic): string
    {
        return match ($tactic) {
            'ultra_defensive' => Yii::t('app', 'Defensive'),
            'all_out_attack' => Yii::t('app', 'Offensive'),
            default => Yii::t('app', 'Balanced'),
        };
    }

    private static function markingLabel(string $marking): string
    {
        return match ($marking) {
            'man' => Yii::t('app', 'Man marking'),
            default => Yii::t('app', 'Zonal marking'),
        };
    }

    private static function trainedTacticLabel(string $trainedTactic): string
    {
        return match ($trainedTactic) {
            'pressing' => Yii::t('app', 'Pressing'),
            'contropiede' => Yii::t('app', 'Counter-attack'),
            'possesso' => Yii::t('app', 'Possession'),
            'palla_bassa' => Yii::t('app', 'Low ball'),
            'lancio_lungo' => Yii::t('app', 'Long ball'),
            'catenaccio' => Yii::t('app', 'Catenaccio'),
            'fuorigioco' => Yii::t('app', 'Offside trap'),
            'ampiezza_fasce' => Yii::t('app', 'Wing width'),
            'attacco_centrale' => Yii::t('app', 'Central attack'),
            'gestione_risultato' => Yii::t('app', 'Game management'),
            default => '',
        };
    }

    /**
     * @param array<string, mixed> $formationInfo
     * @param array<string, mixed> $strength
     * @param array<int, array<string, mixed>> $lineup
     * @param array<string, array<string, mixed>|null> $specialRoles
     * @return array<string, mixed>
     */
    private static function askAi(Team $team, ?Staff $analyst, array $formationInfo, array $strength, array $lineup, array $specialRoles, int $detailTier, string $lang, array $bestLineup = [], ?Staff $coach = null, array $recentFormations = []): array
    {
        $allowedSections = self::allowedAiSections($detailTier);
        // SIP-0216: only the fields the model needs to justify each pick — the numbers
        // stay authoritative, the model must not re-rank or invent modules.
        $suggested = [];
        foreach (array_values((array) ($bestLineup['recommendations'] ?? [])) as $i => $rec) {
            $suggested[] = [
                // Explicit id: the same module can appear twice with a different tactic,
                // and the model must echo it back so each rationale lands on the right card.
                'id'           => $i + 1,
                'module'       => (string) ($rec['module'] ?? ''),
                'tactic_label' => (string) ($rec['tactic_label'] ?? ''),
                'my_att'       => (int) ($rec['my_att'] ?? 0),
                'opp_def'      => (int) ($rec['opp_def'] ?? 0),
                'my_def'       => (int) ($rec['my_def'] ?? 0),
                'opp_att'      => (int) ($rec['opp_att'] ?? 0),
            ];
        }
        $payload = [
            'team' => [
                'name' => (string) $team->name,
            ],
            'analyst' => [
                'name' => (string) ($analyst?->name ?? ''),
                'efficiency' => (int) ($analyst?->efficiency ?? 0),
                'ability' => (int) ($analyst?->ability ?? 0),
                'experience' => (int) ($analyst?->experience ?? 0),
            ],
            'detail_tier' => $detailTier,
            'allowed_sections' => $allowedSections,
            'language' => $lang,
            'formation' => $formationInfo,
            'strength' => $strength,
            'lineup' => $lineup,
            'special_roles' => $specialRoles,
            'suggested_lineups' => $suggested,
            'recent_formations' => $recentFormations,
        ];

        // SIP-0105: the opponent's head coach drives when a CPU side reacts in-match, so
        // reading him is scout-level work. Below tier 3 the model never sees him.
        if ($detailTier >= 3 && $coach !== null) {
            // Labels, never the raw codes: handed `counter_attack`, the model quoted it back
            // at the manager verbatim. It also writes in the manager's language, which is why
            // the label is resolved with $lang rather than the ambient one.
            $payload['coach'] = [
                'name' => (string) $coach->name,
                'playing_style' => Staff::styleLabel((string) ($coach->playing_style ?? ''), $lang),
                'trait' => Staff::traitLabel((string) ($coach->trait ?? ''), $lang),
                'ability' => (int) $coach->ability,
                'experience' => (int) $coach->experience,
                'efficiency' => (int) $coach->efficiency,
            ];
        }

        if (!CommentaryTemplateService::llmEnabled()) {
            return [
                'enabled' => false,
                'requested' => true,
                'status' => 'disabled',
                'model' => LlmConfig::model(),
                'summary' => '',
                'strengths' => [],
                'weaknesses' => [],
                'counter_measures' => [],
                'danger_players' => [],
                'coach_read' => [],
                'lineup_rationale' => [],
            ];
        }

        $prompt = self::buildPrompt($payload);
        $raw = self::callModel($prompt);
        $parsed = self::parseJson($raw);
        if (!is_array($parsed)) {
            return [
                'enabled' => true,
                'requested' => true,
                'status' => 'fallback',
                'model' => LlmConfig::model(),
                'summary' => '',
                'strengths' => [],
                'weaknesses' => [],
                'counter_measures' => [],
                'danger_players' => [],
                'coach_read' => [],
                'lineup_rationale' => [],
                'raw' => $raw,
            ];
        }

        return [
            'enabled' => true,
            'requested' => true,
            'status' => 'ok',
            'model' => LlmConfig::model(),
            'raw' => $raw,
        ] + self::composeReport($parsed, $strength, $suggested, $detailTier, $coach !== null, $lang);
    }

    /**
     * Rated facts and zones come from our analytics, the prose around them from the model.
     *
     * @param array<string, mixed> $parsed
     * @param array<string, mixed> $strength
     * @param array<int, array<string, mixed>> $suggested
     * @return array<string, mixed>
     */
    private static function composeReport(array $parsed, array $strength, array $suggested, int $detailTier, bool $hasCoach, string $lang): array
    {
        $findings = self::buildFindings($strength, $lang);
        $summary = self::withoutSides(implode(' ', self::textList($parsed['summary'] ?? '')));
        if ($summary === '') {
            $summary = implode(' ', [...array_slice($findings['strengths'], 0, 1), ...array_slice($findings['weaknesses'], 0, 1)]);
        }
        $tips = array_map(self::withoutSides(...), self::textList($parsed['counter_measures'] ?? []));

        return [
            'summary' => $summary,
            'strengths' => $findings['strengths'],
            'weaknesses' => $findings['weaknesses'],
            'counter_measures' => $detailTier >= 3 ? [...$findings['zones'], ...array_values(array_filter($tips))] : [],
            'danger_players' => $detailTier >= 3 ? self::textList($parsed['danger_players'] ?? []) : [],
            'coach_read' => $detailTier >= 3 && $hasCoach ? self::textList($parsed['coach_read'] ?? []) : [],
            'lineup_rationale' => self::sanitizeLineupRationale($parsed['lineup_rationale'] ?? null, $suggested),
        ];
    }

    /**
     * Keep only the rationales that map to a formation we actually suggested: the model
     * explains our maths, it does not get to add or re-rank formations (SIP-0216).
     *
     * @param array<int,array<string,mixed>> $suggested
     * @return array<int,string> suggestion id => why
     */
    private static function sanitizeLineupRationale(mixed $raw, array $suggested): array
    {
        if (!is_array($raw) || $suggested === []) {
            return [];
        }

        $allowed = array_column($suggested, 'id');
        $out = [];
        foreach ($raw as $item) {
            if (!is_array($item)) {
                continue;
            }
            $id = (int) ($item['id'] ?? 0);
            $why = self::withoutSides((string) ($item['why'] ?? ''));
            if ($why === '' || !in_array($id, $allowed, true)) {
                continue;
            }
            $out[$id] = $why;
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function buildPrompt(array $payload): string
    {
        $tier = (int) ($payload['detail_tier'] ?? 0);
        $lang = self::normalizeLanguage((string) ($payload['language'] ?? (Yii::$app->language ?? 'it-IT')));
        $json = json_encode(self::readablePayload($payload, $lang), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $langInstruction = Yii::t('app', 'Always respond in English.', [], $lang);
        $tierInstructions = match (true) {
            $tier <= 1 => Yii::t('app', '- Return: summary. counter_measures and danger_players must be empty arrays.', [], $lang),
            $tier === 2 => Yii::t('app', '- Return: summary. In counter_measures give 1-2 general tactical tips on how to face this opponent. danger_players must be an empty array.', [], $lang),
            $tier === 3 => Yii::t('app', '- Return all fields. In counter_measures give 2-3 concrete tips on how to set up your team against this opponent (recommended formation, pressing, marking). In danger_players list key players to monitor with a brief reason. In coach_read give 1-2 lines on their head coach.', [], $lang),
            default => Yii::t('app', '- Return all fields. Provide a deep scout-level analysis: in counter_measures give 3-4 precise tactical tips (formation, pressing, department to exploit, set-piece management). In danger_players analyse the players with the highest OVR, highlighting their specific threat. In coach_read give 2-3 lines on their head coach: what he reaches for and how readily he reacts.', [], $lang),
        };
        $schemaHint = Yii::t('app', '"summary": "short tactical summary"', [], $lang);

        // SIP-0216: the formations are already picked by the deterministic ranking; the
        // model may only justify them, one rationale per suggestion id.
        $lineupInstruction = empty($payload['suggested_lineups'])
            ? Yii::t('app', '- suggested_lineups is empty: lineup_rationale must be an empty array.', [], $lang)
            : Yii::t('app', '- For each entry in suggested_lineups add one lineup_rationale item with the same id, saying in max 20 words why that shape works here (compare my_att with opp_def and my_def with opp_att). These formations are already chosen: never add, drop, rename or reorder them.', [], $lang);

        return <<<PROMPT
You are a professional football match analyst writing a scouting report for your manager.
{$langInstruction}
Return ONLY valid JSON. No markdown. No text outside JSON.

The data below describes the OPPONENT:
- formation: their shape (module, tactic, marking, offside_trap, trained_tactic, effort_level 0-100).
- departments: their department ratings on a 0-100 scale, from strongest to weakest.
- lineup: their XI, each with position and ovr.
- special_roles: their captain and who takes penalties, free kicks and corners.
- recent_formations: formations actually used in previous completed senior matches, newest
  first. The analyst tier limits how many matches are visible. Use this only to identify
  recurring shapes or recent changes; never claim it proves what they will use next.
- suggested_lineups: shapes OUR analytics already picked for US against them, with the
  head-to-head numbers (my_att vs opp_def, my_def vs opp_att) that motivated each pick.
- coach (only when present): their head coach. playing_style is what he reaches for; trait is
  a special quality; efficiency 0-100 is his in-match reactivity — the higher it is, the
  sooner and the more often he changes shape while the game is running, and the more of his
  bench he uses. It is a tendency, not a schedule.

Task:
{$tierInstructions}
{$lineupInstruction}

Rules:
- Never mention left, right, centre, flanks or wings: our analytics already cover the zones of
  the pitch in another part of the report.
- Ground every statement in the data: name a department, a player or a number.
- Be specific, not generic: "their attack, 48, is the weakest line" beats "decent attack".
- Never invent players, ratings, tactics or events that are not in the data.
- coach_read is QUALITATIVE. Describe the coach's tendency and what to expect from him:
  match phases are fine ("late on", "once the game turns", "in the closing stages"), but you
  must NEVER state a minute, an interval, a threshold or a count of substitutions. Those are
  engine internals you do not have, and inventing them would be a lie told convincingly.
- coach_read must say what it means for US, not just describe him.
- Never quote a raw internal code or a field name (like counter_attack, fitness_guru or
  my_att) back at the manager: say it in your own words, in the reply language.
- Each list item max 15 words, no filler and no repetition of the summary.
- The summary must give the manager one actionable insight, not restate the data.

Output schema:
{
  "summary": "{$schemaHint}",
  "counter_measures": ["..."],
  "danger_players": ["..."],
  "coach_read": ["..."],
  "lineup_rationale": [{"id": 1, "why": "..."}]
}

Opponent data:
{$json}
PROMPT;
    }

    private static function normalizeLanguage(string $lang): string
    {
        $lang = trim($lang);
        return in_array($lang, ['it-IT', 'en-US'], true) ? $lang : (str_starts_with($lang, 'it') ? 'it-IT' : 'en-US');
    }

    /**
     * @return string[]
     */
    private static function allowedAiSections(int $detailTier): array
    {
        if ($detailTier <= 0) {
            return [];
        }
        if ($detailTier === 1) {
            return ['summary', 'strengths', 'weaknesses'];
        }
        if ($detailTier === 2) {
            return ['summary', 'strengths', 'weaknesses', 'lineup', 'special_roles'];
        }
        return ['summary', 'strengths', 'weaknesses', 'lineup', 'special_roles', 'counter_measures', 'danger_players', 'coach_read'];
    }

    private static function callModel(string $prompt): string
    {
        $payload = json_encode(LlmConfig::analysisRequest($prompt, [
            'temperature' => 0.2,
            'top_p' => 0.8,
            // Richer report + one rationale per suggested formation (SIP-0216):
            // 400 truncated the JSON, and a truncated object parses as a failure.
            'num_predict' => 800,
        ]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $handle = curl_init(LlmConfig::analysisEndpoint());
        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_TIMEOUT_MS => LlmConfig::analysisTimeoutMs(),
            CURLOPT_RETURNTRANSFER => true,
        ]);

        $response = curl_exec($handle);
        $err = curl_error($handle);
        // curl_close($handle);

        if ($response === false || $err !== '') {
            return '';
        }

        $decoded = json_decode((string) $response, true);
        if (is_array($decoded) && isset($decoded['response']) && is_string($decoded['response'])) {
            return trim($decoded['response']);
        }

        return trim((string) $response);
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function parseJson(string $raw): ?array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            return $decoded;
        }

        if (preg_match('/(\{[\s\S]*\})/m', $raw, $m)) {
            $decoded = json_decode($m[1], true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return null;
    }

    public static function resolveUserSide(Fixture $fixture, ?Team $userTeam): string
    {
        if ($userTeam && (int) $userTeam->id === (int) $fixture->home_team_id) {
            return 'away';
        }
        if ($userTeam && (int) $userTeam->id === (int) $fixture->away_team_id) {
            return 'home';
        }
        return 'home';
    }

    public static function getOrCreateRequest(Fixture $fixture, string $side, int $userId): FixtureOpponentAnalysis
    {
        $side = $side === 'away' ? 'away' : 'home';
        $teamId = $side === 'home' ? (int) $fixture->home_team_id : (int) $fixture->away_team_id;
        $row = FixtureOpponentAnalysis::findOne([
            'fixture_id' => (int) $fixture->id,
            'team_id' => $teamId,
        ]);

        if ($row) {
            if ((int) $row->user_id !== $userId) {
                $row->user_id = $userId;
                $row->updated_at = time();
                $row->save(false, ['user_id', 'updated_at']);
            }
            return $row;
        }

        $now = time();
        $row = new FixtureOpponentAnalysis();
        $row->fixture_id = (int) $fixture->id;
        $row->team_id = $teamId;
        $row->user_id = $userId;
        $row->side = $side;
        $row->ai_status = FixtureOpponentAnalysis::STATUS_IDLE;
        $row->created_at = $now;
        $row->updated_at = $now;
        $row->save(false);

        return $row;
    }

    public static function findRequest(int $fixtureId, string $side): ?FixtureOpponentAnalysis
    {
        $side = $side === 'away' ? 'away' : 'home';
        $teamId = null;
        if ($side === 'home') {
            $teamId = (int) Fixture::find()->select('home_team_id')->where(['id' => $fixtureId])->scalar();
        } else {
            $teamId = (int) Fixture::find()->select('away_team_id')->where(['id' => $fixtureId])->scalar();
        }
        if ($teamId <= 0) {
            return null;
        }

        return FixtureOpponentAnalysis::findOne([
            'fixture_id' => $fixtureId,
            'team_id' => $teamId,
        ]);
    }
}
