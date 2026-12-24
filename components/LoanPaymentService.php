<?php

declare(strict_types=1);

namespace app\components;

use app\models\BankLoan;
use app\models\BankLoanCollateral;
use app\models\BankLoanInstallment;
use app\models\NewsItem;
use app\models\Team;
use app\models\TeamTransaction;
use Yii;

class LoanPaymentService
{
    /**
     * Processes all due installments for all active loans across all teams.
     * Called weekly by the economy/pay-wages cycle or bank console command.
     *
     * @return array{paid:int, missed:int, defaulted:int}
     */
    public static function processAll(): array
    {
        $stats = ['paid' => 0, 'missed' => 0, 'defaulted' => 0];

        $loans = BankLoan::find()
            ->where(['status' => BankLoan::STATUS_ACTIVE])
            ->with(['team'])
            ->all();

        foreach ($loans as $loan) {
            $result = self::processLoan($loan);
            $stats['paid']      += $result['paid'];
            $stats['missed']    += $result['missed'];
            $stats['defaulted'] += $result['defaulted'];
        }

        return $stats;
    }

    /**
     * @return array{paid:int, missed:int, defaulted:int}
     */
    public static function processLoan(BankLoan $loan): array
    {
        $stats = ['paid' => 0, 'missed' => 0, 'defaulted' => 0];

        $installment = BankLoanInstallment::nextDue((int) $loan->id);
        if ($installment === null) {
            // All installments done — close loan
            self::closeLoan($loan);
            return $stats;
        }

        $team = $loan->team;
        if (!$team) {
            return $stats;
        }

        $amount = (int) $installment->payment_amount;

        if ((int) $team->budget >= $amount) {
            // Pay installment
            $team->budget -= $amount;
            $team->save(false, ['budget']);
            TeamTransaction::log((int) $team->id, TeamTransaction::CAT_LOAN_INSTALLMENT, -$amount, sprintf('Rata prestito #%d (%s)', $installment->installment_number, $loan->bank->name ?? ''));

            $installment->status  = BankLoanInstallment::STATUS_PAID;
            $installment->paid_at = time();
            $installment->save(false);

            $loan->remaining_principal = (int) $installment->remaining_principal_after;
            $loan->installments_paid   = (int) $loan->installments_paid + 1;
            $loan->save(false, ['remaining_principal', 'installments_paid', 'updated_at']);

            if ($team->user_id) {
                UserLanguage::run((int) $team->user_id, static fn () => NotificationService::notify(
                    (int) $team->user_id,
                    NewsItem::CAT_FINANCE,
                    '🏦',
                    Yii::t('app', 'Loan installment paid'),
                    Yii::t('app', 'Installment #{n} paid: €{amount}. Remaining: €{remaining}.', [
                        'n'         => $installment->installment_number,
                        'amount'    => number_format($amount, 0, ',', '.'),
                        'remaining' => number_format((int) $loan->remaining_principal, 0, ',', '.'),
                    ]),
                    '/bank/index',
                    0
                ));
            }

            $stats['paid']++;

            // Check if fully repaid
            if ((int) $loan->remaining_principal <= 0 || (int) $loan->installments_paid >= (int) $loan->term_weeks) {
                self::closeLoan($loan);
            }
        } else {
            // Missed installment
            $installment->status = BankLoanInstallment::STATUS_MISSED;
            $installment->save(false);

            $loan->missed_installments = (int) $loan->missed_installments + 1;
            $loan->save(false, ['missed_installments', 'updated_at']);

            if ($team->user_id) {
                UserLanguage::run((int) $team->user_id, static fn () => NotificationService::notify(
                    (int) $team->user_id,
                    NewsItem::CAT_FINANCE,
                    '⚠️',
                    Yii::t('app', 'Missed loan installment'),
                    Yii::t('app', 'Insufficient budget for installment #{n} (€{amount}). Missed: {count}/{max}.', [
                        'n'      => $installment->installment_number,
                        'amount' => number_format($amount, 0, ',', '.'),
                        'count'  => $loan->missed_installments,
                        'max'    => BankLoan::MAX_MISSED_BEFORE_DEFAULT,
                    ]),
                    '/bank/index',
                    1
                ));
            }

            $stats['missed']++;

            if ((int) $loan->missed_installments >= BankLoan::MAX_MISSED_BEFORE_DEFAULT) {
                self::defaultLoan($loan);
                $stats['defaulted']++;
            }
        }

        return $stats;
    }

