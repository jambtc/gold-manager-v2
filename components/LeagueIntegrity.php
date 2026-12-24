<?php

declare(strict_types=1);

namespace app\components;

use app\models\Competition;
use app\models\Fixture;
use app\models\NewsItem;
use app\models\Player;
use app\models\Standing;
use app\models\Team;
use app\models\User;
use Yii;

final class LeagueIntegrity
{
    public const SIZE = 16;

    /** @return array<int,Competition> */
    public static function competitions(): array
    {
        return Competition::find()->alias('c')
            ->where(['c.type' => Competition::TYPE_LEAGUE])
            ->orWhere(['and', ['c.type' => Competition::TYPE_YOUTH],
                new \yii\db\Expression("EXISTS (SELECT 1 FROM {{%competition}} senior WHERE senior.type='league'
                    AND senior.country_code=c.country_code AND senior.tier=c.tier
                    AND senior.group_number=c.group_number AND senior.season=c.season)"),
            ])->orderBy(['c.country_code' => SORT_ASC, 'c.type' => SORT_ASC, 'c.tier' => SORT_ASC, 'c.group_number' => SORT_ASC])
            ->indexBy('id')->all();
    }

    public static function isApprovedSwap(Competition $league, Team $team): bool
    {
        return (int) $league->id === 1 && (int) $league->season === 2 && $league->country_code === 'IT'
            && (int) $team->id === 18 && $team->name === 'Folgore Litorale' && $team->country_code === 'GB'
            && $team->is_cpu && !$team->user_id && $team->is_active
            && Competition::find()->where(['id' => 7, 'type' => Competition::TYPE_LEAGUE, 'season' => 2, 'country_code' => 'GB'])->exists()
            && Standing::find()->where(['competition_id' => 7, 'team_id' => $team->id])->exists();
    }

    public static function checkBeforeMovement(Competition $league): void
    {
        if (PromotionRelegationService::wasApplied($league->country_code, (int) $league->season)) {
            return;
        }
        $report = self::scan();
        $pyramid = Competition::find()->where(['type' => Competition::TYPE_LEAGUE,
            'country_code' => $league->country_code, 'season' => $league->season])->all();
        foreach ($pyramid as $division) {
            $issues = $report['issues'][$division->id] ?? [];
            unset($issues['youth']);
            $count = (int) Standing::find()->where(['competition_id' => $division->id])->count();
            if ($count < self::SIZE) {
                unset($issues['size'], $issues['total']);
            }
            if (isset($issues['duplicate:18'])) {
                $team = Team::findOne(18);
                if ($team && self::isApprovedSwap($division, $team)) {
                    unset($issues['duplicate:18'], $issues['country:18'], $issues['preview']);
                    foreach (array_keys($issues) as $key) {
                        if (str_starts_with($key, 'slot:18:')) {
                            unset($issues[$key]);
                        }
                    }
                }
            }
            if ($issues) {
                throw new \RuntimeException("Review league #{$division->id} in /admin/standing-health before rollover.");
            }
        }
    }

    /** @return array<int,array<string,mixed>> */
    public static function rosterAlerts(): array
    {
        $rows = (new \yii\db\Query())->from(['t' => Team::tableName()])
            ->leftJoin(['p' => Player::tableName()], 'p.team_id=t.id AND p.is_youth=0')
            ->where(['t.is_active' => 1])
            ->select(['t.id', 't.name', 't.is_cpu', 'total' => 'COUNT(p.id)',
                'available' => new \yii\db\Expression('SUM(CASE WHEN p.id IS NOT NULL AND COALESCE(p.injury_weeks,0)<=0 AND COALESCE(p.suspended_matches,0)<=0 THEN 1 ELSE 0 END)'),
                'keepers' => new \yii\db\Expression("SUM(CASE WHEN p.position='GK' AND COALESCE(p.injury_weeks,0)<=0 AND COALESCE(p.suspended_matches,0)<=0 THEN 1 ELSE 0 END)"),
            ])->groupBy(['t.id', 't.name', 't.is_cpu'])->orderBy(['available' => SORT_ASC])->all();
        $alerts = [];
        foreach ($rows as $row) {
            $row['minimum'] = $row['is_cpu'] ? 18 : 15;
            $row['critical'] = $row['available'] < 11 || !$row['keepers'];
            if ($row['critical'] || $row['total'] < $row['minimum']) {
                $alerts[] = $row;
            }
        }
        return $alerts;
    }

