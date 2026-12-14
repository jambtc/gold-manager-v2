<?php

declare(strict_types=1);

namespace app\components;

use app\models\BankLoan;
use app\models\BankLoanInstallment;
use Yii;

class LoanAmortizationService
{
    private const WEEKS_PER_YEAR = 52;

    /**
     * Weekly payment (piano alla francese — costante).
     * payment = P * r / (1 - (1+r)^-n)
     * where r = annual_rate / 52, n = term_weeks
     */
    public static function weeklyPayment(int $principal, float $annualRate, int $termWeeks): int
    {
        if ($termWeeks <= 0 || $principal <= 0) {
            return 0;
        }
        $r = $annualRate / self::WEEKS_PER_YEAR;
        if ($r < 1e-10) {
            return (int) ceil($principal / $termWeeks);
        }
        $payment = $principal * $r / (1 - (1 + $r) ** (-$termWeeks));
        return (int) ceil($payment);
    }

    /**
     * Generates the full amortization schedule and persists it.
     */
    public static function generate(BankLoan $loan): void
    {
        $r          = $loan->nominal_annual_rate / self::WEEKS_PER_YEAR;
        $remaining  = (int) $loan->principal;
        $payment    = (int) $loan->weekly_payment;
        $now        = time();

        $rows = [];
        for ($i = 1; $i <= (int) $loan->term_weeks; $i++) {
            $interest  = (int) round($remaining * $r);
            $principal = min($payment - $interest, $remaining);
            if ($principal < 0) {
                $principal = 0;
            }
            // last installment: close any rounding remainder
            if ($i === (int) $loan->term_weeks) {
                $principal = $remaining;
                $payment   = $principal + $interest;
            }
            $remaining -= $principal;

            $rows[] = [
                'loan_id'                   => $loan->id,
                'installment_number'        => $i,
                'payment_amount'            => $payment,
                'principal_amount'          => $principal,
                'interest_amount'           => $interest,
                'remaining_principal_after' => max(0, $remaining),
                'status'                    => BankLoanInstallment::STATUS_SCHEDULED,
                'paid_at'                   => null,
                'created_at'                => $now,
                'updated_at'                => $now,
            ];
        }

        Yii::$app->db->createCommand()->batchInsert(
            '{{%bank_loan_installment}}',
            array_keys($rows[0]),
            array_map('array_values', $rows)
        )->execute();
    }

    /**
     * Returns the amortization table for display (no DB write).
     *
     * @return array<int, array{n:int, payment:int, interest:int, principal:int, remaining:int}>
     */
    public static function preview(int $principal, float $annualRate, int $termWeeks): array
    {
        $r         = $annualRate / self::WEEKS_PER_YEAR;
        $payment   = self::weeklyPayment($principal, $annualRate, $termWeeks);
        $remaining = $principal;
        $rows      = [];

        for ($i = 1; $i <= $termWeeks; $i++) {
            $interest     = (int) round($remaining * $r);
            $principalAmt = min($payment - $interest, $remaining);
            if ($principalAmt < 0) {
                $principalAmt = 0;
            }
            if ($i === $termWeeks) {
                $principalAmt = $remaining;
                $payment      = $principalAmt + $interest;
            }
            $remaining -= $principalAmt;
            $rows[] = [
                'n'         => $i,
                'payment'   => $payment,
                'interest'  => $interest,
                'principal' => $principalAmt,
                'remaining' => max(0, $remaining),
            ];
        }

        return $rows;
    }
}
