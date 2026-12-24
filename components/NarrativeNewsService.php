<?php

declare(strict_types=1);

namespace app\components;

use app\models\ClubRivalry;
use app\models\Fixture;
use app\models\ManagerReputation;
use app\models\NewsItem;
use app\models\Player;
use app\models\Team;
use Yii;
use yii\helpers\Url;

/**
 * SIP-0102 baseline: creates contextual narrative news from existing game state.
 *
 * This baseline avoids new tables. Idempotency is enforced by checking whether
 * the same generated title already exists for the manager during the day.
 */
final class NarrativeNewsService
{
    /** @return array{generated:int, skipped:int} */
    public static function generateForAllManagers(): array
    {
        $generated = 0;
        $skipped = 0;

        $teams = Team::find()
            ->where(['is_cpu' => 0])
            ->andWhere(['not', ['user_id' => null]])
            ->all();

        foreach ($teams as $team) {
            if (self::generateForTeam($team)) {
                $generated++;
            } else {
                $skipped++;
            }
        }

        return ['generated' => $generated, 'skipped' => $skipped];
    }

    public static function generateForTeam(Team $team): bool
    {
        if (!$team->user_id) {
            return false;
        }

        return UserLanguage::run((int) $team->user_id, static fn (): bool => self::generateInManagerLanguage($team));
    }

    private static function generateInManagerLanguage(Team $team): bool
    {
        $candidates = array_filter([
            self::buildRivalryMatchNarrative($team),
            self::buildWinStreakNarrative($team),
            self::buildLosingStreakNarrative($team),
            self::buildKeyInjuryNarrative($team),
            self::buildReputationNarrative($team),
            self::buildYouthBreakthroughNarrative($team),
            self::buildNextMatchNarrative($team),
            self::buildStandingNarrative($team),
            self::buildPlayerSpotlightNarrative($team),
            self::buildSquadMoodNarrative($team),
        ]);

        if (empty($candidates)) {
            return false;
        }

        usort($candidates, static fn(array $a, array $b): int => $b['priority'] <=> $a['priority']);
        $item = $candidates[0];

        if (self::alreadyCreatedToday((int) $team->user_id, $item['title'])) {
            return false;
        }

        NotificationService::notify(
            (int) $team->user_id,
            $item['category'],
            $item['icon'],
            $item['title'],
            $item['body'],
            $item['link_url'],
            $item['priority'],
            null
        );

        return true;
    }

    /** @return array{category:string, icon:string, title:string, body:string, link_url:string, priority:int}|null */
    private static function buildNextMatchNarrative(Team $team): ?array
    {
        $fixture = Fixture::find()
            ->alias('f')
            ->with(['homeTeam', 'awayTeam'])
            ->where(['f.status' => Fixture::STATUS_SCHEDULED])
            ->andWhere(['or', ['f.home_team_id' => $team->id], ['f.away_team_id' => $team->id]])
            ->andWhere(['>=', 'f.match_date', time()])
            ->andWhere(['<=', 'f.match_date', time() + 72 * 3600])
            ->orderBy(['f.match_date' => SORT_ASC])
            ->one();

        if (!$fixture) {
            return null;
        }

        $home = $fixture->homeTeam->name ?? Yii::t('app', 'Home team');
        $away = $fixture->awayTeam->name ?? Yii::t('app', 'Away team');
        $opponent = ((int) $fixture->home_team_id === (int) $team->id) ? $away : $home;
        $venue = ((int) $fixture->home_team_id === (int) $team->id)
            ? Yii::t('app', 'at home')
            : Yii::t('app', 'away');

        return [
            'category' => NewsItem::CAT_MATCH,
            'icon' => 'N',
            'title' => Yii::t('app', 'Match preview: {team} face {opponent}', [
                'team' => $team->name,
                'opponent' => $opponent,
            ]),
            'body' => Yii::t('app', '{team} are preparing to play {venue} against {opponent}. The next fixture is scheduled for {date}.', [
                'team' => $team->name,
                'venue' => $venue,
                'opponent' => $opponent,
                'date' => date('d/m H:i', (int) $fixture->match_date),
            ]),
            'link_url' => Url::to(['/fixture/view', 'id' => $fixture->id]),
            'priority' => 1,
        ];
    }

