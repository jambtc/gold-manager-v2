<?php

declare(strict_types=1);

namespace app\components;

use app\models\Competition;
use app\models\NewsItem;
use app\models\Sponsor;
use app\models\Standing;
use app\models\Team;
use app\models\TeamSponsor;
use Yii;

class SponsorService
{
    public const WEEKS_PER_SEASON = 26;

    public static function contractDurationSeconds(int $durationSeasons): int
    {
        $seasons = max(1, $durationSeasons);
        return 7 * 24 * 3600 * self::WEEKS_PER_SEASON * $seasons;
    }

    public static function expireContracts(bool $withNews = true): int
    {
        $now = time();
        $contracts = TeamSponsor::find()
            ->alias('ts')
            ->with(['team', 'sponsor'])
            ->where(['ts.status' => TeamSponsor::STATUS_ACTIVE])
            ->andWhere(['<=', 'ts.ends_at', $now])
            ->all();

        $expired = 0;
        foreach ($contracts as $contract) {
            $contract->status = TeamSponsor::STATUS_EXPIRED;
            if (!$contract->save(false, ['status'])) {
                continue;
            }
            $expired++;

            if ($withNews && $contract->team?->user_id && $contract->sponsor) {
                UserLanguage::run((int) $contract->team->user_id, static fn () => NewsService::create(
                    (int) $contract->team->user_id,
                    NewsItem::CAT_FINANCE,
                    '!',
                    Yii::t('app', 'Sponsor contract expired'),
                    sprintf(Yii::t('app', 'The contract with %s has ended. Consider a new sponsor offer.'), $contract->sponsor->name),
                    Yii::$app->urlManager->createUrl(['/sponsor/index']),
                    1
                ));
            }
        }

        return $expired;
    }

    public static function getActiveContractForTeam(int $teamId): ?TeamSponsor
    {
        return TeamSponsor::find()
            ->with('sponsor')
            ->where(['team_id' => $teamId, 'status' => TeamSponsor::STATUS_ACTIVE])
            ->andWhere(['>', 'ends_at', time()])
            ->orderBy(['ends_at' => SORT_DESC, 'id' => SORT_DESC])
            ->one();
    }

    /**
     * Team prestige score 0..100 based on tier, ranking and budget.
     */
    public static function computeTeamPrestige(Team $team): int
    {
        $standing = Standing::find()
            ->with('competition')
            ->where(['team_id' => $team->id])
            ->orderBy(['updated_at' => SORT_DESC, 'id' => SORT_DESC])
            ->one();

        $tierScore = 30;
        $rankScore = 10;
        if ($standing && $standing->competition) {
            $tierScore = match ((int) $standing->competition->tier) {
                Competition::TIER_A => 70,
                Competition::TIER_B => 50,
                default => 30,
            };

            $table = Standing::find()
                ->where(['competition_id' => $standing->competition_id])
                ->orderBy([
                    'points' => SORT_DESC,
                    new \yii\db\Expression('(goals_for - goals_against) DESC'),
                    'goals_for' => SORT_DESC,
                    'team_id' => SORT_ASC,
                ])
                ->all();

            $position = 1;
            $count = count($table);
            foreach ($table as $idx => $row) {
                if ((int) $row->team_id === (int) $team->id) {
                    $position = $idx + 1;
                    break;
                }
            }

            if ($count > 1) {
                $ratio = 1 - (($position - 1) / ($count - 1)); // 1=first, 0=last
                $rankScore = (int) round($ratio * 20);
            } else {
                $rankScore = 20;
            }
        }

        $budgetScore = (int) min(10, floor(max(0, (int) $team->budget) / 1_000_000));

        return max(0, min(100, $tierScore + $rankScore + $budgetScore));
    }

    public static function findAvailableSponsorsForTeam(Team $team): array
    {
        $prestige = self::computeTeamPrestige($team);

        return Sponsor::find()
            ->where(['<=', 'prestige_required', $prestige])
            ->orderBy(['base_payment' => SORT_DESC, 'id' => SORT_ASC])
            ->all();
    }

    public static function weeklyInstallment(?TeamSponsor $contract): int
    {
        if (!$contract || !$contract->sponsor) {
            return 0;
        }
        return (int) round(((int) $contract->sponsor->base_payment) / self::WEEKS_PER_SEASON);
    }

    /**
     * @return TeamSponsor[]
     */
    public static function getActiveOffers(int $teamId): array
    {
        return TeamSponsor::find()
            ->with('sponsor')
            ->where(['team_id' => $teamId, 'status' => TeamSponsor::STATUS_OFFERED])
            ->andWhere(['>', 'ends_at', time()])
            ->orderBy(['ends_at' => SORT_ASC])
            ->all();
    }

    public static function getActiveOffer(int $teamId): ?TeamSponsor
    {
        $offers = self::getActiveOffers($teamId);
        return $offers[0] ?? null;
    }

