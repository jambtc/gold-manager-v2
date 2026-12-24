<?php

declare(strict_types=1);

namespace app\components;

use app\components\TrophyService;
use app\models\DailyObjectiveProgress;
use app\models\ManagerAchievement;
use app\models\NewsItem;
use Yii;

/**
 * SIP-0100: checks and unlocks achievements; tracks daily objectives.
 *
 * All methods are static and silent — they never throw.
 */
final class AchievementService
{
    /**
     * @return array<string, array{title:string, desc:string, icon:string, category:string}>
     */
    public static function catalogue(): array
    {
        return [
            'first_win'        => ['title' => Yii::t('app', 'First Victory'),       'desc' => Yii::t('app', 'Win your first league match.'),              'icon' => '🏆', 'category' => 'milestone'],
            'full_formation'   => ['title' => Yii::t('app', 'Ready to Play'),       'desc' => Yii::t('app', 'Set up a complete 11-player formation.'),     'icon' => '⚽', 'category' => 'milestone'],
            'sponsor_signed'   => ['title' => Yii::t('app', 'First Sponsor'),       'desc' => Yii::t('app', 'Sign your first sponsor contract.'),          'icon' => '💼', 'category' => 'milestone'],
            'scout_complete'   => ['title' => Yii::t('app', 'Eye for Talent'),      'desc' => Yii::t('app', 'Complete your first scouting report.'),       'icon' => '🔭', 'category' => 'milestone'],
            'market_debut'     => ['title' => Yii::t('app', 'Market Debut'),        'desc' => Yii::t('app', 'Complete your first transfer deal.'),         'icon' => '🤝', 'category' => 'milestone'],
            'win_10'           => ['title' => Yii::t('app', 'Ten Wins'),            'desc' => Yii::t('app', 'Accumulate 10 league victories.'),            'icon' => '🥇', 'category' => 'performance'],
            'win_50'           => ['title' => Yii::t('app', 'Fifty Wins'),          'desc' => Yii::t('app', 'Accumulate 50 league victories.'),            'icon' => '👑', 'category' => 'performance'],
            'clean_sheet_5'    => ['title' => Yii::t('app', 'Iron Curtain'),        'desc' => Yii::t('app', 'Keep 5 clean sheets.'),                       'icon' => '🧱', 'category' => 'performance'],
            'clean_sheet_20'   => ['title' => Yii::t('app', 'Fortress'),            'desc' => Yii::t('app', 'Keep 20 clean sheets.'),                      'icon' => '🛡️', 'category' => 'performance'],
            'unbeaten_5'       => ['title' => Yii::t('app', 'On a Roll'),           'desc' => Yii::t('app', 'Go 5 matches without a defeat.'),             'icon' => '🔥', 'category' => 'performance'],
            'first_promotion'  => ['title' => Yii::t('app', 'Going Up'),            'desc' => Yii::t('app', 'Win promotion for the first time.'),          'icon' => '📈', 'category' => 'progression'],
            'top_flight'       => ['title' => Yii::t('app', 'Top Flight'),          'desc' => Yii::t('app', 'Reach Serie A.'),                             'icon' => '🌟', 'category' => 'progression'],
            // Seasonal
            'season_top3'      => ['title' => Yii::t('app', 'Podium Finish'),       'desc' => Yii::t('app', 'Finish in the top 3 of your league.'),        'icon' => '🥉', 'category' => 'seasonal'],
            'season_title'     => ['title' => Yii::t('app', 'League Champion'),     'desc' => Yii::t('app', 'Win the league title.'),                      'icon' => '🏅', 'category' => 'seasonal'],
            'season_clean10'   => ['title' => Yii::t('app', 'Wall of Defence'),     'desc' => Yii::t('app', 'Keep 10 clean sheets in a single season.'),   'icon' => '🔒', 'category' => 'seasonal'],
        ];
    }

    /**
     * The four objectives every manager gets every day (SIP-0100).
     *
     * @return array<string, string> code => label
     */
    public static function fixedDailyObjectives(): array
    {
        return [
            'formation_check' => Yii::t('app', 'Check your formation'),
            'market_check'    => Yii::t('app', 'Visit the transfer market'),
            'scout_check'     => Yii::t('app', 'Review scouting'),
            'tactic_set'      => Yii::t('app', 'Adjust a tactic'),
        ];
    }