    /** @return array{category:string, icon:string, title:string, body:string, link_url:string, priority:int}|null */
    private static function buildStandingNarrative(Team $team): ?array
    {
        $row = Yii::$app->db->createCommand(
            'SELECT s.*, ranked.position, ranked.total_teams
             FROM {{%standing}} s
             JOIN (
                SELECT team_id,
                       competition_id,
                       ROW_NUMBER() OVER (
                         PARTITION BY competition_id
                         ORDER BY points DESC, (goals_for - goals_against) DESC, goals_for DESC, team_id ASC
                       ) AS position,
                       COUNT(*) OVER (PARTITION BY competition_id) AS total_teams
                FROM {{%standing}}
             ) ranked ON ranked.team_id = s.team_id AND ranked.competition_id = s.competition_id
             WHERE s.team_id = :team_id
             ORDER BY s.played DESC, s.updated_at DESC
             LIMIT 1',
            [':team_id' => (int) $team->id]
        )->queryOne();

        if (!$row || (int) $row['played'] <= 0) {
            return null;
        }

        $position = (int) $row['position'];
        $total = (int) $row['total_teams'];
        $points = (int) $row['points'];
        $played = (int) $row['played'];
        $standingUrl = Url::to(['/standing/index', 'competitionId' => (int) $row['competition_id']]);

        if ($position <= 3) {
            return [
                'category' => NewsItem::CAT_SYSTEM,
                'icon' => 'T',
                'title' => Yii::t('app', '{team} are in the promotion conversation', ['team' => $team->name]),
                'body' => Yii::t('app', 'After {played} match(es), {team} sit {position}/{total} with {points} points. The supporters are starting to dream.', [
                    'played' => $played,
                    'team' => $team->name,
                    'position' => $position,
                    'total' => $total,
                    'points' => $points,
                ]),
                'link_url' => $standingUrl,
                'priority' => 1,
            ];
        }

        if ($total > 0 && $position >= max(1, $total - 2)) {
            return [
                'category' => NewsItem::CAT_SYSTEM,
                'icon' => '!',
                'title' => Yii::t('app', 'Pressure is rising around {team}', ['team' => $team->name]),
                'body' => Yii::t('app', '{team} are {position}/{total} after {played} match(es). The next decisions could define the season.', [
                    'team' => $team->name,
                    'position' => $position,
                    'total' => $total,
                    'played' => $played,
                ]),
                'link_url' => $standingUrl,
                'priority' => 1,
            ];
        }

        return null;
    }

    /** @return array{category:string, icon:string, title:string, body:string, link_url:string, priority:int}|null */
    private static function buildPlayerSpotlightNarrative(Team $team): ?array
    {
        $player = Player::find()
            ->where(['team_id' => $team->id])
            ->andWhere(['>=', 'form', 75])
            ->orderBy(['form' => SORT_DESC, 'general_skill' => SORT_DESC])
            ->one();

        if (!$player) {
            return null;
        }

        return [
            'category' => NewsItem::CAT_SYSTEM,
            'icon' => '*',
            'title' => Yii::t('app', '{player} is becoming a key figure', ['player' => $player->name]),
            'body' => Yii::t('app', '{player} is training with {form}% form and the staff believe he can influence the next matches.', [
                'player' => $player->name,
                'form' => (int) $player->form,
            ]),
            'link_url' => Url::to(['/player/view', 'id' => $player->id]),
            'priority' => 0,
        ];
    }

    /** @return array{category:string, icon:string, title:string, body:string, link_url:string, priority:int}|null */
    private static function buildSquadMoodNarrative(Team $team): ?array
    {
        $players = Player::find()->where(['team_id' => $team->id])->all();
        if (empty($players)) {
            return null;
        }

        $avgForm = (int) round(array_sum(array_map(static fn(Player $p): int => (int) $p->form, $players)) / count($players));
        $avgFreshness = (int) round(array_sum(array_map(static fn(Player $p): int => (int) $p->freshness, $players)) / count($players));

        if ($avgForm >= 70 && $avgFreshness >= 65) {
            return [
                'category' => NewsItem::CAT_SYSTEM,
                'icon' => '+',
                'title' => Yii::t('app', '{team} dressing room feels confident', ['team' => $team->name]),
                'body' => Yii::t('app', 'Average form is {form}% and freshness is {freshness}%. The group looks ready to push.', [
                    'form' => $avgForm,
                    'freshness' => $avgFreshness,
                ]),
                'link_url' => Url::to(['/training/index']),
                'priority' => 0,
            ];
        }

        if ($avgFreshness < 45) {
            return [
                'category' => NewsItem::CAT_SYSTEM,
                'icon' => '-',
                'title' => Yii::t('app', '{team} may need to manage energy', ['team' => $team->name]),
                'body' => Yii::t('app', 'Average freshness has dropped to {freshness}%. Rotation and training balance could matter this week.', [
                    'freshness' => $avgFreshness,
                ]),
                'link_url' => Url::to(['/training/index']),
                'priority' => 1,
            ];
        }

        return null;
    }

