<?php

declare(strict_types=1);

namespace app\components;

use app\models\Contract;
use Yii;

/**
 * Issue #100: active contracts whose first season is earlier than the season they were
 * created in. Every faulty source counted from season 1 instead of the current season
 * (the player seeder used a fixed season 1; the contracts page took the minimum season of
 * all competitions, i.e. the friendly/test ones stuck at 1), so the fix shifts start and end
 * forward by (creation season - 1), keeping the intended length.
 *
 * The creation season comes from the rollover times recorded in standing_archive
 * (season N archived at the N -> N+1 rollover), minus a margin because the rollover seeds
 * new teams a few seconds before it archives the table.
 */
final class ContractSeasonRepair
{
    public const ROLLOVER_MARGIN_SECONDS = 600;

    /**
     * Start timestamp of each season from 2 on: [season => timestamp], ascending.
     *
     * @return array<int,int>
     */
    public static function seasonStarts(): array
    {
        $rows = Yii::$app->db->createCommand(
            'SELECT season, MIN(archived_at) AS archived FROM {{%standing_archive}} GROUP BY season ORDER BY season'
        )->queryAll();

        $starts = [];
        foreach ($rows as $row) {
            $starts[(int) $row['season'] + 1] = (int) $row['archived'] - self::ROLLOVER_MARGIN_SECONDS;
        }

        return $starts;
    }

    /**
     * Season that was being played at $timestamp.
     *
     * @param array<int,int> $seasonStarts [season => start timestamp], from season 2 on
     */
    public static function seasonAt(int $timestamp, array $seasonStarts): int
    {
        $season = 1;
        foreach ($seasonStarts as $number => $start) {
            if ($timestamp >= $start) {
                $season = max($season, $number);
            }
        }

        return $season;
    }

    /**
     * Shifts the faulty active contracts. Returns how many were changed.
     *
     * @param array<int,int>|null $seasonStarts defaults to seasonStarts()
     * @param int[]|null          $onlyIds      restricts the repair to these contracts (tests)
     */
    public static function repair(?array $seasonStarts = null, ?array $onlyIds = null): int
    {
        $seasonStarts ??= self::seasonStarts();
        if ($seasonStarts === []) {
            return 0;
        }

        $firstStart = min($seasonStarts);
        $rows = Contract::find()
            ->select(['id', 'season_start', 'created_at'])
            ->where(['status' => Contract::STATUS_ACTIVE])
            ->andWhere(['>=', 'created_at', $firstStart])
            ->andFilterWhere(['id' => $onlyIds])
            ->asArray()
            ->all();

        $changed = 0;
        foreach ($rows as $row) {
            $createdIn = self::seasonAt((int) $row['created_at'], $seasonStarts);
            if ((int) $row['season_start'] >= $createdIn) {
                continue;
            }
            $shift = $createdIn - 1;
            $changed += Yii::$app->db->createCommand(
                'UPDATE {{%contract}} SET season_start = season_start + :s, season_end = season_end + :s WHERE id = :id',
                [':s' => $shift, ':id' => (int) $row['id']]
            )->execute();
        }

        return $changed;
    }
}