    private static function closeLoan(BankLoan $loan): void
    {
        $loan->status    = BankLoan::STATUS_CLOSED;
        $loan->closed_at = time();
        $loan->remaining_principal = 0;
        $loan->save(false, ['status', 'closed_at', 'remaining_principal', 'updated_at']);

        // Release collateral
        Yii::$app->db->createCommand()->update(
            '{{%bank_loan_collateral}}',
            ['status' => BankLoanCollateral::STATUS_RELEASED, 'released_at' => time()],
            ['loan_id' => $loan->id, 'status' => BankLoanCollateral::STATUS_ACTIVE]
        )->execute();

        $team = $loan->team;
        if ($team && $team->user_id) {
            UserLanguage::run((int) $team->user_id, static fn () => NotificationService::notify(
                (int) $team->user_id,
                NewsItem::CAT_FINANCE,
                '✅',
                Yii::t('app', 'Loan fully repaid'),
                Yii::t('app', 'Loan with {bank} fully repaid. Collateral released.', ['bank' => $loan->bank->name ?? '']),
                '/bank/index',
                1
            ));
        }
    }

    private static function defaultLoan(BankLoan $loan): void
    {
        $loan->status       = BankLoan::STATUS_DEFAULTED;
        $loan->defaulted_at = time();
        $loan->save(false, ['status', 'defaulted_at', 'updated_at']);

        // SIP-0318: the pledged assets are foreclosed; selling them is the only way out.
        ForeclosureService::forecloseLoan($loan);

        $team = $loan->team;
        if ($team && $team->user_id) {
            UserLanguage::run((int) $team->user_id, static fn () => NotificationService::notify(
                (int) $team->user_id,
                NewsItem::CAT_FINANCE,
                '💀',
                Yii::t('app', 'Loan in default'),
                Yii::t('app', 'Loan with {bank} is in default after {n} missed installments. New loans blocked.', [
                    'bank' => $loan->bank->name ?? '',
                    'n'    => $loan->missed_installments,
                ]),
                '/bank/index',
                1
            ));
        }
    }