    /** @return array{category:string, icon:string, title:string, body:string, link_url:string, priority:int}|null */
    private static function buildRivalryMatchNarrative(Team $team): ?array
    {
        $fixture = Fixture::find()
            ->where(['status' => Fixture::STATUS_SCHEDULED])
            ->andWhere(['or', ['home_team_id' => $team->id], ['away_team_id' => $team->id]])
            ->andWhere(['>=', 'match_date', time()])
            ->andWhere(['<=', 'match_date', time() + 72 * 3600])
            ->orderBy(['match_date' => SORT_ASC])
            ->one();

        if (!$fixture) {
            return null;
        }

        $opponentId = ((int) $fixture->home_team_id === (int) $team->id)
            ? (int) $fixture->away_team_id
            : (int) $fixture->home_team_id;

        $rivalry = ClubRivalry::findBetween((int) $team->id, $opponentId);

        if (!$rivalry || (int) $rivalry->score < 30) {
            return null;
        }

        $opponent = Team::findOne($opponentId);
        $oppName  = $opponent->name ?? Yii::t('app', 'the opponent');
        $aId      = (int) $rivalry->team_a_id;
        $myWins   = ((int) $team->id === $aId) ? (int) $rivalry->team_a_wins : (int) $rivalry->team_b_wins;
        $oppWins  = ((int) $team->id === $aId) ? (int) $rivalry->team_b_wins : (int) $rivalry->team_a_wins;

        return [
            'category' => NewsItem::CAT_MATCH,
            'icon'     => 'R',
            'title'    => Yii::t('app', 'Derby time: {team} face rivals {opponent}', [
                'team'     => $team->name,
                'opponent' => $oppName,
            ]),
            'body'     => Yii::t('app', 'A familiar enemy awaits. {team} and {opponent} have met {matches} times. The head-to-head stands at {myWins}W-{draws}D-{oppWins}L in your favour.', [
                'team'     => $team->name,
                'opponent' => $oppName,
                'matches'  => (int) $rivalry->matches_played,
                'myWins'   => $myWins,
                'draws'    => (int) $rivalry->draws,
                'oppWins'  => $oppWins,
            ]),
            'link_url' => Url::to(['/fixture/view', 'id' => $fixture->id]),
            'priority' => 2,
        ];
    }

    /** @return array{category:string, icon:string, title:string, body:string, link_url:string, priority:int}|null */
    private static function buildWinStreakNarrative(Team $team): ?array
    {
        $streak = self::currentStreak((int) $team->id, 'win');
        if ($streak < 3) {
            return null;
        }

        return [
            'category' => NewsItem::CAT_MATCH,
            'icon'     => 'W',
            'title'    => Yii::t('app', '{team} on a {streak}-match winning streak', [
                'team'   => $team->name,
                'streak' => $streak,
            ]),
            'body'     => Yii::t('app', '{streak} consecutive wins have lifted the mood at {team}. Momentum is everything in football.', [
                'streak' => $streak,
                'team'   => $team->name,
            ]),
            'link_url' => Url::to(['/fixture/history']),
            'priority' => 2,
        ];
    }

    /** @return array{category:string, icon:string, title:string, body:string, link_url:string, priority:int}|null */
    private static function buildLosingStreakNarrative(Team $team): ?array
    {
        $streak = self::currentStreak((int) $team->id, 'loss');
        if ($streak < 3) {
            return null;
        }

        return [
            'category' => NewsItem::CAT_SYSTEM,
            'icon'     => '!',
            'title'    => Yii::t('app', 'Crisis at {team} after {streak} straight defeats', [
                'team'   => $team->name,
                'streak' => $streak,
            ]),
            'body'     => Yii::t('app', '{streak} consecutive losses are putting {team} under serious pressure. The board will be watching closely.', [
                'streak' => $streak,
                'team'   => $team->name,
            ]),
            'link_url' => Url::to(['/fixture/history']),
            'priority' => 2,
        ];
    }

    /** @return array{category:string, icon:string, title:string, body:string, link_url:string, priority:int}|null */
    private static function buildKeyInjuryNarrative(Team $team): ?array
    {
        $player = Player::find()
            ->where(['team_id' => $team->id])
            ->andWhere(['>', 'injury_weeks', 0])
            ->orderBy(['general_skill' => SORT_DESC])
            ->one();

        if (!$player) {
            return null;
        }

        return [
            'category' => NewsItem::CAT_SYSTEM,
            'icon'     => '+',
            'title'    => Yii::t('app', '{player} sidelined for {weeks} week(s)', [
                'player' => $player->name,
                'weeks'  => (int) $player->injury_weeks,
            ]),
            'body'     => Yii::t('app', '{player} (OVR {ovr}) is unavailable for the next {weeks} week(s). The squad depth will be tested.', [
                'player' => $player->name,
                'ovr'    => (int) $player->general_skill,
                'weeks'  => (int) $player->injury_weeks,
            ]),
            'link_url' => Url::to(['/player/view', 'id' => $player->id]),
            'priority' => 2,
        ];
    }

