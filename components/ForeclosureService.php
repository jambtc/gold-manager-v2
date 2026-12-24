<?php

declare(strict_types=1);

namespace app\components;

use app\models\BankLoan;
use app\models\BankLoanCollateral;
use app\models\ClubInfrastructure;
use app\models\NewsItem;
use app\models\Stadium;
use app\models\TeamTransaction;
use Yii;

/**
 * SIP-0318: foreclosure of the assets pledged to a defaulted loan.
 *
 * On default every active collateral of the loan becomes foreclosed: upgrade,
 * repair and demolition are blocked, the only action left is a one-shot sale at
 * market value. The proceeds pay the remaining principal first, the rest goes to
 * the budget. A club building goes back to level 0; the stadium goes back to its
 * base (level 1, 5,000 seats), because a club cannot play without one.
 */
final class ForeclosureService
{
    public const STADIUM_BASE_LEVEL = 1;
    public const STADIUM_BASE_CAPACITY = Stadium::EXPANSION_SIZE_STANDARD;
    /** Upgrade cost of a base stadium (same as a newly seeded one). */
    public const STADIUM_BASE_UPGRADE_COST = 500_000;

    /** Marks the loan's active collaterals as foreclosed and tells the manager. */
    public static function forecloseLoan(BankLoan $loan): int
    {
        $collaterals = BankLoanCollateral::find()
            ->where(['loan_id' => (int) $loan->id, 'status' => BankLoanCollateral::STATUS_ACTIVE])
            ->all();
        if ($collaterals === []) {
            return 0;
        }
        $labels = [];
        foreach ($collaterals as $collateral) {
            $collateral->status = BankLoanCollateral::STATUS_FORECLOSED;
            $collateral->save(false, ['status', 'updated_at']);
            $labels[] = (string) $collateral->asset_label;
        }

        $team = $loan->team;
        if ($team !== null && (int) $team->user_id > 0) {
            $userId = (int) $team->user_id;
            UserLanguage::run($userId, static function () use ($userId, $labels): void {
                $title = Yii::t('app', 'Asset foreclosed');
                $body = Yii::t('app', '{assets} foreclosed by the bank: no upgrades, repairs or demolition. The only way out is to sell it from the Stadium page; the proceeds pay the debt first.', [
                    'assets' => implode(', ', $labels),
                ]);
                NotificationService::notify($userId, NewsItem::CAT_FINANCE, '🔨', $title, $body, '/stadium/view', 1,
                    '🔨 <b>' . NotificationService::tgEscape($title) . "</b>\n" . NotificationService::tgEscape($body),
                    NewsItem::CAT_FINANCE);
            });
        }

        return count($collaterals);
    }

    /**
     * Sale value of the pledged asset at its current level (same valuation as
     * when the loan was opened). For the stadium only what is above the base
     * stadium is sold.
     */
    public static function saleValue(BankLoanCollateral $collateral): int
    {
        if ($collateral->asset_type === BankLoanCollateral::ASSET_STADIUM) {
            $stadium = Stadium::findOne(['id' => (int) $collateral->asset_id, 'team_id' => (int) $collateral->team_id]);
            if ($stadium === null) {
                return 0;
            }
            $base = new Stadium(['capacity' => min((int) $stadium->capacity, self::STADIUM_BASE_CAPACITY), 'level' => self::STADIUM_BASE_LEVEL]);

            return max(0, BankCreditService::stadiumValue($stadium) - BankCreditService::stadiumValue($base));
        }

        $building = ClubInfrastructure::findOne(['id' => (int) $collateral->asset_id, 'team_id' => (int) $collateral->team_id]);
        if ($building === null || (int) $building->level <= 0) {
            return 0;
        }

        return BankCreditService::infraValue($building);
    }

