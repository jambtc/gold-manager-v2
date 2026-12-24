<?php

declare(strict_types=1);

namespace app\components;

use app\models\Competition;
use app\models\Fixture;
use app\models\FriendlyChallenge;
use app\models\NewsItem;
use app\models\Team;

class FriendlyChallengeService
{
    private const DEFAULT_MAX_FRIENDLIES_PER_WEEK = 1000;
    private const DEFAULT_FRIENDLY_DAY = 4;   // Thu
    private const DEFAULT_FRIENDLY_HOUR = 15; // 15:00
    private const DEFAULT_FRIENDLY_SLOT_SEARCH_LIMIT = 20;

    public static function friendlySlotSearchLimit(): int
    {
        $raw = trim((string) getenv('GM_FRIENDLY_SLOT_SEARCH_LIMIT'));
        if ($raw === '') {
            return self::DEFAULT_FRIENDLY_SLOT_SEARCH_LIMIT;
        }
        return max(1, min(100, (int) $raw));
    }

    /**
     * True if teamId has any non-finished friendly on the same calendar day as $slotTs.
     * Two matches may never be played on the same day (SIP-0138).
     */
    public static function hasFriendlySlotConflict(int $teamId, int $slotTs, ?int $excludeFixtureId = null): bool
    {
        [$dayStart, $dayEnd] = FixtureScheduleHelper::italianDayBounds($slotTs);

        $q = Fixture::find()
            ->alias('f')
            ->innerJoin(Competition::tableName() . ' c', 'c.id = f.competition_id')
            ->where(['c.type' => 'friendly'])
            ->andWhere(['!=', 'f.status', Fixture::STATUS_FINISHED])
            ->andWhere(['or', ['f.home_team_id' => $teamId], ['f.away_team_id' => $teamId]])
            ->andWhere(['between', 'f.match_date', $dayStart, $dayEnd]);

        if ($excludeFixtureId !== null) {
            $q->andWhere(['!=', 'f.id', $excludeFixtureId]);
        }

        return $q->exists();
    }

    /**
     * Returns the first timestamp >= $startTs where both teams have no friendly on the same day.
     * Advances in steps of 1 calendar day. Returns null if limit is reached.
     */
    public static function findFreeSlot(int $homeTeamId, int $awayTeamId, int $startTs): ?int
    {
        $limit     = self::friendlySlotSearchLimit();
        $candidate = $startTs;

        for ($i = 0; $i < $limit; $i++) {
            if (!self::hasFriendlySlotConflict($homeTeamId, $candidate)
                && !self::hasFriendlySlotConflict($awayTeamId, $candidate)) {
                return $candidate;
            }
            $candidate = FixtureScheduleHelper::addItalianDays($candidate, 1);
        }

        return null;
    }

    public static function maxFriendliesPerWeek(): int
    {
        $raw = getenv('GM_MAX_FRIENDLIES_PER_WEEK');
        if ($raw === false || $raw === '') {
            return self::DEFAULT_MAX_FRIENDLIES_PER_WEEK;
        }
        $parsed = (int) $raw;
        return max(1, $parsed);
    }

    public static function nextFriendlySlot(?int $fromTs = null, ?int $teamId = null, ?int $awayTeamId = null): int
    {
        $ts = $fromTs ?? time();
        $friendlyDow = self::friendlyDayOfWeek();
        $friendlyHour = self::friendlyHour();
        $candidate = FixtureScheduleHelper::nextItalianWeekdayAtHour(
            $ts,
            $friendlyDow,
            $friendlyHour,
            3600
        );

        $limit = self::friendlySlotSearchLimit();
        for ($attempt = 0; $attempt < $limit; $attempt++) {
            if (self::hasOfficialMatchOnDay($candidate, $teamId)
                || self::hasOfficialMatchOnDay($candidate, $awayTeamId)) {
                $candidate = FixtureScheduleHelper::addItalianDaysAtHour($candidate, 1, $friendlyHour);
                continue;
            }
            if ($teamId !== null && self::hasFriendlySlotConflict($teamId, $candidate)) {
                $candidate = FixtureScheduleHelper::addItalianDaysAtHour($candidate, 1, $friendlyHour);
                continue;
            }
            if ($awayTeamId !== null && self::hasFriendlySlotConflict($awayTeamId, $candidate)) {
                $candidate = FixtureScheduleHelper::addItalianDaysAtHour($candidate, 1, $friendlyHour);
                continue;
            }
            return $candidate;
        }

        return $candidate;
    }