    public static function ensureOffersForTeam(Team $team, int $count = 3): int
    {
        $existing = self::getActiveOffers((int) $team->id);
        $existingSponsorIds = array_map(fn(TeamSponsor $o) => (int) $o->sponsor_id, $existing);

        if (count($existing) >= $count) {
            return 0;
        }

        $available = self::findAvailableSponsorsForTeam($team);
        $available = array_values(array_filter(
            $available,
            static fn(Sponsor $s): bool => !in_array((int) $s->id, $existingSponsorIds, true)
        ));
        if (empty($available)) {
            return 0;
        }

        shuffle($available);
        $toCreate = min(count($available), $count - count($existing));
        $offerHours = (int) (getenv('GM_SPONSOR_OFFER_HOURS') ?: 4);
        $staggerMinutes = (int) (getenv('GM_SPONSOR_OFFER_STAGGER_MINUTES') ?: 15);
        $now = time();
        $created = 0;

        for ($i = 0; $i < $toCreate; $i++) {
            $sponsor = $available[$i];
            $offer = new TeamSponsor();
            $offer->team_id = (int) $team->id;
            $offer->sponsor_id = (int) $sponsor->id;
            $offer->signed_at = $now;
            $offer->ends_at = $now + ($offerHours * 3600) + ($i * $staggerMinutes * 60);
            $offer->status = TeamSponsor::STATUS_OFFERED;
            $offer->save(false);
            $created++;
        }

        return $created;
    }

    public static function createOfferForTeam(Team $team, ?int $excludeSponsorId = null): ?TeamSponsor
    {
        $available = self::findAvailableSponsorsForTeam($team);
        $existingSponsorIds = array_map(
            fn(TeamSponsor $o) => (int) $o->sponsor_id,
            self::getActiveOffers((int) $team->id)
        );
        if ($excludeSponsorId !== null) {
            $existingSponsorIds[] = $excludeSponsorId;
        }
        $available = array_values(array_filter(
            $available,
            static fn(Sponsor $s): bool => !in_array((int) $s->id, $existingSponsorIds, true)
        ));
        if (empty($available)) {
            return null;
        }

        $sponsor = $available[array_rand($available)];
        $offerHours = (int) (getenv('GM_SPONSOR_OFFER_HOURS') ?: 4);

        $offer = new TeamSponsor();
        $offer->team_id = (int) $team->id;
        $offer->sponsor_id = (int) $sponsor->id;
        $offer->signed_at = time();
        $offer->ends_at = time() + $offerHours * 3600;
        $offer->status = TeamSponsor::STATUS_OFFERED;
        $offer->save(false);

        return $offer;
    }

    public static function acceptOffer(int $teamId, int $teamSponsorId): ?TeamSponsor
    {
        $offer = TeamSponsor::findOne([
            'id' => $teamSponsorId,
            'team_id' => $teamId,
            'status' => TeamSponsor::STATUS_OFFERED,
        ]);
        if (!$offer || !$offer->sponsor) {
            return null;
        }
        if ((int) $offer->ends_at <= time()) {
            return null;
        }

        $currentActive = self::getActiveContractForTeam($teamId);
        if ($currentActive) {
            $currentActive->status = TeamSponsor::STATUS_TERMINATED;
            $currentActive->ends_at = time();
            $currentActive->save(false, ['status', 'ends_at']);
        }

        TeamSponsor::updateAll(
            ['status' => TeamSponsor::STATUS_EXPIRED],
            ['and', ['team_id' => $teamId, 'status' => TeamSponsor::STATUS_OFFERED], ['!=', 'id', $offer->id]]
        );

        $offer->status = TeamSponsor::STATUS_ACTIVE;
        $offer->signed_at = time();
        $offer->ends_at = time() + 365 * 86400;
        $offer->save(false, ['status', 'signed_at', 'ends_at']);

        return $offer;
    }

    public static function processExpiredOffers(): int
    {
        $now = time();
        $expired = TeamSponsor::find()
            ->with(['team', 'sponsor'])
            ->where(['status' => TeamSponsor::STATUS_OFFERED])
            ->andWhere(['<=', 'ends_at', $now])
            ->all();

        $rotated = 0;
        foreach ($expired as $offer) {
            $offer->status = TeamSponsor::STATUS_EXPIRED;
            $offer->save(false, ['status']);
            $rotated++;
        }

        $teamsWithoutOffers = Team::find()
            ->alias('t')
            ->leftJoin(TeamSponsor::tableName() . ' ts', 't.id = ts.team_id AND ts.status IN (:a, :o) AND ts.ends_at > :now', [
                ':a' => TeamSponsor::STATUS_ACTIVE,
                ':o' => TeamSponsor::STATUS_OFFERED,
                ':now' => $now,
            ])
            ->where(['ts.id' => null])
            ->all();

        foreach ($teamsWithoutOffers as $team) {
            $created = self::ensureOffersForTeam($team, 5);
            if ($created > 0 && $team->user_id) {
                UserLanguage::run((int) $team->user_id, static fn () => NewsService::create(
                    (int) $team->user_id,
                    NewsItem::CAT_FINANCE,
                    '🤝',
                    Yii::t('app', 'New sponsor proposals available'),
                    Yii::t('app', 'Check the new sponsor offers for your club!'),
                    Yii::$app->urlManager->createUrl(['/sponsor/index']),
                    1
                ));
            }
        }

        return $rotated;
    }
}