    /**
     * Accepts an offer and creates the loan + collateral + amortization schedule.
     */
    public static function acceptOffer(int $teamId, int $offerId): BankLoan|string
    {
        $team = Team::findOne(['id' => $teamId]);
        if (!$team) {
            return 'Team not found.';
        }

        $offer = \app\models\BankLoanOffer::findOne([
            'id'      => $offerId,
            'team_id' => $teamId,
            'status'  => \app\models\BankLoanOffer::STATUS_OFFERED,
        ]);
        if (!$offer || (int) $offer->expires_at < time()) {
            return Yii::t('app', 'Offer not found or expired.');
        }

        // Fast-path rejections above save a transaction for the common case
        // (offer missing/expired), but every check that decides whether a
        // loan is actually created must happen again below, after the team
        // lock. Two acceptOffer calls can otherwise both pass these same
        // reads before either commits (DEP-08): same offer accepted twice,
        // two offers mortgaging the same asset, or the active-loan cap
        // exceeded, since nothing here serializes concurrent callers yet.
        $tx = Yii::$app->db->beginTransaction();
        try {
            // Locking the team first (DEP-06A's own ordering) serializes every
            // acceptOffer for this team, so the re-reads below are race-free.
            $team = Team::findBySql('SELECT * FROM {{%team}} WHERE id = :id FOR UPDATE', [':id' => $teamId])->one();
            if (!$team) {
                $tx->rollBack();
                return 'Team not found.';
            }

            $offer = \app\models\BankLoanOffer::findBySql(
                'SELECT * FROM {{%bank_loan_offer}} WHERE id = :id AND team_id = :team AND status = :status FOR UPDATE',
                [':id' => $offerId, ':team' => $teamId, ':status' => \app\models\BankLoanOffer::STATUS_OFFERED]
            )->one();
            if (!$offer || (int) $offer->expires_at < time()) {
                $tx->rollBack();
                return Yii::t('app', 'Offer not found or expired.');
            }

            // Max active loans check
            $activeCount = BankLoan::find()->where(['team_id' => $teamId, 'status' => BankLoan::STATUS_ACTIVE])->count();
            if ($activeCount >= BankLoan::MAX_ACTIVE_LOANS) {
                $tx->rollBack();
                return Yii::t('app', 'Maximum active loans reached ({max}).', ['max' => BankLoan::MAX_ACTIVE_LOANS]);
            }

            // Collateral not already mortgaged
            if (BankLoanCollateral::isAssetMortgaged($teamId, (string) $offer->collateral_asset_type, (int) $offer->collateral_asset_id)) {
                $tx->rollBack();
                return Yii::t('app', 'This asset is already mortgaged.');
            }

            $approved   = (int) $offer->approved_amount;
            $origFee    = (int) $offer->origination_fee;
            $disbursed  = $approved - $origFee;

            // Create loan
            $loan = new BankLoan();
            $loan->team_id               = $teamId;
            $loan->bank_id               = (int) $offer->bank_id;
            $loan->offer_id              = (int) $offer->id;
            $loan->principal             = $approved;
            $loan->remaining_principal   = $approved;
            $loan->nominal_annual_rate   = (float) $offer->nominal_annual_rate;
            $loan->effective_annual_rate = (float) $offer->effective_annual_rate;
            $loan->origination_fee       = $origFee;
            $loan->term_weeks            = (int) $offer->term_weeks;
            $loan->weekly_payment        = (int) $offer->weekly_payment;
            $loan->purpose               = $offer->purpose;
            $loan->status                = BankLoan::STATUS_ACTIVE;
            $loan->accepted_at           = time();
            $loan->save(false);

            // Collateral
            $col = new BankLoanCollateral();
            $col->loan_id           = (int) $loan->id;
            $col->team_id           = $teamId;
            $col->asset_type        = (string) $offer->collateral_asset_type;
            $col->asset_id          = (int) $offer->collateral_asset_id;
            $col->asset_label       = (string) $offer->collateral_label;
            $col->asset_market_value = (int) ($offer->collateral_value ? (int) $offer->collateral_value / 0.7 : $offer->collateral_value ?? 0);
            $col->collateral_value  = (int) $offer->collateral_value;
            $col->ltv               = (float) $offer->ltv;
            $col->status            = BankLoanCollateral::STATUS_ACTIVE;
            $col->save(false);

            // Amortization
            LoanAmortizationService::generate($loan);

            // Credit budget
            $team->budget += $disbursed;
            $team->save(false, ['budget']);
            TeamTransaction::log((int) $team->id, TeamTransaction::CAT_LOAN_DISBURSEMENT, $disbursed, sprintf('Erogazione prestito (%s)', $loan->bank->name ?? ''));

            // Mark offer accepted
            $offer->status = \app\models\BankLoanOffer::STATUS_ACCEPTED;
            $offer->save(false);

            $tx->commit();

            if ($team->user_id) {
                UserLanguage::run((int) $team->user_id, static fn () => NotificationService::notify(
                    (int) $team->user_id,
                    NewsItem::CAT_FINANCE,
                    '🏦',
                    Yii::t('app', 'Loan accepted'),
                    Yii::t('app', '€{amount} credited from {bank}. Weekly: €{rate}. {weeks} weeks.', [
                        'amount' => number_format($disbursed, 0, ',', '.'),
                        'bank'   => $loan->bank->name ?? '',
                        'rate'   => number_format((int) $loan->weekly_payment, 0, ',', '.'),
                        'weeks'  => $loan->term_weeks,
                    ]),
                    '/bank/index',
                    1
                ));
            }

            return $loan;
        } catch (\Throwable $e) {
            $tx->rollBack();
            Yii::error('LoanPaymentService::acceptOffer failed: ' . $e->getMessage(), 'bank');
            return Yii::t('app', 'An error occurred. Please try again.');
        }
    }
}
