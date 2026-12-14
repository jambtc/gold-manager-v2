<?php

declare(strict_types=1);

namespace app\components;

use app\models\Competition;
use app\models\Formation;
use app\models\Staff;
use app\models\Standing;
use app\models\Team;
use Yii;

final class CpuDifficultyHelper
{
    /**
     * @return 'casual'|'normal'|'competitive'|'hardcore'
     */
    public static function resolveDifficulty(Team $team, ?int $competitionId = null): string
    {
        $standing = self::findStanding($team, $competitionId);
        $tier = (int) ($standing['tier'] ?? Competition::TIER_C);
        $position = (int) ($standing['position'] ?? 8);
        $totalTeams = max(1, (int) ($standing['total'] ?? 16));
        $pct = $position / $totalTeams;

        $base = match ($tier) {
            Competition::TIER_A => 'competitive',
            Competition::TIER_B => 'normal',
            default => 'casual',
        };

        if ($tier === Competition::TIER_A && $pct <= 0.25) {
            return 'hardcore';
        }
        if ($tier !== Competition::TIER_C && $pct <= 0.40 && $base === 'normal') {
            return 'competitive';
        }
        if ($pct >= 0.85 && $base === 'casual') {
            return 'normal';
        }

        return $base;
    }

    /**
     * @return array{
     *   level:string,
     *   tactic_interval:int,
     *   tactic_start_min:int,
     *   sub_minutes:array<int,int>,
     *   freshness_threshold_adj:int,
     *   losing_attack_min:int,
     *   winning_def_min:int
     * }
     */
    public static function profile(string $difficulty): array
    {
        return match ($difficulty) {
            'hardcore' => [
                'level' => 'hardcore',
                'tactic_interval' => 5,
                'tactic_start_min' => 25,
                'sub_minutes' => [46, 55, 65, 75, 85],
                'freshness_threshold_adj' => 8,
                'losing_attack_min' => 58,
                'winning_def_min' => 52,
            ],
            'competitive' => [
                'level' => 'competitive',
                'tactic_interval' => 8,
                'tactic_start_min' => 28,
                'sub_minutes' => [46, 58, 70, 80],
                'freshness_threshold_adj' => 5,
                'losing_attack_min' => 62,
                'winning_def_min' => 56,
            ],
            'casual' => [
                'level' => 'casual',
                'tactic_interval' => 12,
                'tactic_start_min' => 35,
                'sub_minutes' => [60, 75],
                'freshness_threshold_adj' => -3,
                'losing_attack_min' => 74,
                'winning_def_min' => 66,
            ],
            default => [
                'level' => 'normal',
                'tactic_interval' => 10,
                'tactic_start_min' => 30,
                'sub_minutes' => [46, 60, 75],
                'freshness_threshold_adj' => 0,
                'losing_attack_min' => 68,
                'winning_def_min' => 60,
            ],
        };
    }

    /**
     * @return array{
     *   module:string,
     *   tactic:string,
     *   marking:string,
     *   offside_trap:int,
     *   trained_tactic:string,
     *   difficulty:string
     * }
     */
    public static function suggestPreMatchSetup(
        Team $team,
        Formation $formation,
        ?int $competitionId = null,
        ?int $now = null
    ): array
    {
        $difficulty = self::resolveDifficulty($team, $competitionId);
        $training = self::loadTrainingTactic((int) $team->id);
        $standing = self::findStanding($team, $competitionId);
        $position = (int) ($standing['position'] ?? 8);
        $totalTeams = max(1, (int) ($standing['total'] ?? 16));
        $pct = $position / $totalTeams;
        $coach = Staff::find()
            ->where(['team_id' => (int) $team->id, 'role' => Staff::ROLE_HEAD_COACH])
            ->orderBy(['efficiency' => SORT_DESC, 'id' => SORT_ASC])
            ->one();
        $coachStyle = $coach && in_array((string) $coach->playing_style, Staff::PLAYING_STYLES, true)
            ? (string) $coach->playing_style
            : Staff::STYLE_BALANCED;
        $coachTier = Staff::efficiencyTier((int) ($coach->efficiency ?? 0));

        $counts = self::availableRoleCounts((int) $team->id);
        $fallbackModule = self::pickModule($counts, $difficulty, $training);
        $ranking = (new FormationAutoHelper())->findBestFormation($team, false, [], false)['ranking'] ?? [];
        $module = $coachTier === 0
            ? $fallbackModule
            : self::selectRankedModule(
                is_array($ranking) ? $ranking : [],
                $difficulty,
                (int) $team->id,
                $fallbackModule,
                $coachStyle,
                intdiv($now ?? time(), 7 * 86400),
                (int) ($coach->id ?? 0),
                $coachTier
            );

        $tactic = self::coachTactic($coachStyle, $pct);
        $trained = self::pickFocusForCoach($coachStyle, $training);
        $marking = $coachStyle === Staff::STYLE_PRESSING ? 'man' : 'zone';
        $offside = in_array($coachStyle, [Staff::STYLE_PRESSING, Staff::STYLE_TACTICAL], true)
            && (int) ($training['fuorigioco'] ?? 0) >= 20
            ? 1
            : 0;

        return [
            'module' => $module,
            'tactic' => $tactic,
            'marking' => $marking,
            'offside_trap' => $offside,
            'trained_tactic' => $trained,
            'difficulty' => $difficulty,
        ];
    }