    /** @return array{issues:array<int,array<string,string>>,missing:array<int,string>} */
    public static function scan(): array
    {
        $leagues = self::competitions();
        $teams = Team::find()->select(['id', 'name', 'is_active', 'is_cpu', 'user_id', 'country_code'])->indexBy('id')->all();
        $tables = Standing::find()->where(['competition_id' => array_keys($leagues)])->all();
        $fixtures = Fixture::find()->alias('f')
            ->innerJoin(Competition::tableName() . ' c', 'c.id=f.competition_id AND c.season=f.season')
            ->where(['c.id' => array_keys($leagues)])
            ->select(['f.id', 'f.competition_id', 'f.home_team_id', 'f.away_team_id',
                'f.match_date', 'f.status', 'f.home_score', 'f.away_score'])->all();
        return self::evaluate($leagues, $teams, $tables, $fixtures);
    }

    /**
     * @param Competition[] $leagues Indexed by ID.
     * @param Team[] $teams Indexed by ID.
     * @param Standing[] $tables
     * @param Fixture[] $fixtures
     * @return array{issues:array<int,array<string,string>>,missing:array<int,string>}
     */
    public static function evaluate(array $leagues, array $teams, array $tables, array $fixtures): array
    {
        $issues = $members = $calendar = $slots = $pairs = $missing = $totals = [];
        $groups = [];
        foreach ($leagues as $league) {
            $group = implode(':', [$league->country_code, $league->tier, $league->group_number, $league->season]);
            $groups[$group][$league->type][] = (int) $league->id;
        }
        $stats = StandingRebuildService::summarizeFixtures($fixtures, false);
        foreach ($fixtures as $f) {
            $id = (int) $f->competition_id;
            $totals[$id] = ($totals[$id] ?? 0) + 1;
            $a = (int) $f->home_team_id;
            $b = (int) $f->away_team_id;
            $pair = "$a:$b";
            if ($a === $b || isset($pairs[$id][$pair])) {
                $issues[$id]['pair'] = Yii::t('app', 'Invalid or repeated pairing: #{id}', ['id' => $f->id]);
            }
            $pairs[$id][$pair] = true;
            foreach ([$a, $b] as $team) {
                $calendar[$id][$team] = true;
                $key = $team . ':' . $leagues[$id]->type . ':' . $f->match_date;
                if (isset($slots[$key])) {
                    [$other, $first] = $slots[$key];
                    $message = Yii::t('app', '{team}: simultaneous matches #{a} and #{b} ({date})', [
                        'team' => '#' . $team . ' ' . ($teams[$team]->name ?? ''),
                        'a' => $first, 'b' => $f->id, 'date' => date('Y-m-d H:i', (int) $f->match_date),
                    ]);
                    $issues[$other]["slot:$key"] = $issues[$id]["slot:$key"] = $message;
                }
                $slots[$key] = [$id, $f->id];
            }
        }
        foreach ($tables as $row) {
            $id = (int) $row->competition_id;
            $team = (int) $row->team_id;
            if (isset($members[$id][$team])) {
                $issues[$id]["repeat:$team"] = Yii::t('app', 'Repeated standing for club #{id}', ['id' => $team]);
            }
            $members[$id][$team] = true;
            $expected = $stats[$id][$team] ?? [];
            foreach (['points', 'played'] as $field) {
                if ((int) $row->$field !== ($expected[$field] ?? 0)) {
                    $issues[$id]["stats:$team"] = Yii::t('app', '{team}: points {p} → {q}, matches {m} → {n}', [
                        'team' => '#' . $team . ' ' . ($teams[$team]->name ?? ''),
                        'p' => $row->points, 'q' => $expected['points'] ?? 0,
                        'm' => $row->played, 'n' => $expected['played'] ?? 0,
                    ]);
                }
            }
        }
        $seen = $assigned = [];
        foreach ($leagues as $league) {
            $id = (int) $league->id;
            $list = $members[$id] ?? [];
            $scheduled = $calendar[$id] ?? [];
            $size = count($list);
            $scope = $league->type . ':' . $league->season;
            if (
                $league->type === Competition::TYPE_LEAGUE && isset($list[18]) && isset($teams[18])
                && self::isApprovedSwap($league, $teams[18])
            ) {
                $issues[$id]['preview'] = Yii::t('app', 'Next season: Coastal Rovers in GB, new CPU club in Italy.');
            }
            if (($totals[$id] ?? 0) !== self::SIZE * (self::SIZE - 1)) {
                $issues[$id]['total'] = Yii::t('app', 'Scheduled and played: {n}/240', ['n' => $totals[$id] ?? 0]);
            }
            if ($size !== self::SIZE) {
                $issues[$id]['size'] = $league->type === Competition::TYPE_YOUTH
                    ? Yii::t('app', '{size}/16. Check the senior roster.', ['size' => $size])
                    : ($size < self::SIZE
                    ? Yii::t('app', '{size}/16. Vacancies at rollover: {count}', ['size' => $size, 'count' => self::SIZE - $size])
                    : Yii::t('app', '{size}/16. Review surplus against relegations.', ['size' => $size]));
            }
            if (count($pairs[$id] ?? []) !== count($scheduled) * (count($scheduled) - 1)) {
                $issues[$id]['calendar'] = Yii::t('app', 'Incomplete double round-robin');
            }
            foreach ($list + $scheduled as $team => $_) {
                $label = '#' . $team . ' ' . ($teams[$team]->name ?? '');
                if (!isset($list[$team], $scheduled[$team])) {
                    $issues[$id]["set:$team"] = Yii::t('app', '{team}: calendar and standings disagree', ['team' => $label]);
                }
                if (empty($teams[$team]->is_active) || $teams[$team]->country_code !== $league->country_code) {
                    $issues[$id]["country:$team"] = Yii::t('app', '{team}: inactive or wrong country ({country})', [
                        'team' => $label, 'country' => $teams[$team]->country_code ?? '?',
                    ]);
                }
                if ($league->type === Competition::TYPE_LEAGUE && isset($list[$team])) {
                    $assigned[$team] = true;
                }
                if (isset($seen[$scope][$team])) {
                    $other = $seen[$scope][$team];
                    $issues[$other]["duplicate:$team"] = $issues[$id]["duplicate:$team"] =
                        Yii::t('app', '{team}: registered in leagues #{a} and #{b}', [
                            'team' => $label, 'a' => $other, 'b' => $id,
                        ]);
                }
                $seen[$scope][$team] = $id;
            }
        }
        foreach ($groups as $group) {
            foreach ($group[Competition::TYPE_LEAGUE] ?? [] as $id) {
                $youth = $group[Competition::TYPE_YOUTH] ?? [];
                if (count($youth) !== 1) {
                    $issues[$id]['youth'] = Yii::t('app', 'Youth leagues this season: {n}/1', ['n' => count($youth)]);
                    continue;
                }
                $senior = $members[$id] ?? [];
                $junior = $members[$youth[0]] ?? [];
                $diff = array_diff_key($junior, $senior) + array_diff_key($senior, $junior);
                if ($diff) {
                    $issues[$youth[0]]['mirror'] = Yii::t('app', 'Clubs differing from seniors: {ids}', [
                        'ids' => implode(', ', array_keys($diff)),
                    ]);
                }
            }
        }
        foreach ($teams as $team) {
            if ($team->is_active && !isset($assigned[$team->id])) {
                $missing[(int) $team->id] = $team->name;
            }
        }
        return ['issues' => $issues, 'missing' => $missing];
    }

