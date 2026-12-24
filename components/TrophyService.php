<?php

declare(strict_types=1);

namespace app\components;

use app\models\ManagerTrophy;
use app\models\NewsItem;
use Yii;
use yii\helpers\Url;

/**
 * SIP-0128: awards trophies and creates corresponding news items.
 */
final class TrophyService
{
    /**
     * Awards a trophy. Dedup by (user_id, type, season, team_id).
     * Returns true if a new trophy was created.
     */
    public static function award(
        int     $userId,
        string  $type,
        int     $season,
        ?int    $teamId,
        ?int    $competitionId,
        string  $description
    ): bool {
        $teamIdKey = $teamId ?? 0;

        $exists = ManagerTrophy::find()
            ->where([
                'user_id' => $userId,
                'type'    => $type,
                'season'  => $season,
                'team_id' => $teamIdKey,
            ])
            ->exists();

        if ($exists) {
            return false;
        }

        $trophy                 = new ManagerTrophy();
        $trophy->user_id        = $userId;
        $trophy->type           = $type;
        $trophy->season         = $season;
        $trophy->competition_id = $competitionId;
        $trophy->team_id        = $teamIdKey ?: null;
        $trophy->description    = $description;
        $trophy->earned_at      = time();

        if (!$trophy->save(false)) {
            return false;
        }

        $meta = ManagerTrophy::meta($type);

        try {
            NotificationService::notify(
                $userId,
                NewsItem::CAT_SYSTEM,
                $meta['icon'],
                UserLanguage::run($userId, static fn (): string => Yii::t('app', 'New trophy: {label}', ['label' => $meta['label']])),
                $description,
                Url::to(['/user/trophies']),
                1,
                null
            );
        } catch (\Throwable) {}

        return true;
    }

    /**
     * Maps achievement codes to trophy types.
     * Called from AchievementService after an achievement is unlocked.
     */
    public static function maybeFromAchievement(int $userId, string $code, int $season): void
    {
        $map = [
            'season_title'            => ManagerTrophy::TYPE_CHAMPION,
            'first_promotion'         => ManagerTrophy::TYPE_PROMOTION,
            'unbeaten_5'              => ManagerTrophy::TYPE_UNBEATEN_RUN,
            'win_10'                  => ManagerTrophy::TYPE_MILESTONE_WINS,
            'win_50'                  => ManagerTrophy::TYPE_MILESTONE_WINS,
            'cross_series_champion'   => ManagerTrophy::TYPE_CROSS_SERIES_CHAMPION,
            'cross_series_runner_up'  => ManagerTrophy::TYPE_CROSS_SERIES_RUNNER,
        ];

        if (!isset($map[$code])) {
            return;
        }

        $descriptions = [
            'season_title'           => Yii::t('app', 'Won the league title in season {season}.', ['season' => $season]),
            'first_promotion'        => Yii::t('app', 'Promoted to a higher division in season {season}.', ['season' => $season]),
            'unbeaten_5'             => Yii::t('app', 'Went 5+ matches unbeaten in season {season}.', ['season' => $season]),
            'win_10'                 => Yii::t('app', 'Reached 10 career victories.'),
            'win_50'                 => Yii::t('app', 'Reached 50 career victories.'),
            'cross_series_champion'  => Yii::t('app', 'Won the Champions Playoff in season {season}.', ['season' => $season]),
            'cross_series_runner_up' => Yii::t('app', 'Reached the Champions Playoff final in season {season}.', ['season' => $season]),
        ];

        try {
            self::award(
                $userId,
                $map[$code],
                $season,
                null,
                null,
                $descriptions[$code] ?? $code
            );
        } catch (\Throwable) {}
    }

    /** @return ManagerTrophy[] newest first */
    public static function forUser(int $userId, int $limit = 50): array
    {
        return ManagerTrophy::find()
            ->where(['user_id' => $userId])
            ->orderBy(['earned_at' => SORT_DESC])
            ->limit($limit)
            ->all();
    }

    public static function countForUser(int $userId): int
    {
        return (int) ManagerTrophy::find()->where(['user_id' => $userId])->count();
    }
}
