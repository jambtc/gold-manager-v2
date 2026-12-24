<?php

declare(strict_types=1);

namespace app\components;

use app\models\Competition;
use app\models\GameSetting;
use app\models\LeaguePrizeSettingsForm;
use app\models\NewsItem;
use app\models\Team;
use app\models\TeamTransaction;
use Yii;

/**
 * SIP-0224 — end-of-season league prize money and achievement rewards.
 *
 * Amounts live in game_setting (admin-editable); this service reads them (with built-in
 * defaults as a safety net), pays the human finishers by division tier and position, and
 * records each payout in league_prize_payout so a rollover re-run never double-pays.
 */
final class LeaguePrizeService
{
    /** How many finishing positions earn a prize. */
    private const PAID_POSITIONS = 3;

    /** Fallback amounts if a setting row is missing. tier => [pos1, pos2, pos3]. */
    private const DEFAULT_POSITION = [
        1 => [5000000, 2000000, 1000000],
        2 => [2000000, 800000, 400000],
        3 => [800000, 300000, 150000],
    ];

    private const DEFAULT_ACHIEVEMENT_REWARD = 25000;

    public static function positionKey(int $tier, int $position): string
    {
        return "prize.season.tier{$tier}.pos{$position}";
    }

    public static function positionPrize(int $tier, int $position): int
    {
        $fallback = self::DEFAULT_POSITION[$tier][$position - 1] ?? 0;

        return GameSetting::getInt(self::positionKey($tier, $position), $fallback);
    }

    public static function achievementReward(): int
    {
        return GameSetting::getInt('prize.achievement.reward', self::DEFAULT_ACHIEVEMENT_REWARD);
    }

    /**
     * Persist one validated admin edit and send at most one League broadcast.
     *
     * @return array{changed:int,notified:int}
     */
    public static function updateSettings(LeaguePrizeSettingsForm $form, int $updatedBy): array
    {
        if (!$form->validate()) {
            throw new \InvalidArgumentException('League prize settings are invalid.');
        }

        $db = Yii::$app->db;
        $transaction = $db->beginTransaction();
        // Each change line is built later, in the language of each manager.
        /** @var list<callable(): string> $changes */
        $changes = [];
        $notified = 0;

        try {
            foreach ([1, 2, 3] as $tier) {
                foreach ([1, 2, 3] as $position) {
                    $key = self::positionKey($tier, $position);
                    $old = self::positionPrize($tier, $position);
                    $new = $form->positionAmount($tier, $position);
                    if (GameSetting::setInt($key, $new, $updatedBy)) {
                        $changes[] = static fn (): string => Yii::t('app', 'Division {tier}, position {position}: €{old} -> €{new}', [
                            'tier' => $tier,
                            'position' => $position,
                            'old' => number_format($old, 0, ',', '.'),
                            'new' => number_format($new, 0, ',', '.'),
                        ]);
                    }
                }
            }

            $oldReward = self::achievementReward();
            $newReward = $form->achievementAmount();
            if (GameSetting::setInt('prize.achievement.reward', $newReward, $updatedBy)) {
                $changes[] = static fn (): string => Yii::t('app', 'Achievement reward: €{old} -> €{new}', [
                    'old' => number_format($oldReward, 0, ',', '.'),
                    'new' => number_format($newReward, 0, ',', '.'),
                ]);
            }

            if ($changes !== []) {
                $notified = NewsService::broadcastLocalized(
                    NewsItem::CAT_SYSTEM,
                    '📢',
                    static fn (): array => [
                        Yii::t('app', 'The League has updated the prize money'),
                        implode("\n", array_map(static fn (callable $line): string => $line(), $changes)),
                    ],
                    '',
                    1
                );
            }

            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        return ['changed' => count($changes), 'notified' => $notified];
    }

    /**
     * Pay the position prizes for a finished league season.
     *
     * @param int[] $rankedTeamIds finishing order, index 0 = champion.
     * @return int number of teams actually paid.
     */
    public static function payForCompetitionSeason(Competition $competition, array $rankedTeamIds, int $season): int
    {
        $tier = (int) $competition->tier;
        if ($tier < 1 || (string) $competition->type !== 'league') {
            return 0;
        }

        $paid = 0;
        for ($position = 1; $position <= self::PAID_POSITIONS; $position++) {
            if (!isset($rankedTeamIds[$position - 1])) {
                break;
            }
            $teamId = (int) $rankedTeamIds[$position - 1];
            $team = Team::findOne($teamId);
            if ($team === null || (int) $team->is_cpu === 1 || !$team->user_id) {
                continue; // humans only
            }
            $amount = self::positionPrize($tier, $position);
            if ($amount <= 0) {
                continue;
            }
            if (self::payOnce($competition, $season, $team, $position, $amount)) {
                $paid++;
            }
        }

        return $paid;
    }

    /** Credit one team once, guarded by the league_prize_payout ledger. */
    private static function payOnce(Competition $competition, int $season, Team $team, int $position, int $amount): bool
    {
        $db = Yii::$app->db;

        $already = (new \yii\db\Query())
            ->from('{{%league_prize_payout}}')
            ->where(['competition_id' => (int) $competition->id, 'season' => $season, 'team_id' => (int) $team->id])
            ->exists();
        if ($already) {
            return false;
        }

        $now = time();
        $tx = $db->beginTransaction();
        try {
            $db->createCommand()->insert('{{%league_prize_payout}}', [
                'competition_id' => (int) $competition->id,
                'season'         => $season,
                'team_id'        => (int) $team->id,
                'position'       => $position,
                'amount'         => $amount,
                'paid_at'        => $now,
            ])->execute();

            $db->createCommand()->update(
                '{{%team}}',
                ['budget' => new \yii\db\Expression('budget + :a', [':a' => $amount]), 'updated_at' => $now],
                ['id' => (int) $team->id]
            )->execute();

            TeamTransaction::log(
                (int) $team->id,
                TeamTransaction::CAT_SEASON_PRIZE,
                $amount,
                Yii::t('app', '{competition} prize: position {position}, season {season}', [
                    'competition' => $competition->name,
                    'position' => $position,
                    'season' => $season,
                ]),
                TeamTransaction::WALLET_BUDGET,
                $now
            );

            $tx->commit();
        } catch (\Throwable $e) {
            $tx->rollBack();
            // A concurrent rollover may have inserted the ledger row first: treat as paid.
            Yii::warning('League prize skipped: ' . $e->getMessage(), __METHOD__);
            return false;
        }

        try {
            UserLanguage::run((int) $team->user_id, static fn (): int => NewsService::create(
                (int) $team->user_id,
                NewsItem::CAT_FINANCE,
                '🏆',
                Yii::t('app', 'League prize: {pos}° place', ['pos' => $position]),
                Yii::t('app', '{comp} season {season}: your club received €{amount}.', [
                    'comp'   => $competition->name,
                    'season' => $season,
                    'amount' => number_format($amount, 0, ',', '.'),
                ]),
                '',
                1
            ));
        } catch (\Throwable) {
        }

        return true;
    }
}