    /**
     * SIP-0213 Part A: one of these is drawn each day, on top of the fixed four, so the
     * daily routine varies. Every code here maps to an action that already exists.
     *
     * @return array<string, string> code => label
     */
    public static function rotatingDailyObjectives(): array
    {
        return [
            'login_check'    => Yii::t('app', 'Log in and check your club'),
            'live_watch'     => Yii::t('app', 'Watch a match live'),
            'news_read'      => Yii::t('app', 'Read the club news'),
            'friendly_reply' => Yii::t('app', 'Reply to a friendly challenge'),
            'academy_check'  => Yii::t('app', 'Check your academy'),
        ];
    }

    /** @return array<string, string> every known daily code => label */
    public static function dailyObjectiveLabels(): array
    {
        return self::fixedDailyObjectives() + self::rotatingDailyObjectives();
    }

    /**
     * Which rotating mission this manager has on this day.
     *
     * Derived rather than stored: it is stable for the whole day, needs no column, and
     * spreads managers across different missions on the same date.
     */
    public static function rotatingCodeFor(int $userId, ?string $date = null): string
    {
        $pool = array_keys(self::rotatingDailyObjectives());
        $key = $userId . '-' . ($date ?: date('Y-m-d'));

        return $pool[crc32($key) % count($pool)];
    }

    /**
     * The objectives in play for a manager on a given day: the fixed four plus today's
     * rotating one. Without a user id only the fixed set can be resolved.
     *
     * @return array<string, string> code => label
     */
    public static function dailyObjectives(?int $userId = null, ?string $date = null): array
    {
        $objectives = self::fixedDailyObjectives();
        if ($userId === null) {
            return $objectives;
        }

        $rotating = self::rotatingCodeFor($userId, $date);
        $objectives[$rotating] = self::rotatingDailyObjectives()[$rotating];

        return $objectives;
    }

    public static function markDaily(int $userId, string $code): void
    {
        $today = date('Y-m-d');
        $objectives = self::dailyObjectives($userId, $today);
        // A rotating code only counts on the day it was drawn for this manager.
        if (!array_key_exists($code, $objectives)) {
            return;
        }
        $row = DailyObjectiveProgress::findOne(['user_id' => $userId, 'date' => $today]);
        if (!$row) {
            $row = new DailyObjectiveProgress();
            $row->user_id = $userId;
            $row->date = $today;
            $row->objectives = '[]';
            $row->rewarded = '[]';
            $row->streak = 0;
            $row->streak_rewarded = '[]';
        }
        $done = $row->getCompleted();
        if (in_array($code, $done, true)) {
            return;
        }
        $done[] = $code;
        $row->objectives = json_encode($done, JSON_THROW_ON_ERROR);
        $row->save(false);

        // SIP-0213 Part A: pay the mission. Silent — never blocks the objective itself.
        DailyMissionRewardService::credit($row, $code);

        // SIP-0100 Phase 2: if all daily objectives completed today, credit weekly mission
        if (count($done) >= count($objectives)) {
            \app\components\WeeklyMissionService::increment($userId, 'daily');
            self::closeDailyStreak($userId, $row, $today);
        }
    }

    /**
     * SIP-0213 Part A: keep the consecutive-days counter. The threshold prizes
     * (3/7/14/30) are Part C and read this same column.
     */
    private static function closeDailyStreak(int $userId, DailyObjectiveProgress $row, string $today): void
    {
        try {
            if ((int) $row->streak > 0) {
                MissionRewardService::creditStreak($row);
                return; // already closed today
            }

            $yesterday = date('Y-m-d', strtotime($today . ' -1 day'));
            $prev = DailyObjectiveProgress::findOne(['user_id' => $userId, 'date' => $yesterday]);
            $prevComplete = $prev !== null
                && count($prev->getCompleted()) >= count(self::dailyObjectives($userId, $yesterday));

            $row->streak = $prevComplete ? max(1, (int) $prev->streak) + 1 : 1;
            $row->save(false, ['streak']);
            MissionRewardService::creditStreak($row);

            $paid = DailyMissionRewardService::paidToday($row);
            UserLanguage::run($userId, static fn () => NewsService::create(
                $userId,
                NewsItem::CAT_SYSTEM,
                '🎯',
                Yii::t('app', 'Daily missions completed'),
                Yii::t('app', 'All daily missions done: €{amount} credited. Streak: {days} day(s).', [
                    'amount' => number_format($paid, 0, ',', '.'),
                    'days' => (int) $row->streak,
                ]),
                '/site/objectives',
                1
            ));
        } catch (\Throwable) {
            // streak/news must never block the objective
        }
    }