    /**
     * Less sophisticated CPU managers choose a stable alternative among valid
     * top-ranked modules, avoiding one hard-coded shape for the whole league.
     *
     * @param array<int,array<string,mixed>> $ranking
     */
    public static function selectRankedModule(
        array $ranking,
        string $difficulty,
        int $teamId,
        string $fallback = '4-4-2',
        string $coachStyle = Staff::STYLE_BALANCED,
        ?int $variationBucket = null,
        int $coachId = 0,
        ?int $coachTier = null
    ): string {
        $candidates = [];
        $partialCandidates = [];
        foreach ($ranking as $index => $row) {
            $module = FormationAutoHelper::normalizeModule((string) ($row['module'] ?? ''));
            $starters = (int) ($row['strength']['starters'] ?? 0);
            if (isset($partialCandidates[$module])) {
                continue;
            }
            $candidate = [
                'module' => $module,
                'adjusted_score' => (float) ($row['score'] ?? 0)
                    + self::coachModuleAffinity($coachStyle, $module),
                'ranking_index' => (int) $index,
                'starters' => $starters,
            ];
            $partialCandidates[$module] = $candidate;
            if ($starters === 11) {
                $candidates[$module] = $candidate;
            }
        }

        if ($candidates === []) {
            if ($partialCandidates === []) {
                return FormationAutoHelper::normalizeModule($fallback);
            }
            usort($partialCandidates, static function (array $a, array $b): int {
                $starterOrder = $b['starters'] <=> $a['starters'];
                if ($starterOrder !== 0) {
                    return $starterOrder;
                }
                $scoreOrder = $b['adjusted_score'] <=> $a['adjusted_score'];
                return $scoreOrder !== 0
                    ? $scoreOrder
                    : ($a['ranking_index'] <=> $b['ranking_index']);
            });
            return (string) $partialCandidates[0]['module'];
        }

        usort($candidates, static function (array $a, array $b): int {
            $scoreOrder = $b['adjusted_score'] <=> $a['adjusted_score'];
            return $scoreOrder !== 0
                ? $scoreOrder
                : ($a['ranking_index'] <=> $b['ranking_index']);
        });

        $poolSize = $coachTier !== null
            ? match ($coachTier) {
                4 => 1,
                3 => 2,
                2 => 3,
                default => 4,
            }
            : match ($difficulty) {
                'hardcore' => 1,
                'competitive' => 2,
                'normal' => 3,
                default => 4,
            };
        $pool = array_slice($candidates, 0, $poolSize);
        $seed = $variationBucket === null
            ? abs($teamId)
            : (int) sprintf('%u', crc32(implode(':', [$teamId, $coachId, $coachStyle, $variationBucket])));
        $index = $seed % count($pool);

        return (string) $pool[$index]['module'];
    }

