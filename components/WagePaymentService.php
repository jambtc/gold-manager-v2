<?php

declare(strict_types=1);

namespace app\components;

use app\models\NewsItem;
use app\models\Team;
use app\models\TeamTransaction;
use app\models\TeamWageDue;
use Yii;

/**
 * SIP-0317: a managed team pays its player wages itself.
 *
 * On pay day the wages become a due with a 48h window. Paying in time lifts the
 * first team's morale a little; when the window closes the wages are charged anyway
 * (the economy cannot wait) and morale drops harder. Repeated outcomes weigh more.
 * CPU teams and staff wages keep the automatic weekly charge.
 */
final class WagePaymentService
{
    public const WINDOW_SECONDS = 172800;

    public const ON_TIME_BONUS = 2;
    /** From the third payment in a row on time. */
    public const ON_TIME_STREAK_BONUS = 3;
    public const LATE_PENALTY = 5;
    public const LATE_PENALTY_STEP = 2;
    public const LATE_PENALTY_MAX = 11;

    /** Upper bound of overdue dues settled by one periodic pass. */
    private const SETTLE_BATCH = 500;

    public static function isManaged(Team $team): bool
    {
        return (int) $team->user_id > 0;
    }

    public static function pendingFor(int $teamId): ?TeamWageDue
    {
        return TeamWageDue::find()
            ->where(['team_id' => $teamId, 'status' => TeamWageDue::STATUS_PENDING])
            ->orderBy(['due_at' => SORT_ASC])
            ->one();
    }

    /**
     * Opens this pay day's due (idempotent per team and day). An older due still
     * open is settled late first, so a team never carries two.
     */
    public static function openDue(Team $team, int $amount, int $now): ?TeamWageDue
    {
        if ($amount <= 0 || !self::isManaged($team)) {
            return null;
        }
        $period = (new \DateTimeImmutable('@' . $now))
            ->setTimezone(new \DateTimeZone(Yii::$app->timeZone))
            ->format('Y-m-d');
        $older = TeamWageDue::find()
            ->select('id')
            ->where(['team_id' => (int) $team->id, 'status' => TeamWageDue::STATUS_PENDING])
            ->andWhere(['<>', 'period_date', $period])
            ->column();
        foreach ($older as $id) {
            self::settleLate((int) $id, $now);
        }

        $existing = TeamWageDue::findOne(['team_id' => (int) $team->id, 'period_date' => $period]);
        if ($existing !== null) {
            return $existing;
        }

        $due = new TeamWageDue();
        $due->team_id = (int) $team->id;
        $due->period_date = $period;
        $due->amount = $amount;
        $due->status = TeamWageDue::STATUS_PENDING;
        $due->due_at = $now + self::WINDOW_SECONDS;
        $due->created_at = $now;
        $due->save(false);

        $userId = (int) $team->user_id;
        $dueAt = (int) $due->due_at;
        UserLanguage::run($userId, static function () use ($userId, $amount, $dueAt): void {
            $title = Yii::t('app', 'Player wages due');
            $body = Yii::t('app', '€{amount} to pay by {date}. Paying on time lifts squad morale; paying late lowers it.', [
                'amount' => number_format($amount, 0, ',', '.'),
                'date' => date('d/m H:i', $dueAt),
            ]);
            NotificationService::notify($userId, NewsItem::CAT_FINANCE, '💼', $title, $body, '/economy/index', 1,
                '💼 <b>' . NotificationService::tgEscape($title) . "</b>\n" . NotificationService::tgEscape($body),
                NewsItem::CAT_FINANCE);
        });

        return $due;
    }

    /**
     * The manager pays the open due now.
     *
     * @return array{ok:bool, message:string}
     */
    public static function payNow(Team $team, int $now): array
    {
        $db = Yii::$app->db;
        $tx = $db->beginTransaction();
        try {
            $due = TeamWageDue::findBySql(
                'SELECT * FROM {{%team_wage_due}} WHERE team_id = :t AND status = :s ORDER BY due_at ASC LIMIT 1 FOR UPDATE',
                [':t' => (int) $team->id, ':s' => TeamWageDue::STATUS_PENDING]
            )->one();
            if (!$due instanceof TeamWageDue) {
                $tx->rollBack();
                return ['ok' => false, 'message' => Yii::t('app', 'No player wages to pay right now.')];
            }
            $budget = (int) $db->createCommand('SELECT budget FROM {{%team}} WHERE id = :t FOR UPDATE', [':t' => (int) $team->id])->queryScalar();
            if ($budget < (int) $due->amount) {
                $tx->rollBack();
                return ['ok' => false, 'message' => Yii::t('app', 'Not enough budget to pay the wages. If they are still unpaid at the deadline they will be charged late.')];
            }

            $delta = self::moraleDelta((int) $team->id, true);
            self::charge((int) $team->id, (int) $due->amount, $now, 'Stipendi giocatori settimanali');
            $due->status = TeamWageDue::STATUS_PAID;
            $due->settled_at = $now;
            $due->morale_delta = $delta;
            $due->save(false, ['status', 'settled_at', 'morale_delta']);
            self::applyMorale((int) $team->id, $delta);
            $tx->commit();
        } catch (\Throwable $e) {
            if ($tx->isActive) {
                $tx->rollBack();
            }
            throw $e;
        }

        self::notifyOutcome((int) $team->user_id, (int) $due->amount, $delta, true);

        return ['ok' => true, 'message' => Yii::t('app', 'Wages paid on time: squad morale +{delta}.', ['delta' => $delta])];
    }

