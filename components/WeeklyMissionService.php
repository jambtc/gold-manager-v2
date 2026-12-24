<?php

declare(strict_types=1);

namespace app\components;

use app\models\ClubInfrastructure;
use app\models\Player;
use app\models\Stadium;
use app\models\Team;
use app\models\WeeklyMissionProgress;
use Yii;

/**
 * SIP-0100 Phase 2: weekly mission catalogue, assignment, and progress tracking.
 *
 * All public methods are static and silent — they never throw.
 *
 * Missions reset every Monday. Three missions are assigned per user per week:
 * one easy, one medium, one hard — chosen deterministically from each tier's pool.
 */
final class WeeklyMissionService
{
    /**
     * Full mission catalogue.
     *
     * @return array<string, array{title:string, desc:string, icon:string, tier:string, trigger:string, target:int}>
     */
    public static function catalogue(): array
    {
        return [
            // --- easy ---
            'week_win_1'       => ['title' => Yii::t('app', 'First Win'),              'desc' => Yii::t('app', 'Win at least 1 match this week.'),                  'icon' => '⚽', 'tier' => 'easy',   'trigger' => 'win',       'target' => 1],
            'week_daily_3'     => ['title' => Yii::t('app', 'Three Active Days'),      'desc' => Yii::t('app', 'Complete all daily objectives on 3 days.'),         'icon' => '📋', 'tier' => 'easy',   'trigger' => 'daily',     'target' => 3],
            'week_scout_1'     => ['title' => Yii::t('app', 'Scout Report'),           'desc' => Yii::t('app', 'Visit the scouting section once.'),                 'icon' => '🔭', 'tier' => 'easy',   'trigger' => 'scout',     'target' => 1],
            'week_market_1'    => ['title' => Yii::t('app', 'Market Visit'),           'desc' => Yii::t('app', 'Visit the transfer market once.'),                  'icon' => '🤝', 'tier' => 'easy',   'trigger' => 'market',    'target' => 1],
            'week_play_1'      => ['title' => Yii::t('app', 'Match Day'),              'desc' => Yii::t('app', 'Play 1 senior match this week.'),                   'icon' => '🏟️', 'tier' => 'easy',   'trigger' => 'match',     'target' => 1],
            'week_scout_report_1' => ['title' => Yii::t('app', 'New Intelligence'),    'desc' => Yii::t('app', 'Complete 1 scouting report this week.'),            'icon' => '🔭', 'tier' => 'easy',   'trigger' => 'scout_report', 'target' => 1],

            // --- medium ---
            'week_win_2'       => ['title' => Yii::t('app', 'Double Win'),             'desc' => Yii::t('app', 'Win 2 matches this week.'),                         'icon' => '🥇', 'tier' => 'medium', 'trigger' => 'win',       'target' => 2],
            'week_clean_1'     => ['title' => Yii::t('app', 'Clean Sheet'),            'desc' => Yii::t('app', 'Keep at least 1 clean sheet this week.'),           'icon' => '🧱', 'tier' => 'medium', 'trigger' => 'clean',     'target' => 1],
            'week_tactic_3'    => ['title' => Yii::t('app', 'Tactical Mind'),          'desc' => Yii::t('app', 'Adjust your tactic 3 times this week.'),            'icon' => '📐', 'tier' => 'medium', 'trigger' => 'tactic',    'target' => 3],
            'week_formation_3' => ['title' => Yii::t('app', 'Formation Focus'),        'desc' => Yii::t('app', 'Check your formation 3 times this week.'),          'icon' => '📋', 'tier' => 'medium', 'trigger' => 'formation', 'target' => 3],
            'week_daily_5'     => ['title' => Yii::t('app', 'Five Active Days'),       'desc' => Yii::t('app', 'Complete all daily objectives on 5 days.'),         'icon' => '🌤️', 'tier' => 'medium', 'trigger' => 'daily',     'target' => 5],
            'week_play_2'      => ['title' => Yii::t('app', 'Busy Schedule'),          'desc' => Yii::t('app', 'Play 2 senior matches this week.'),                 'icon' => '📅', 'tier' => 'medium', 'trigger' => 'match',     'target' => 2],
            'week_young_1'     => ['title' => Yii::t('app', 'Trust the Youth'),        'desc' => Yii::t('app', 'Field an under-21 player in a senior match.'),      'icon' => '🌱', 'tier' => 'medium', 'trigger' => 'young_player', 'target' => 1],
            'week_transfer_1'  => ['title' => Yii::t('app', 'Deal Maker'),             'desc' => Yii::t('app', 'Complete a player transfer this week.'),            'icon' => '🔁', 'tier' => 'medium', 'trigger' => 'transfer',  'target' => 1],

            // --- hard ---
            'week_win_3'       => ['title' => Yii::t('app', 'Hat-Trick of Wins'),      'desc' => Yii::t('app', 'Win 3 matches this week.'),                         'icon' => '🏆', 'tier' => 'hard',   'trigger' => 'win',       'target' => 3],
            'week_clean_2'     => ['title' => Yii::t('app', 'Iron Wall'),              'desc' => Yii::t('app', 'Keep 2 clean sheets this week.'),                   'icon' => '🛡️', 'tier' => 'hard',   'trigger' => 'clean',     'target' => 2],
            'week_score_5'     => ['title' => Yii::t('app', 'Goal Machine'),           'desc' => Yii::t('app', 'Score at least 5 goals across all matches.'),       'icon' => '🥅', 'tier' => 'hard',   'trigger' => 'goals',     'target' => 5],
            'week_noloss_2'    => ['title' => Yii::t('app', 'Unbeaten Run'),           'desc' => Yii::t('app', 'Go 2 matches without a defeat this week.'),         'icon' => '🔥', 'tier' => 'hard',   'trigger' => 'noloss',    'target' => 2],
            'week_daily_7'     => ['title' => Yii::t('app', 'Perfect Week'),           'desc' => Yii::t('app', 'Complete all daily objectives every day this week.'),'icon' => '🌟', 'tier' => 'hard',   'trigger' => 'daily',     'target' => 7],
            'week_play_3'      => ['title' => Yii::t('app', 'Full Fixture List'),      'desc' => Yii::t('app', 'Play 3 senior matches this week.'),                 'icon' => '⚽', 'tier' => 'hard',   'trigger' => 'match',     'target' => 3],
            'week_scout_report_3' => ['title' => Yii::t('app', 'Scouting Network'),    'desc' => Yii::t('app', 'Complete 3 scouting reports this week.'),           'icon' => '🗺️', 'tier' => 'hard',   'trigger' => 'scout_report', 'target' => 3],
            'week_upgrade_1'   => ['title' => Yii::t('app', 'Club Builder'),           'desc' => Yii::t('app', 'Complete a stadium or infrastructure upgrade.'),    'icon' => '🏗️', 'tier' => 'hard',   'trigger' => 'infrastructure', 'target' => 1],
        ];
    }