    public static function coachModuleAffinity(string $coachStyle, string $module): float
    {
        $module = FormationAutoHelper::normalizeModule($module);
        $preferred = match ($coachStyle) {
            Staff::STYLE_DEFENSIVE => ['5-3-2', '5-4-1'],
            Staff::STYLE_OFFENSIVE => ['4-3-3', '3-4-3', '4-3-2-1'],
            Staff::STYLE_WING_PLAY => ['4-4-2w', '4-3-3w', '3-5-2w', '4-2-3-1w', '4-5-1w', '3-4-3w'],
            Staff::STYLE_TACTICAL => ['4-2-3-1', '4-1-4-1', '4-3-2-1', '4-1-3-2'],
            Staff::STYLE_COUNTER_ATTACK => ['5-3-2', '4-2-3-1', '4-4-2'],
            Staff::STYLE_PRESSING => ['4-3-3', '4-3-3w', '3-4-3', '3-4-3w'],
            default => [],
        };
        if (in_array($module, $preferred, true)) {
            return 2.5;
        }

        $compatible = match ($coachStyle) {
            Staff::STYLE_DEFENSIVE => ['4-1-4-1', '4-5-1', '3-5-2'],
            Staff::STYLE_OFFENSIVE => ['4-2-3-1', '4-2-3-1w', '3-5-2'],
            Staff::STYLE_WING_PLAY => ['4-4-2', '4-3-3', '3-5-2'],
            Staff::STYLE_TACTICAL => ['3-5-2', '4-4-2'],
            Staff::STYLE_COUNTER_ATTACK => ['3-5-2', '4-5-1', '5-4-1'],
            Staff::STYLE_PRESSING => ['4-2-3-1', '4-2-3-1w', '3-5-2'],
            default => [],
        };

        return in_array($module, $compatible, true) ? 1.25 : 0.0;
    }

    /**
     * @return array{tier:int,position:int,total:int}|array{}
     */
    private static function findStanding(Team $team, ?int $competitionId = null): array
    {
        if ($competitionId !== null && $competitionId > 0) {
            $competition = Competition::findOne($competitionId);
            if ($competition) {
                $rows = Standing::find()
                    ->where(['competition_id' => $competitionId])
                    ->orderBy([
                        'points' => SORT_DESC,
                        new \yii\db\Expression('(goals_for - goals_against) DESC'),
                        'goals_for' => SORT_DESC,
                        'team_id' => SORT_ASC,
                    ])
                    ->all();
                $total = count($rows);
                foreach ($rows as $idx => $row) {
                    if ((int) $row->team_id === (int) $team->id) {
                        return ['tier' => (int) $competition->tier, 'position' => $idx + 1, 'total' => $total];
                    }
                }
            }
        }

        $standingRows = Standing::find()
            ->where(['team_id' => (int) $team->id])
            ->with('competition')
            ->all();
        if (empty($standingRows)) {
            return [];
        }

        usort($standingRows, static fn(Standing $a, Standing $b): int => ((int) $b->played <=> (int) $a->played));
        $row = $standingRows[0];
        $competition = $row->competition;
        if (!$competition) {
            return [];
        }

        $rows = Standing::find()
            ->where(['competition_id' => (int) $competition->id])
            ->orderBy([
                'points' => SORT_DESC,
                new \yii\db\Expression('(goals_for - goals_against) DESC'),
                'goals_for' => SORT_DESC,
                'team_id' => SORT_ASC,
            ])
            ->all();
        $total = count($rows);
        foreach ($rows as $idx => $item) {
            if ((int) $item->team_id === (int) $team->id) {
                return ['tier' => (int) $competition->tier, 'position' => $idx + 1, 'total' => $total];
            }
        }
        return [];
    }

    /**
     * @return array<string,int>
     */
    private static function availableRoleCounts(int $teamId): array
    {
        $rows = Yii::$app->db->createCommand(
            'SELECT position, COUNT(*) AS c
             FROM {{%player}}
             WHERE team_id = :t
               AND COALESCE(injury_weeks,0) = 0
               AND COALESCE(suspended_matches,0) = 0
             GROUP BY position',
            [':t' => $teamId]
        )->queryAll();

        $counts = ['GK' => 0, 'DF' => 0, 'MF' => 0, 'WG' => 0, 'FW' => 0];
        foreach ($rows as $row) {
            $pos = strtoupper((string) ($row['position'] ?? ''));
            if (isset($counts[$pos])) {
                $counts[$pos] = (int) ($row['c'] ?? 0);
            }
        }
        return $counts;
    }