    private static function hasOfficialMatchOnDay(int $ts, ?int $teamId): bool
    {
        if ($teamId === null) {
            return false;
        }
        [$dayStart, $dayEnd] = FixtureScheduleHelper::italianDayBounds($ts);

        $query = \app\models\Fixture::find()
            ->alias('f')
            ->innerJoin(\app\models\Competition::tableName() . ' c', 'c.id = f.competition_id')
            ->andWhere(['c.type' => [
                \app\models\Competition::TYPE_LEAGUE,
                \app\models\Competition::TYPE_CUP,
                \app\models\Competition::TYPE_PLAYOFF,
            ]])
            ->andWhere(['between', 'f.match_date', $dayStart, $dayEnd]);

        if ($teamId) {
            $query->andWhere(['or', ['f.home_team_id' => $teamId], ['f.away_team_id' => $teamId]]);
        }

        return $query->exists();
    }

    private static function friendlyDayOfWeek(): int
    {
        $raw = trim((string) getenv('GM_FRIENDLY_SLOT_DOW'));
        if ($raw === '') {
            return self::DEFAULT_FRIENDLY_DAY;
        }
        $d = (int) $raw;
        return ($d >= 1 && $d <= 7) ? $d : self::DEFAULT_FRIENDLY_DAY;
    }

    private static function friendlyHour(): int
    {
        $raw = trim((string) getenv('GM_FRIENDLY_SLOT_HOUR'));
        if ($raw === '') {
            return self::DEFAULT_FRIENDLY_HOUR;
        }
        $h = (int) $raw;
        return ($h >= 0 && $h <= 23) ? $h : self::DEFAULT_FRIENDLY_HOUR;
    }

    /**
     * @return array{0:int,1:int}
     */
    public static function weekBounds(int $ts): array
    {
        return FixtureScheduleHelper::italianWeekBounds($ts);
    }

    public static function hasWeeklyFriendlyCommitment(int $teamId, int $ts, ?int $excludeChallengeId = null): bool
    {
        [$start, $end] = self::weekBounds($ts);
        $maxWeekly = self::maxFriendliesPerWeek();

        $fixtureCount = (int) Fixture::find()
            ->alias('f')
            ->innerJoin(Competition::tableName() . ' c', 'c.id = f.competition_id')
            ->where(['c.type' => 'friendly'])
            ->andWhere(['between', 'f.match_date', $start, $end])
            ->andWhere(['or', ['f.home_team_id' => $teamId], ['f.away_team_id' => $teamId]])
            ->count();
        if ($fixtureCount >= $maxWeekly) {
            return true;
        }

        $challengeCount = (int) FriendlyChallenge::find()
            ->where([
                'or',
                ['status' => FriendlyChallenge::STATUS_PENDING],
                [
                    'and',
                    ['status' => FriendlyChallenge::STATUS_ACCEPTED],
                    ['fixture_id' => null],
                ],
            ])
            ->andWhere(['between', 'proposed_at', $start, $end])
            ->andWhere(['or', ['challenger_id' => $teamId], ['challenged_id' => $teamId]])
            ->andFilterWhere(['!=', 'id', $excludeChallengeId])
            ->count();

        return ($fixtureCount + $challengeCount) >= $maxWeekly;
    }

    public static function averageFreshness(Team $team): float
    {
        $players = $team->players;
        if (empty($players)) {
            return 100.0;
        }
        $sum = 0;
        foreach ($players as $p) {
            $sum += (int) $p->freshness;
        }
        return $sum / max(1, count($players));
    }

    public static function expirePendingChallenges(): int
    {
        $deadline = time() - 86400;
        $expiredItems = FriendlyChallenge::find()
            ->with(['challenger'])
            ->where(['status' => FriendlyChallenge::STATUS_PENDING])
            ->andWhere(['<=', 'created_at', $deadline])
            ->all();

        $count = 0;
        foreach ($expiredItems as $challenge) {
            $challenge->status = FriendlyChallenge::STATUS_EXPIRED;
            $challenge->decline_reason = 'Nessuna risposta entro 24 ore';
            $challenge->responded_at = time();
            if (!$challenge->save(false, ['status', 'decline_reason', 'responded_at'])) {
                continue;
            }
            $count++;

            if ($challenge->challenger && $challenge->challenger->user_id) {
                $userId = (int) $challenge->challenger->user_id;
                UserLanguage::run($userId, static function () use ($userId): void {
                    $title = \Yii::t('app', 'Friendly challenge expired');
                    $body = \Yii::t('app', 'Your challenge received no reply within 24 hours.');
                    NotificationService::notify(
                        $userId, NewsItem::CAT_FRIENDLY, 'T',
                        $title,
                        $body,
                        \Yii::$app->urlManager->createUrl(['/friendly/index']), 0,
                        "📩 <b>" . NotificationService::tgEscape($title) . "</b>\n" . NotificationService::tgEscape($body)
                    );
                });
            }
        }

        return $count;
    }