    /** SIP-0213: total mission money credited to this manager today. */
    public static function rewardPaidToday(int $userId): int
    {
        $row = DailyObjectiveProgress::findOne(['user_id' => $userId, 'date' => date('Y-m-d')]);

        return $row ? DailyMissionRewardService::paidToday($row) : 0;
    }

    /** The streak currently standing: today's once closed, otherwise yesterday's. */
    public static function currentStreak(int $userId): int
    {
        $today = date('Y-m-d');
        $row = DailyObjectiveProgress::findOne(['user_id' => $userId, 'date' => $today]);
        if ($row && (int) $row->streak > 0) {
            MissionRewardService::creditStreak($row);
            return (int) $row->streak;
        }

        // Today is not complete yet, so the streak still alive is yesterday's: showing 0
        // here would tell a manager on a 5-day run that they have nothing to lose.
        $yesterday = date('Y-m-d', strtotime($today . ' -1 day'));
        $prev = DailyObjectiveProgress::findOne(['user_id' => $userId, 'date' => $yesterday]);

        return $prev ? (int) $prev->streak : 0;
    }

    /** @return string[] completed codes for today */
    public static function todayProgress(int $userId): array
    {
        $row = DailyObjectiveProgress::findOne(['user_id' => $userId, 'date' => date('Y-m-d')]);
        return $row ? $row->getCompleted() : [];
    }

    /**
     * Unlock an achievement if not already earned. Generates a news item on unlock.
     */
    public static function unlock(int $userId, string $code, ?int $season = null): bool
    {
        // Titles, descriptions and the related trophy text go to the manager: build them in their language.
        return UserLanguage::run($userId, static fn (): bool => self::unlockInLanguage($userId, $code, $season));
    }

    private static function unlockInLanguage(int $userId, string $code, ?int $season): bool
    {
        $catalogue = self::catalogue();
        if (!array_key_exists($code, $catalogue)) {
            return false;
        }
        $season = self::normalizedSeason($code, $season);

        $exists = ManagerAchievement::find()
            ->where(['user_id' => $userId, 'code' => $code, 'season' => $season])
            ->exists();
        if ($exists) {
            return false;
        }

        $m = new ManagerAchievement();
        $m->user_id = $userId;
        $m->code = $code;
        $m->season = $season;
        $m->unlocked_at = time();
        if (!$m->save(false)) {
            return false;
        }

        $cat = $catalogue[$code];
        try {
            NewsService::create(
                $userId,
                NewsItem::CAT_SYSTEM,
                $cat['icon'],
                Yii::t('app', 'Achievement unlocked: {title}', ['title' => $cat['title']]),
                $cat['desc'],
                '',
                1
            );
        } catch (\Throwable) {
            // news failure must not block unlock
        }

        // SIP-0128: mirror achievement to trophy room when applicable
        try {
            TrophyService::maybeFromAchievement($userId, $code, $season ?? 0);
        } catch (\Throwable) {}

        // SIP-0224: symbolic money reward. unlock() is idempotent (one row per
        // user+code+season), so this credits exactly once. Never blocks the unlock.
        try {
            $reward = \app\components\LeaguePrizeService::achievementReward();
            if ($reward > 0) {
                $team = \app\models\Team::findOne(['user_id' => $userId, 'is_cpu' => 0]);
                if ($team !== null) {
                    $rewardTransaction = Yii::$app->db->beginTransaction();
                    try {
                        $now = time();
                        Yii::$app->db->createCommand()->update(
                            '{{%team}}',
                            ['budget' => new \yii\db\Expression('budget + :a', [':a' => $reward]), 'updated_at' => $now],
                            ['id' => (int) $team->id]
                        )->execute();
                        \app\models\TeamTransaction::log(
                            (int) $team->id,
                            \app\models\TeamTransaction::CAT_ACHIEVEMENT_REWARD,
                            $reward,
                            Yii::t('app', 'Achievement reward: {title}', ['title' => $cat['title']]),
                            \app\models\TeamTransaction::WALLET_BUDGET,
                            $now
                        );
                        $rewardTransaction->commit();
                    } catch (\Throwable $e) {
                        $rewardTransaction->rollBack();
                        throw $e;
                    }
                }
            }
        } catch (\Throwable) {
        }

        return true;
    }

