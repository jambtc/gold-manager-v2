<?php

declare(strict_types=1);

namespace app\components;

use app\models\Bank;
use app\models\BankLoan;
use app\models\BankLoanCollateral;
use app\models\BankLoanOffer;
use app\models\ClubInfrastructure;
use app\models\ManagerReputation;
use app\models\Sponsor;
use app\models\Stadium;
use app\models\Team;
use Yii;

class BankCreditService
{
    private const WEEKS_PER_YEAR  = 52;
    private const INFRA_BASE_VALUE = [
        ClubInfrastructure::TYPE_TRAINING_FIELDS  => 300_000,
        ClubInfrastructure::TYPE_MEDICAL_CENTER   => 200_000,
        ClubInfrastructure::TYPE_ACADEMY_SUPPORT  => 250_000,
        ClubInfrastructure::TYPE_PHYSIO_ROOM      => 150_000,
        ClubInfrastructure::TYPE_PERFORMANCE_LAB  => 350_000,
        ClubInfrastructure::TYPE_MEDIA_ROOM       => 100_000,
    ];

    // ── Asset valuation ─────────────────────────────────────────────────

    public static function stadiumValue(Stadium $stadium): int
    {
        return (int) ($stadium->capacity * 800 + $stadium->level * 150_000);
    }

    public static function infraValue(ClubInfrastructure $infra): int
    {
        $base = self::INFRA_BASE_VALUE[$infra->type] ?? 100_000;
        return (int) ($base * max(1, (int) $infra->level));
    }

    /**
     * Returns all hypothecable assets for a team.
     * @return array<array{type:string, id:int, label:string, market_value:int, bank_value:int, mortgaged:bool}>
     */
    public static function hypothecableAssets(int $teamId): array
    {
        $assets = [];

        $stadium = Stadium::findOne(['team_id' => $teamId]);
        if ($stadium) {
            $mv       = self::stadiumValue($stadium);
            $bankVal  = (int) ($mv * 0.70);
            $assets[] = [
                'type'         => BankLoanCollateral::ASSET_STADIUM,
                'id'           => (int) $stadium->id,
                'label'        => (string) $stadium->name,
                'market_value' => $mv,
                'bank_value'   => $bankVal,
                'mortgaged'    => BankLoanCollateral::isAssetMortgaged($teamId, BankLoanCollateral::ASSET_STADIUM, (int) $stadium->id),
            ];
        }

        $infras = ClubInfrastructure::find()
            ->where(['team_id' => $teamId])
            ->andWhere(['>', 'level', 0])
            ->all();
        foreach ($infras as $infra) {
            $mv      = self::infraValue($infra);
            $bankVal = (int) ($mv * 0.50);
            $assets[] = [
                'type'         => BankLoanCollateral::ASSET_INFRA,
                'id'           => (int) $infra->id,
                'label'        => Yii::t('app', ucfirst(str_replace('_', ' ', $infra->type))) . ' (Lv.' . $infra->level . ')',
                'market_value' => $mv,
                'bank_value'   => $bankVal,
                'mortgaged'    => BankLoanCollateral::isAssetMortgaged($teamId, BankLoanCollateral::ASSET_INFRA, (int) $infra->id),
            ];
        }

        return $assets;
    }

    // ── Credit rating (0-100) ────────────────────────────────────────────

    public static function creditRating(Team $team): int
    {
        $score = 50;

        // Budget vs wages
        $wages = $team->totalWageBill();
        if ($wages > 0) {
            $ratio = $team->budget / ($wages * self::WEEKS_PER_YEAR);
            $score += (int) min(20, $ratio * 5);
        }

        // Existing debt load
        $totalDebt   = (int) BankLoan::find()->where(['team_id' => $team->id, 'status' => BankLoan::STATUS_ACTIVE])->sum('remaining_principal');
        $weeklyDebt  = BankLoan::totalWeeklyPayment((int) $team->id);
        if ($weeklyDebt > 0 && $wages > 0) {
            $debtRatio = $weeklyDebt / max(1, $wages);
            if ($debtRatio > 0.5) {
                $score -= 20;
            } elseif ($debtRatio > 0.3) {
                $score -= 10;
            }
        }
        if ($totalDebt > 2_000_000) {
            $score -= 10;
        }

        // Active sponsor
        $sponsorIncome = (int) Yii::$app->db->createCommand(
            'SELECT s.base_payment FROM {{%sponsor}} s JOIN {{%team_sponsor}} ts ON ts.sponsor_id=s.id WHERE ts.team_id=:t AND ts.status="active" LIMIT 1',
            [':t' => $team->id]
        )->queryScalar();
        if ($sponsorIncome > 100_000) {
            $score += 10;
        }

        // Manager reputation
        $rep = ManagerReputation::findOne(['user_id' => $team->user_id]);
        if ($rep) {
            $score += (int) min(10, (int) $rep->score / 50);
        }

        // Missed installments history
        $missed = (int) BankLoan::find()
            ->where(['team_id' => $team->id])
            ->sum('missed_installments');
        $score -= min(30, $missed * 5);

        return max(0, min(100, $score));
    }

    // ── DSCR ────────────────────────────────────────────────────────────