    /**
     * @param array<string,int> $counts
     * @param array<string,int> $training
     */
    private static function pickModule(array $counts, string $difficulty, array $training): string
    {
        $attackers = (int) ($counts['FW'] ?? 0) + (int) ($counts['WG'] ?? 0);
        if (($counts['DF'] ?? 0) >= 5 && $attackers >= 2 && (($training['catenaccio'] ?? 0) >= 55)) {
            return '5-3-2';
        }
        if ($attackers >= 3 && ($counts['MF'] ?? 0) >= 3 && in_array($difficulty, ['competitive', 'hardcore'], true)) {
            return '4-3-3';
        }
        if (($counts['MF'] ?? 0) >= 5 && $attackers >= 2 && ($counts['DF'] ?? 0) >= 3) {
            return '3-5-2';
        }
        if (($counts['MF'] ?? 0) >= 5 && $attackers >= 1 && ($counts['DF'] ?? 0) >= 4) {
            return '4-2-3-1';
        }
        return '4-4-2';
    }

    /**
     * @return array<string,int>
     */
    private static function loadTrainingTactic(int $teamId): array
    {
        $row = Yii::$app->db->createCommand(
            'SELECT pressing, contropiede, possesso, palla_bassa, lancio_lungo, catenaccio,
                    fuorigioco, ampiezza_fasce, attacco_centrale
             FROM {{%training_tactic}}
             WHERE team_id = :teamId
             ORDER BY season DESC
             LIMIT 1',
            [':teamId' => $teamId]
        )->queryOne();

        if (!$row) {
            return [
                'pressing' => 0,
                'contropiede' => 0,
                'possesso' => 0,
                'palla_bassa' => 0,
                'lancio_lungo' => 0,
                'catenaccio' => 0,
                'fuorigioco' => 0,
                'ampiezza_fasce' => 0,
                'attacco_centrale' => 0,
            ];
        }

        return [
            'pressing' => (int) ($row['pressing'] ?? 0),
            'contropiede' => (int) ($row['contropiede'] ?? 0),
            'possesso' => (int) ($row['possesso'] ?? 0),
            'palla_bassa' => (int) ($row['palla_bassa'] ?? 0),
            'lancio_lungo' => (int) ($row['lancio_lungo'] ?? 0),
            'catenaccio' => (int) ($row['catenaccio'] ?? 0),
            'fuorigioco' => (int) ($row['fuorigioco'] ?? 0),
            'ampiezza_fasce' => (int) ($row['ampiezza_fasce'] ?? 0),
            'attacco_centrale' => (int) ($row['attacco_centrale'] ?? 0),
        ];
    }

    /**
     * @param array<string,int> $training
     */
    private static function pickFocusForCoach(string $coachStyle, array $training): string
    {
        $groups = match ($coachStyle) {
            Staff::STYLE_DEFENSIVE => ['catenaccio', 'fuorigioco', 'possesso'],
            Staff::STYLE_OFFENSIVE => ['attacco_centrale', 'pressing', 'palla_bassa'],
            Staff::STYLE_WING_PLAY => ['ampiezza_fasce', 'palla_bassa', 'lancio_lungo'],
            Staff::STYLE_TACTICAL => [
                'possesso', 'palla_bassa', 'pressing', 'contropiede', 'lancio_lungo',
                'catenaccio', 'fuorigioco', 'ampiezza_fasce', 'attacco_centrale',
            ],
            Staff::STYLE_COUNTER_ATTACK => ['contropiede', 'lancio_lungo', 'catenaccio'],
            Staff::STYLE_PRESSING => ['pressing', 'possesso', 'fuorigioco'],
            default => ['possesso', 'palla_bassa', 'pressing'],
        };

        $best = '';
        $bestVal = -1;
        foreach ($groups as $key) {
            $v = (int) ($training[$key] ?? 0);
            if ($v > $bestVal) {
                $bestVal = $v;
                $best = $key;
            }
        }
        return $best !== '' ? $best : $groups[0];
    }

    private static function coachTactic(string $coachStyle, float $standingPct): string
    {
        $tactic = match ($coachStyle) {
            Staff::STYLE_DEFENSIVE => 'defensive',
            Staff::STYLE_OFFENSIVE, Staff::STYLE_WING_PLAY, Staff::STYLE_PRESSING => 'offensive',
            Staff::STYLE_COUNTER_ATTACK => 'defensive',
            default => 'balanced',
        };

        if ($standingPct < 0.75) {
            return $tactic;
        }

        return match ($tactic) {
            'defensive' => 'balanced',
            'offensive' => 'very_offensive',
            default => 'offensive',
        };
    }
}