    /** @return ManagerAchievement[] last N unlocked */
    public static function recent(int $userId, int $limit = 5): array
    {
        return ManagerAchievement::find()
            ->where(['user_id' => $userId])
            ->orderBy(['unlocked_at' => SORT_DESC])
            ->limit($limit)
            ->all();
    }

    private static function normalizedSeason(string $code, ?int $season): int
    {
        $def = self::catalogue()[$code] ?? null;
        if (($def['category'] ?? '') !== 'seasonal') {
            return 0;
        }

        if ($season !== null && $season > 0) {
            return $season;
        }

        try {
            return (int) (Yii::$app->db->createCommand('SELECT MIN(season) FROM {{%competition}}')->queryScalar() ?: 1);
        } catch (\Throwable) {
            return 1;
        }
    }

    public static function checkMatchResult(int $userId, int $teamId): void
    {
        try {
            $wins = (int) Yii::$app->db->createCommand(
                'SELECT COUNT(*) FROM {{%fixture}} f
                 JOIN {{%competition}} c ON c.id = f.competition_id
                 WHERE c.type != :ft
                   AND f.status = :s
                   AND ((f.home_team_id = :t AND f.home_score > f.away_score)
                     OR (f.away_team_id = :t2 AND f.away_score > f.home_score))',
                [':ft' => 'friendly', ':s' => 2, ':t' => $teamId, ':t2' => $teamId]
            )->queryScalar();

            $cleanSheets = (int) Yii::$app->db->createCommand(
                'SELECT COUNT(*) FROM {{%fixture}}
                 WHERE status = :s
                   AND ((home_team_id = :t AND away_score = 0)
                     OR (away_team_id = :t2 AND home_score = 0))',
                [':s' => 2, ':t' => $teamId, ':t2' => $teamId]
            )->queryScalar();

            $season = (int) (Yii::$app->db->createCommand('SELECT MIN(season) FROM {{%competition}}')->queryScalar() ?: 1);

            if ($wins >= 1) self::unlock($userId, 'first_win', $season);
            if ($wins >= 10) self::unlock($userId, 'win_10', $season);
            if ($wins >= 50) self::unlock($userId, 'win_50', $season);
            if ($cleanSheets >= 5) self::unlock($userId, 'clean_sheet_5', $season);
            if ($cleanSheets >= 20) self::unlock($userId, 'clean_sheet_20', $season);

            self::checkUnbeaten($userId, $teamId, $season);
        } catch (\Throwable) {}
    }

    public static function checkFormation(int $userId, int $teamId): void
    {
        try {
            $starters = (int) Yii::$app->db->createCommand(
                'SELECT COUNT(*) FROM {{%formation_slot}} fs
                 JOIN {{%formation}} f ON f.id = fs.formation_id
                 WHERE f.team_id = :t AND f.is_active = 1 AND fs.player_id IS NOT NULL',
                [':t' => $teamId]
            )->queryScalar();
            if ($starters >= 11) {
                self::unlock($userId, 'full_formation');
            }
        } catch (\Throwable) {}
    }

    public static function checkPromotion(int $userId, int $teamId): void
    {
        try {
            $season = (int) (Yii::$app->db->createCommand('SELECT MIN(season) FROM {{%competition}}')->queryScalar() ?: 1);
            $inTopFlight = (bool) Yii::$app->db->createCommand(
                "SELECT COUNT(*) FROM {{%competition}} c
                 JOIN {{%standing}} s ON s.competition_id = c.id
                 WHERE s.team_id = :t AND c.type = 'league' AND c.series = 'A'",
                [':t' => $teamId]
            )->queryScalar();

            self::unlock($userId, 'first_promotion', $season);
            if ($inTopFlight) {
                self::unlock($userId, 'top_flight', $season);
            }
        } catch (\Throwable) {}
    }