    public static function dscr(Team $team, int $additionalWeeklyPayment = 0): float
    {
        $wages       = max(1, $team->totalWageBill());
        $sponsorWeek = (int) Yii::$app->db->createCommand(
            'SELECT COALESCE(s.base_payment,0) FROM {{%sponsor}} s JOIN {{%team_sponsor}} ts ON ts.sponsor_id=s.id WHERE ts.team_id=:t AND ts.status="active" LIMIT 1',
            [':t' => $team->id]
        )->queryScalar();
        $weeklyIncome = (int) ($sponsorWeek / self::WEEKS_PER_YEAR) + (int) ($team->budget / 52);

        $totalDebtService = BankLoan::totalWeeklyPayment((int) $team->id) + $additionalWeeklyPayment;
        $totalOutflows    = $wages + $totalDebtService;

        return $totalOutflows > 0 ? round($weeklyIncome / $totalOutflows, 2) : 99.0;
    }

    // ── Generate offers ─────────────────────────────────────────────────

    /**
     * Generates offers from all active banks for the given request.
     * Expired old offers for this team are cleaned up first.
     *
     * @return BankLoanOffer[]
     */
    public static function generateOffers(
        Team   $team,
        int    $requestedAmount,
        int    $termWeeks,
        string $assetType,
        int    $assetId,
        string $purpose = 'general'
    ): array {
        // expire old offers
        Yii::$app->db->createCommand()->update(
            '{{%bank_loan_offer}}',
            ['status' => BankLoanOffer::STATUS_EXPIRED],
            ['team_id' => $team->id, 'status' => BankLoanOffer::STATUS_OFFERED]
        )->execute();

        $teamId  = (int) $team->id;
        $rating  = self::creditRating($team);
        $assets  = self::hypothecableAssets($teamId);
        $asset   = null;
        foreach ($assets as $a) {
            if ($a['type'] === $assetType && $a['id'] === $assetId) {
                $asset = $a;
                break;
            }
        }

        if ($asset === null || $asset['mortgaged']) {
            return [];
        }

        $banks   = Bank::active();
        $offers  = [];
        $now     = time();
        $expires = $now + BankLoanOffer::OFFER_TTL_SECONDS;

        $activeLoanCount = BankLoan::find()
            ->where(['team_id' => $teamId, 'status' => BankLoan::STATUS_ACTIVE])
            ->count();

        foreach ($banks as $bank) {
            if ($activeLoanCount >= BankLoan::MAX_ACTIVE_LOANS) {
                break;
            }

            // LTV check
            $collateralValue = $asset['bank_value'];
            if ($bank->type === BankLoanCollateral::ASSET_INFRA) {
                $collateralValue = (int) ($asset['market_value'] * (float) $bank->collateral_haircut_infra);
            } elseif ($assetType === BankLoanCollateral::ASSET_STADIUM) {
                $collateralValue = (int) ($asset['market_value'] * (float) $bank->collateral_haircut_stadium);
            }

            $maxByLtv  = (int) ($collateralValue * (float) $bank->max_ltv);
            $approved  = min($requestedAmount, $maxByLtv, (int) $bank->max_loan_amount);
            if ($approved <= 0) {
                continue;
            }

            if ($termWeeks > (int) $bank->max_term_weeks) {
                continue;
            }

            // Risk spread based on rating
            $riskFactor   = 1 - ($rating / 100);
            $riskSpread   = (float) $bank->risk_spread_min + ($riskFactor * ((float) $bank->risk_spread_max - (float) $bank->risk_spread_min));
            $nominalRate  = round((float) $bank->base_rate + $riskSpread, 4);

            // Purpose modifier
            $purposeMod = match ($purpose) {
                'infrastructure' => -0.005,
                'wages'          => +0.010,
                'market'         => +0.005,
                default          => 0.0,
            };
            $nominalRate = max(0.01, $nominalRate + $purposeMod);

            // DSCR check
            $weeklyPay = LoanAmortizationService::weeklyPayment($approved, $nominalRate, $termWeeks);
            $dscr      = self::dscr($team, $weeklyPay);
            if ($dscr < (float) $bank->min_dscr) {
                // Aggressive still accepts
                if ($bank->type !== Bank::TYPE_AGGRESSIVE) {
                    continue;
                }
                $nominalRate = min(0.30, $nominalRate + 0.03);
                $weeklyPay   = LoanAmortizationService::weeklyPayment($approved, $nominalRate, $termWeeks);
            }

            $ltv             = $collateralValue > 0 ? round($approved / $collateralValue, 3) : 0;
            $origFee         = (int) round($approved * (float) $bank->origination_fee_pct);
            $effectiveRate   = round($nominalRate + (float) $bank->origination_fee_pct / max(1, $termWeeks / self::WEEKS_PER_YEAR), 4);
            $riskScore       = max(0, min(100, 100 - $rating));

            $offer = new BankLoanOffer();
            $offer->team_id               = $teamId;
            $offer->bank_id               = (int) $bank->id;
            $offer->requested_amount      = $requestedAmount;
            $offer->approved_amount       = $approved;
            $offer->nominal_annual_rate   = $nominalRate;
            $offer->effective_annual_rate = $effectiveRate;
            $offer->origination_fee       = $origFee;
            $offer->term_weeks            = $termWeeks;
            $offer->weekly_payment        = $weeklyPay;
            $offer->collateral_asset_type = $assetType;
            $offer->collateral_asset_id   = $assetId;
            $offer->collateral_label      = (string) $asset['label'];
            $offer->collateral_value      = $collateralValue;
            $offer->ltv                   = $ltv;
            $offer->risk_score            = $riskScore;
            $offer->purpose               = $purpose;
            $offer->status                = BankLoanOffer::STATUS_OFFERED;
            $offer->expires_at            = $expires;
            $offer->save(false);
            $offers[] = $offer;
        }

        return $offers;
    }
}