    /** @return array{category:string, icon:string, title:string, body:string, link_url:string, priority:int}|null */
    private static function buildReputationNarrative(Team $team): ?array
    {
        if (!$team->user_id) {
            return null;
        }

        $rep = ManagerReputation::findOne(['user_id' => (int) $team->user_id]);
        if (!$rep || (string) $rep->tier === ManagerReputation::TIER_UNKNOWN) {
            return null;
        }

        $tier  = (string) $rep->tier;
        $score = (int) $rep->score;

        $titleMap = [
            ManagerReputation::TIER_RISING    => Yii::t('app', '{team}: a rising force in the league', ['team' => $team->name]),
            ManagerReputation::TIER_RELIABLE  => Yii::t('app', '{team} building a reputation for consistency', ['team' => $team->name]),
            ManagerReputation::TIER_RESPECTED => Yii::t('app', '{team} manager is now a respected name', ['team' => $team->name]),
            ManagerReputation::TIER_ELITE     => Yii::t('app', '{team} manager has reached elite status', ['team' => $team->name]),
        ];

        $bodyMap = [
            ManagerReputation::TIER_RISING    => Yii::t('app', 'Reputation {score}/100. Others are starting to notice. Keep delivering results.', ['score' => $score]),
            ManagerReputation::TIER_RELIABLE  => Yii::t('app', 'Reputation {score}/100. The board trusts the project. Rivals know what to expect from your team.', ['score' => $score]),
            ManagerReputation::TIER_RESPECTED => Yii::t('app', 'Reputation {score}/100. Your track record speaks for itself. Bigger challenges lie ahead.', ['score' => $score]),
            ManagerReputation::TIER_ELITE     => Yii::t('app', 'Reputation {score}/100. You are among the finest managers in this league. Expectations are sky-high.', ['score' => $score]),
        ];

        if (!isset($titleMap[$tier])) {
            return null;
        }

        return [
            'category' => NewsItem::CAT_SYSTEM,
            'icon'     => 'E',
            'title'    => $titleMap[$tier],
            'body'     => $bodyMap[$tier],
            'link_url' => Url::to(['/user/profile']),
            'priority' => 0,
        ];
    }

    /** @return array{category:string, icon:string, title:string, body:string, link_url:string, priority:int}|null */
    private static function buildYouthBreakthroughNarrative(Team $team): ?array
    {
        $player = Player::find()
            ->where(['team_id' => $team->id])
            ->andWhere(['<=', 'age', 21])
            ->andWhere(['>=', 'form', 72])
            ->andWhere(['>=', 'general_skill', 60])
            ->orderBy(['general_skill' => SORT_DESC, 'form' => SORT_DESC])
            ->one();

        if (!$player) {
            return null;
        }

        return [
            'category' => NewsItem::CAT_SYSTEM,
            'icon'     => 'Y',
            'title'    => Yii::t('app', 'Young star {player} is ready to shine', ['player' => $player->name]),
            'body'     => Yii::t('app', '{player} is just {age} years old but is training at {form}% form. A future star in the making.', [
                'player' => $player->name,
                'age'    => (int) $player->age,
                'form'   => (int) $player->form,
            ]),
            'link_url' => Url::to(['/player/view', 'id' => $player->id]),
            'priority' => 0,
        ];
    }

    private static function currentStreak(int $teamId, string $type): int
    {
        $rows = Yii::$app->db->createCommand(
            'SELECT home_team_id, away_team_id, home_score, away_score
             FROM {{%fixture}}
             WHERE status = :finished
               AND home_score IS NOT NULL AND away_score IS NOT NULL
               AND (home_team_id = :t OR away_team_id = :t2)
             ORDER BY match_date DESC
             LIMIT 10',
            [':finished' => Fixture::STATUS_FINISHED, ':t' => $teamId, ':t2' => $teamId]
        )->queryAll();

        $streak = 0;
        foreach ($rows as $r) {
            $homeId = (int) $r['home_team_id'];
            $hs = (int) $r['home_score'];
            $as = (int) $r['away_score'];
            $isHome = $homeId === $teamId;

            $isWin  = $isHome ? $hs > $as : $as > $hs;
            $isLoss = $isHome ? $hs < $as : $as < $hs;

            $match = match ($type) {
                'win'  => $isWin,
                'loss' => $isLoss,
                default => false,
            };

            if (!$match) {
                break;
            }
            $streak++;
        }

        return $streak;
    }

    private static function alreadyCreatedToday(int $userId, string $title): bool
    {
        $start = (int) strtotime('today');
        return NewsItem::find()
            ->where(['user_id' => $userId, 'title' => $title])
            ->andWhere(['>=', 'created_at', $start])
            ->exists();
    }
}