    /**
     * The manager sells a foreclosed asset.
     *
     * @return array{ok:bool, message:string}
     */
    public static function sell(int $teamId, int $collateralId, ?int $now = null): array
    {
        $now ??= time();
        $db = Yii::$app->db;
        $tx = $db->beginTransaction();
        try {
            // Wallet first, then the pledge, the loan and the asset (same order as the other asset locks).
            $db->createCommand('SELECT id FROM {{%team}} WHERE id = :t FOR UPDATE', [':t' => $teamId])->queryScalar();
            $collateral = BankLoanCollateral::findBySql(
                'SELECT * FROM {{%bank_loan_collateral}} WHERE id = :id AND team_id = :t AND status = :s FOR UPDATE',
                [':id' => $collateralId, ':t' => $teamId, ':s' => BankLoanCollateral::STATUS_FORECLOSED]
            )->one();
            if (!$collateral instanceof BankLoanCollateral) {
                $tx->rollBack();
                return ['ok' => false, 'message' => Yii::t('app', 'This asset is not foreclosed.')];
            }
            $loan = BankLoan::findBySql('SELECT * FROM {{%bank_loan}} WHERE id = :id FOR UPDATE', [':id' => (int) $collateral->loan_id])->one();
            if (!$loan instanceof BankLoan) {
                $tx->rollBack();
                return ['ok' => false, 'message' => Yii::t('app', 'This asset is not foreclosed.')];
            }

            $proceeds = self::saleValue($collateral);
            self::resetAsset($collateral);

            $debt = max(0, (int) $loan->remaining_principal);
            $toDebt = min($proceeds, $debt);
            $toBudget = $proceeds - $toDebt;
            $loan->remaining_principal = $debt - $toDebt;
            if ((int) $loan->remaining_principal === 0) {
                $loan->status = BankLoan::STATUS_CLOSED;
                $loan->closed_at = $now;
            }
            $loan->save(false, ['remaining_principal', 'status', 'closed_at', 'updated_at']);

            $collateral->status = BankLoanCollateral::STATUS_RELEASED;
            $collateral->released_at = $now;
            $collateral->save(false, ['status', 'released_at', 'updated_at']);
            if ($loan->status === BankLoan::STATUS_CLOSED) {
                // Debt paid in full: the loan's other foreclosed assets go back to the club.
                BankLoanCollateral::updateAll(
                    ['status' => BankLoanCollateral::STATUS_RELEASED, 'released_at' => $now, 'updated_at' => $now],
                    ['loan_id' => (int) $loan->id, 'status' => BankLoanCollateral::STATUS_FORECLOSED]
                );
            }

            if ($toBudget !== 0) {
                $db->createCommand('UPDATE {{%team}} SET budget = budget + :a WHERE id = :t', [':a' => $toBudget, ':t' => $teamId])->execute();
            }
            TeamTransaction::log($teamId, TeamTransaction::CAT_FORECLOSURE_SALE, $proceeds, 'Vendita asset pignorato: ' . $collateral->asset_label, TeamTransaction::WALLET_BUDGET, $now);
            TeamTransaction::log($teamId, TeamTransaction::CAT_LOAN_INSTALLMENT, -$toDebt, 'Debito saldato con la vendita pignorata', TeamTransaction::WALLET_BUDGET, $now);
            $tx->commit();
        } catch (\Throwable $e) {
            if ($tx->isActive) {
                $tx->rollBack();
            }
            throw $e;
        }

        $closed = (int) $loan->remaining_principal === 0;
        $params = [
            'asset' => (string) $collateral->asset_label,
            'proceeds' => number_format($proceeds, 0, ',', '.'),
            'debt' => number_format($toDebt, 0, ',', '.'),
            'budget' => number_format($toBudget, 0, ',', '.'),
            'remaining' => number_format((int) $loan->remaining_principal, 0, ',', '.'),
        ];
        $message = $closed
            ? Yii::t('app', '{asset} sold for €{proceeds}: €{debt} paid the loan, which is now closed; €{budget} added to the budget.', $params)
            : Yii::t('app', '{asset} sold for €{proceeds}, all to the debt. €{remaining} still owed to the bank.', $params);

        return ['ok' => true, 'message' => $message];
    }

    /** Stadium back to its base, club building back to level 0; works in progress are lost. */
    private static function resetAsset(BankLoanCollateral $collateral): void
    {
        $db = Yii::$app->db;
        if ($collateral->asset_type === BankLoanCollateral::ASSET_STADIUM) {
            $capacity = (int) $db->createCommand('SELECT capacity FROM {{%stadium}} WHERE id = :id FOR UPDATE', [':id' => (int) $collateral->asset_id])->queryScalar();
            $db->createCommand()->update('{{%stadium}}', [
                'level' => self::STADIUM_BASE_LEVEL,
                'capacity' => min($capacity, self::STADIUM_BASE_CAPACITY),
                'upgrade_cost' => self::STADIUM_BASE_UPGRADE_COST,
                'construction_started_at' => null,
                'construction_ends_at' => null,
                'construction_capacity_delta' => 0,
                'construction_level_delta' => 0,
                'construction_next_upgrade_cost' => 0,
                'pending_expansion_size' => null,
                'pending_expansion_cost' => null,
            ], ['id' => (int) $collateral->asset_id, 'team_id' => (int) $collateral->team_id])->execute();

            return;
        }

        $db->createCommand('SELECT id FROM {{%club_infrastructure}} WHERE id = :id FOR UPDATE', [':id' => (int) $collateral->asset_id])->queryScalar();
        $db->createCommand()->update('{{%club_infrastructure}}', [
            'level' => 0,
            'build_started_at' => null,
            'build_ends_at' => null,
            'demolition_ends_at' => null,
            'failure_active' => 0,
        ], ['id' => (int) $collateral->asset_id, 'team_id' => (int) $collateral->team_id])->execute();
    }
}