    /**
     * Monday of the current week as YYYY-MM-DD.
     */
    public static function currentWeekStart(): string
    {
        $dayOfWeek = (int) date('N'); // 1=Mon … 7=Sun
        return date('Y-m-d', strtotime('-' . ($dayOfWeek - 1) . ' days'));
    }

    /**
     * Get existing missions for $userId this week, or create and assign new ones.
     *
     * @return array<int, array{code:string,title:string,desc:string,icon:string,tier:string,target:int,current:int,completed:bool,reward:int,rewarded:bool}>
     */
    public static function getMissions(int $userId): array
    {
        try {
            $record = self::getOrAssign($userId);
            $stored = $record->getMissions();
            $cat = self::catalogue();
            self::reconcileRewards($record, $stored);
            $record->refresh();
            $result = [];
            foreach ($stored as $m) {
                $code = $m['code'];
                if (!isset($cat[$code])) {
                    continue;
                }
                $result[] = array_merge($cat[$code], [
                    'code'      => $code,
                    'target'    => (int) $m['target'],
                    'current'   => (int) $m['current'],
                    'completed' => (bool) $m['completed'],
                    'reward'    => MissionRewardService::weeklyAmount((string) $cat[$code]['tier']),
                    'rewarded'  => $record->isRewarded($code),
                ]);
            }
            return $result;
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Increment progress for all missions this week whose trigger matches $event.
     * Marks completed when target is reached and fires a news item.
     *
     * @param string $event  Mission trigger from catalogue().
     * @param int    $amount Amount to add (usually 1; for goals may be >1)
     */
    public static function increment(int $userId, string $event, int $amount = 1): void
    {
        if ($amount <= 0) {
            return;
        }
        try {
            $record  = self::getOrAssign($userId);
            $stored  = $record->getMissions();
            $cat     = self::catalogue();
            $changed = false;

            foreach ($stored as &$m) {
                if (($cat[$m['code']]['trigger'] ?? '') !== $event) {
                    continue;
                }
                if ($m['completed']) {
                    continue;
                }
                $m['current'] = min((int) $m['current'] + $amount, (int) $m['target']);
                if ($m['current'] >= $m['target']) {
                    $m['completed'] = true;
                }
                $changed = true;
            }
            unset($m);

            if ($changed) {
                $record->setMissions($stored);
                $record->save(false);
                self::reconcileRewards($record, $stored);
            }
        } catch (\Throwable) {}
    }

    /** Credit a gameplay event by team id; CPU teams are ignored. */
    public static function incrementTeam(int $teamId, string $event, int $amount = 1): void
    {
        try {
            $userId = Team::find()
                ->select('user_id')
                ->where(['id' => $teamId, 'is_cpu' => 0])
                ->scalar();
            if ($userId) {
                self::increment((int) $userId, $event, $amount);
            }
        } catch (\Throwable) {
        }
    }

    /** @return array{paid:int,cap:int,bonus:int,bonus_rewarded:bool} */
    public static function rewardSummary(int $userId): array
    {
        try {
            $record = self::getOrAssign($userId);
            self::reconcileRewards($record, $record->getMissions());
            $record->refresh();

            return [
                'paid' => MissionRewardService::weeklyPaid($record),
                'cap' => MissionRewardService::WEEKLY_CAP,
                'bonus' => MissionRewardService::PERFECT_WEEK_REWARD,
                'bonus_rewarded' => (int) $record->bonus_rewarded === 1,
            ];
        } catch (\Throwable) {
            return [
                'paid' => 0,
                'cap' => MissionRewardService::WEEKLY_CAP,
                'bonus' => MissionRewardService::PERFECT_WEEK_REWARD,
                'bonus_rewarded' => false,
            ];
        }
    }

    // -------------------------------------------------------------------------

    /** @return WeeklyMissionProgress (existing or newly created) */
    private static function getOrAssign(int $userId): WeeklyMissionProgress
    {
        $weekStart = self::currentWeekStart();
        $record = WeeklyMissionProgress::findOne(['user_id' => $userId, 'week_start' => $weekStart]);

        if ($record === null) {
            $record = new WeeklyMissionProgress();
            $record->user_id    = $userId;
            $record->week_start = $weekStart;
            $record->setMissions(self::assignMissions($userId, $weekStart));
            $record->rewarded = '[]';
            $record->bonus_rewarded = 0;
            $record->save(false);
        }

        return $record;
    }

    /**
     * Pick 3 missions (1 easy, 1 medium, 1 hard) deterministically per user+week.
     *
     * @return array<int, array{code:string,target:int,current:int,completed:bool}>
     */
    private static function assignMissions(int $userId, string $weekStart): array
    {
        $cat = self::catalogue();

        $byTier = ['easy' => [], 'medium' => [], 'hard' => []];
        foreach ($cat as $code => $def) {
            if (self::isEligible($userId, $code, (string) $def['trigger'])) {
                $byTier[$def['tier']][] = $code;
            }
        }

        $picked = [];
        foreach (['easy', 'medium', 'hard'] as $tier) {
            $pool = $byTier[$tier];
            if ($pool === []) {
                $pool = array_keys(array_filter(
                    $cat,
                    static fn(array $def): bool => $def['tier'] === $tier
                ));
            }
            $index = self::stableIndex($userId . ':' . $weekStart . ':' . $tier, count($pool));
            $code  = $pool[$index];
            $picked[] = [
                'code'      => $code,
                'target'    => $cat[$code]['target'],
                'current'   => 0,
                'completed' => false,
            ];
        }

        return $picked;
    }

    private static function stableIndex(string $seed, int $max): int
    {
        if ($max <= 1) {
            return 0;
        }

        $hash = hash('sha256', $seed, true);
        $bytes = unpack('N', substr($hash, 0, 4));
        $value = (int) ($bytes[1] ?? 0);

        return $value % $max;
    }

    /**
     * Avoid assigning missions that a manager cannot complete with current club state.
     */
    private static function isEligible(int $userId, string $code, string $trigger): bool
    {
        try {
            $team = Team::findOne(['user_id' => $userId, 'is_cpu' => 0]);
            if ($team === null) {
                return false;
            }

            if ($trigger === 'scout_report') {
                return ScoutingService::canScout((int) $team->id);
            }
            if ($trigger === 'young_player') {
                return Player::find()
                    ->where(['team_id' => (int) $team->id, 'is_youth' => 0])
                    ->andWhere(['<=', 'age', 21])
                    ->exists();
            }
            if ($trigger === 'infrastructure') {
                return self::hasAvailableUpgrade($team);
            }

            return true;
        } catch (\Throwable) {
            return !in_array($code, ['week_young_1', 'week_upgrade_1'], true);
        }
    }

    private static function hasAvailableUpgrade(Team $team): bool
    {
        $season = SeasonHelper::currentSeason();
        $costs = [];
        $stadium = Stadium::findOne(['team_id' => (int) $team->id]);
        if (
            $stadium !== null
            && !$stadium->isUnderConstruction()
            && $team->seasonUpgradesRemaining($season, Team::UPGRADE_GROUP_STADIUM) > 0
        ) {
            $costs[] = (int) $stadium->upgrade_cost;
        }
        foreach (ClubInfrastructure::find()->where(['team_id' => (int) $team->id])->all() as $building) {
            $group = Team::upgradeGroupForType((string) $building->type);
            if (
                !$building->isUnderConstruction()
                && !$building->isAtMaxLevel()
                && $team->seasonUpgradesRemaining($season, $group) > 0
            ) {
                $costs[] = $building->nextUpgradeCost();
            }
        }

        $costs = array_values(array_filter($costs, static fn(int $cost): bool => $cost > 0));

        return $costs !== [] && (int) $team->budget >= min($costs);
    }

    /**
     * Retry-safe payout reconciliation. A completed mission is never lost if its first
     * payout attempt failed; opening the page or receiving another event retries it.
     *
     * The mission titles go into the manager's news, so they are built in the manager's language.
     *
     * @param array<int,array<string,mixed>> $stored
     */
    private static function reconcileRewards(WeeklyMissionProgress $record, array $stored): void
    {
        UserLanguage::run((int) $record->user_id, static fn () => self::reconcileRewardsInLanguage($record, $stored));
    }

    /** @param array<int,array<string,mixed>> $stored */
    private static function reconcileRewardsInLanguage(WeeklyMissionProgress $record, array $stored): void
    {
        $catalogue = self::catalogue();
        $completed = 0;
        foreach ($stored as $mission) {
            if (empty($mission['completed'])) {
                continue;
            }
            $completed++;
            $code = (string) ($mission['code'] ?? '');
            $def = $catalogue[$code] ?? null;
            if ($def === null) {
                continue;
            }
            MissionRewardService::creditWeeklyMission(
                $record,
                $code,
                (string) $def['tier'],
                (string) $def['title']
            );
            $record->refresh();
        }

        if ($stored !== [] && $completed === count($stored)) {
            MissionRewardService::creditPerfectWeek($record);
        }
    }
}