    /** @param array<string,string> $issues */
    public static function canRebuild(array $issues): bool
    {
        foreach ($issues as $code => $_) {
            if (!str_starts_with($code, 'stats:')) {
                return false;
            }
        }
        return $issues !== [];
    }

    public static function notifyAdmins(): void
    {
        $report = self::scan();
        $alerts = self::rosterAlerts();
        if (!$report['issues'] && !$report['missing'] && !$alerts) {
            return;
        }
        $url = '/admin/standing-health';
        foreach (User::find()->where(['role' => User::ROLE_ADMIN, 'status' => User::STATUS_ACTIVE])->select('id')->column() as $id) {
            if (
                NewsItem::find()->where(['user_id' => $id, 'link_url' => $url])
                ->andWhere(['>=', 'created_at', strtotime('today')])->exists()
            ) {
                continue;
            }
            UserLanguage::run((int) $id, static fn () => NotificationService::notify(
                (int) $id,
                NewsItem::CAT_SYSTEM,
                'flag',
                Yii::t('app', 'League integrity alert'),
                Yii::t('app', 'Leagues to review: {n}. Unassigned clubs: {m}.', [
                    'n' => count($report['issues']), 'm' => count($report['missing']),
                ]) . ' ' . Yii::t('app', 'Squads to review: {n}', ['n' => count($alerts)]),
                $url,
                1
            ));
        }
    }
}