    /** Charges every due whose window has closed, as a late payment. */
    public static function settleOverdue(?int $now = null): int
    {
        $now ??= time();
        $ids = TeamWageDue::find()
            ->select('id')
            ->where(['status' => TeamWageDue::STATUS_PENDING])
            ->andWhere(['<=', 'due_at', $now])
            ->orderBy(['due_at' => SORT_ASC])
            ->limit(self::SETTLE_BATCH)
            ->column();
        $settled = 0;
        foreach ($ids as $id) {
            if (self::settleLate((int) $id, $now)) {
                $settled++;
            }
        }

        return $settled;
    }

    /**
     * Morale change for this outcome, weighted by the run of identical outcomes
     * right before it.
     */
    public static function moraleDelta(int $teamId, bool $onTime): int
    {
        $wanted = $onTime ? TeamWageDue::STATUS_PAID : TeamWageDue::STATUS_LATE;
        $streak = 0;
        $recent = TeamWageDue::find()
            ->select('status')
            ->where(['team_id' => $teamId, 'status' => [TeamWageDue::STATUS_PAID, TeamWageDue::STATUS_LATE]])
            ->orderBy(['settled_at' => SORT_DESC, 'id' => SORT_DESC])
            ->limit(5)
            ->column();
        foreach ($recent as $status) {
            if ($status !== $wanted) {
                break;
            }
            $streak++;
        }

        if ($onTime) {
            return $streak >= 2 ? self::ON_TIME_STREAK_BONUS : self::ON_TIME_BONUS;
        }

        return -min(self::LATE_PENALTY_MAX, self::LATE_PENALTY + self::LATE_PENALTY_STEP * $streak);
    }

    private static function settleLate(int $id, int $now): bool
    {
        $db = Yii::$app->db;
        $tx = $db->beginTransaction();
        try {
            $due = TeamWageDue::findBySql(
                'SELECT * FROM {{%team_wage_due}} WHERE id = :id AND status = :s FOR UPDATE',
                [':id' => $id, ':s' => TeamWageDue::STATUS_PENDING]
            )->one();
            if (!$due instanceof TeamWageDue) {
                $tx->rollBack();
                return false;
            }
            $teamId = (int) $due->team_id;
            $db->createCommand('SELECT id FROM {{%team}} WHERE id = :t FOR UPDATE', [':t' => $teamId])->queryScalar();
            $delta = self::moraleDelta($teamId, false);
            // Same as the automatic charge before SIP-0317: the budget may go below zero.
            self::charge($teamId, (int) $due->amount, $now, 'Stipendi giocatori settimanali (in ritardo)');
            $due->status = TeamWageDue::STATUS_LATE;
            $due->settled_at = $now;
            $due->morale_delta = $delta;
            $due->save(false, ['status', 'settled_at', 'morale_delta']);
            self::applyMorale($teamId, $delta);
            $tx->commit();
        } catch (\Throwable $e) {
            if ($tx->isActive) {
                $tx->rollBack();
            }
            Yii::error('Late wage settlement failed for due ' . $id . ': ' . $e->getMessage(), __METHOD__);
            return false;
        }

        $userId = (int) Team::find()->select('user_id')->where(['id' => $teamId])->scalar();
        self::notifyOutcome($userId, (int) $due->amount, $delta, false);

        return true;
    }

    private static function charge(int $teamId, int $amount, int $now, string $description): void
    {
        Yii::$app->db->createCommand('UPDATE {{%team}} SET budget = budget - :a WHERE id = :t', [':a' => $amount, ':t' => $teamId])->execute();
        TeamTransaction::log($teamId, TeamTransaction::CAT_PLAYER_WAGES, -$amount, $description, TeamTransaction::WALLET_BUDGET, $now);
    }

    private static function applyMorale(int $teamId, int $delta): void
    {
        if ($delta === 0) {
            return;
        }
        Yii::$app->db->createCommand(
            'UPDATE {{%player}} SET morale = LEAST(100, GREATEST(0, morale + :d)) WHERE team_id = :t AND is_youth = 0',
            [':d' => $delta, ':t' => $teamId]
        )->execute();
    }

    private static function notifyOutcome(int $userId, int $amount, int $delta, bool $onTime): void
    {
        if ($userId <= 0) {
            return;
        }
        UserLanguage::run($userId, static function () use ($userId, $amount, $delta, $onTime): void {
            $fmt = number_format($amount, 0, ',', '.');
            if ($onTime) {
                $icon = '✅';
                $title = Yii::t('app', 'Wages paid on time');
                $body = Yii::t('app', '€{amount} paid. Squad morale +{delta}.', ['amount' => $fmt, 'delta' => $delta]);
            } else {
                $icon = '⚠️';
                $title = Yii::t('app', 'Wages paid late');
                $body = Yii::t('app', 'The 48-hour window closed: €{amount} charged automatically. Squad morale {delta}.', ['amount' => $fmt, 'delta' => $delta]);
            }
            NotificationService::notify($userId, NewsItem::CAT_FINANCE, $icon, $title, $body, '/economy/index', $onTime ? 0 : 1,
                $icon . ' <b>' . NotificationService::tgEscape($title) . "</b>\n" . NotificationService::tgEscape($body),
                NewsItem::CAT_FINANCE);
        });
    }
}