    public static function ensureFriendlyCompetition(): Competition
    {
        $comp = Competition::findOne(['type' => 'friendly']);
        if ($comp) {
            return $comp;
        }

        $comp = new Competition();
        $comp->name = 'Amichevoli';
        $comp->type = 'friendly';
        $comp->season = 1;
        $comp->tier = Competition::TIER_C;
        $comp->group_number = 0;
        $comp->save(false);

        return $comp;
    }

    public static function createFixtureForChallenge(FriendlyChallenge $challenge): Fixture
    {
        $comp = self::ensureFriendlyCompetition();

        $stadium = \app\models\Stadium::findOne(['team_id' => $challenge->challenger_id]);
        $ticketPrice = (int) ($stadium->friendly_ticket_price ?? 10);

        $fixture = new Fixture();
        $fixture->competition_id = (int) $comp->id;
        $fixture->home_team_id = (int) $challenge->challenger_id;
        $fixture->away_team_id = (int) $challenge->challenged_id;
        $fixture->match_date = (int) $challenge->proposed_at;
        $fixture->status = Fixture::STATUS_SCHEDULED;
        $fixture->home_score = 0;
        $fixture->away_score = 0;
        $fixture->play_to_penalties = (int) $challenge->play_to_penalties;
        $fixture->friendly_ticket_price = $ticketPrice;
        $fixture->language = Fixture::langFromHomeTeam((int) $challenge->challenger_id);
        $fixture->save(false);

        return $fixture;
    }

    public static function syncPlayedStatus(): int
    {
        $accepted = FriendlyChallenge::find()
            ->alias('fc')
            ->innerJoin(Fixture::tableName() . ' f', 'f.id = fc.fixture_id')
            ->where(['fc.status' => FriendlyChallenge::STATUS_ACCEPTED, 'f.status' => Fixture::STATUS_FINISHED])
            ->all();

        $count = 0;
        foreach ($accepted as $item) {
            $item->status = FriendlyChallenge::STATUS_PLAYED;
            if ($item->save(false, ['status'])) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Force a scheduled/playing friendly to restart from pre-match now.
     *
     * @return array{ok:bool,fixtureId:int,message:string}
     */
    public static function forceStartNow(int $challengeId): array
    {
        $challenge = FriendlyChallenge::find()
            ->with(['fixture.competition'])
            ->where([
                'id' => $challengeId,
                'status' => FriendlyChallenge::STATUS_ACCEPTED,
            ])
            ->one();

        if (!$challenge || !$challenge->fixture) {
            return ['ok' => false, 'fixtureId' => 0, 'message' => 'Friendly not found'];
        }

        $fixture = $challenge->fixture;
        if ($fixture->competition?->type !== 'friendly') {
            return ['ok' => false, 'fixtureId' => (int) $fixture->id, 'message' => 'Not a friendly fixture'];
        }

        if ((int) $fixture->status === Fixture::STATUS_FINISHED) {
            return ['ok' => false, 'fixtureId' => (int) $fixture->id, 'message' => 'Fixture already finished'];
        }

        if (!in_array((int) $fixture->status, [Fixture::STATUS_SCHEDULED, Fixture::STATUS_PLAYING], true)) {
            return ['ok' => false, 'fixtureId' => (int) $fixture->id, 'message' => 'Fixture is not startable'];
        }

        \app\models\MatchState::deleteAll(['fixture_id' => (int) $fixture->id]);
        \app\models\MatchEvent::deleteAll(['fixture_id' => (int) $fixture->id]);

        $fixture->match_date = time() - 5;
        $fixture->status = Fixture::STATUS_SCHEDULED;
        $fixture->save(false, ['match_date', 'status']);

        return ['ok' => true, 'fixtureId' => (int) $fixture->id, 'message' => 'Forced pre-match armed'];
    }
}