    public static function checkScout(int $userId): void
    {
        try {
            $count = (int) Yii::$app->db->createCommand(
                'SELECT COUNT(*) FROM {{%scouting_report}} WHERE team_id = (SELECT id FROM {{%team}} WHERE user_id = :u)',
                [':u' => $userId]
            )->queryScalar();
            if ($count >= 1) {
                self::unlock($userId, 'scout_complete');
            }
        } catch (\Throwable) {}
    }

    public static function checkTransfer(int $userId, int $teamId): void
    {
        try {
            $count = (int) Yii::$app->db->createCommand(
                'SELECT COUNT(*) FROM {{%transfer}}
                 WHERE (from_team_id = :t OR to_team_id = :t2) AND status = :s',
                [':t' => $teamId, ':t2' => $teamId, ':s' => 'completed']
            )->queryScalar();
            if ($count >= 1) {
                self::unlock($userId, 'market_debut');
            }
        } catch (\Throwable) {}
    }

    public static function checkSponsor(int $userId, int $teamId): void
    {
        try {
            $count = (int) Yii::$app->db->createCommand(
                'SELECT COUNT(*) FROM {{%team_sponsor}} WHERE team_id = :t',
                [':t' => $teamId]
            )->queryScalar();
            if ($count >= 1) {
                self::unlock($userId, 'sponsor_signed');
            }
        } catch (\Throwable) {}
    }

    private static function checkUnbeaten(int $userId, int $teamId, int $season): void
    {
        $recent = Yii::$app->db->createCommand(
            'SELECT home_team_id, away_team_id, home_score, away_score
             FROM {{%fixture}}
             WHERE status = :s
               AND (home_team_id = :t OR away_team_id = :t2)
             ORDER BY match_date DESC LIMIT 5',
            [':s' => 2, ':t' => $teamId, ':t2' => $teamId]
        )->queryAll();

        if (count($recent) < 5) {
            return;
        }
        foreach ($recent as $r) {
            $isHome = (int) $r['home_team_id'] === $teamId;
            $lost = $isHome
                ? (int) $r['home_score'] < (int) $r['away_score']
                : (int) $r['away_score'] < (int) $r['home_score'];
            if ($lost) {
                return;
            }
        }
        self::unlock($userId, 'unbeaten_5', $season);
    }

    /**
     * Check seasonal objectives at end of season.
     * Call from season rollover after standings are archived.
     */
    public static function checkSeasonalObjectives(int $userId, int $teamId, int $competitionId, int $season): void
    {
        try {
            // Position in final standings
            $row = Yii::$app->db->createCommand(
                'SELECT points,
                        RANK() OVER (ORDER BY points DESC, goals_for - goals_against DESC) AS pos,
                        COUNT(*) OVER () AS total_teams
                 FROM {{%standing}}
                 WHERE competition_id = :c AND team_id = :t',
                [':c' => $competitionId, ':t' => $teamId]
            )->queryOne();

            if (!$row) {
                return;
            }

            $pos = (int) $row['pos'];

            // Top 3 finish
            if ($pos <= 3) {
                self::unlock($userId, 'season_top3', $season);
            }
            // Title win (1st place)
            if ($pos === 1) {
                self::unlock($userId, 'season_title', $season);
            }

            // Clean sheets in season
            $seasonCleanSheets = (int) Yii::$app->db->createCommand(
                'SELECT COUNT(*) FROM {{%fixture}} f
                 JOIN {{%competition}} c ON c.id = f.competition_id
                 WHERE f.status = :s AND c.id = :cid
                   AND ((f.home_team_id = :t AND f.away_score = 0)
                     OR (f.away_team_id = :t2 AND f.home_score = 0))',
                [':s' => 2, ':cid' => $competitionId, ':t' => $teamId, ':t2' => $teamId]
            )->queryScalar();

            if ($seasonCleanSheets >= 10) {
                self::unlock($userId, 'season_clean10', $season);
            }
        } catch (\Throwable) {}
    }
}
