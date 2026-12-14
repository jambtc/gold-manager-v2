<?php

declare(strict_types=1);

namespace app\controllers;

use app\components\TeamAccessTrait;
use app\components\BankCreditService;
use app\components\LoanAmortizationService;
use app\components\LoanPaymentService;
use app\models\Bank;
use app\models\BankLoan;
use app\models\BankLoanCollateral;
use app\models\BankLoanOffer;
use app\models\Team;
use Yii;
use yii\filters\AccessControl;
use yii\filters\VerbFilter;
use yii\web\BadRequestHttpException;
use yii\web\Controller;
use yii\web\Response;

class BankController extends Controller
{
    use TeamAccessTrait;

    public function behaviors(): array
    {
        return [
            'access' => [
                'class' => AccessControl::class,
                'rules' => [['allow' => true, 'roles' => ['@']]],
            ],
            'verbs' => [
                'class' => VerbFilter::class,
                'actions' => [
                    'request-offers' => ['post'],
                    'accept'         => ['post'],
                    'reject'         => ['post'],
                ],
            ],
        ];
    }

    private function requireTeam(): Team|Response
    {
        $team = $this->currentTeam();
        if (!$team) {
            return $this->redirect(['/site/index']);
        }
        return $team;
    }

    public function actionIndex(): string|Response
    {
        $team = $this->requireTeam();
        if ($team instanceof Response) {
            return $team;
        }

        $activeLoans  = BankLoan::activeForTeam((int) $team->id);
        $pendingOffers = BankLoanOffer::pendingForTeam((int) $team->id);
        $assets       = BankCreditService::hypothecableAssets((int) $team->id);
        $creditRating = BankCreditService::creditRating($team);
        $weeklyDebt   = BankLoan::totalWeeklyPayment((int) $team->id);
        $dscr         = BankCreditService::dscr($team);
        $totalDebt    = array_reduce($activeLoans, static fn (int $c, BankLoan $l) => $c + (int) $l->remaining_principal, 0);
        $activeCount  = count($activeLoans);
        $defaultedLoans = BankLoan::find()
            ->where(['team_id' => $team->id, 'status' => BankLoan::STATUS_DEFAULTED])
            ->with('bank')
            ->orderBy(['defaulted_at' => SORT_DESC])
            ->limit(5)
            ->all();

        return $this->render('index', compact(
            'team',
            'activeLoans',
            'pendingOffers',
            'assets',
            'creditRating',
            'weeklyDebt',
            'dscr',
            'totalDebt',
            'activeCount',
            'defaultedLoans'
        ));
    }

    public function actionRequestOffers(): Response
    {
        $team = $this->requireTeam();
        if ($team instanceof Response) {
            return $team;
        }

        $amount    = (int) Yii::$app->request->post('amount', 0);
        $termWeeks = (int) Yii::$app->request->post('term_weeks', 52);
        $assetType = (string) Yii::$app->request->post('asset_type', '');
        $assetId   = (int) Yii::$app->request->post('asset_id', 0);
        $purpose   = (string) Yii::$app->request->post('purpose', 'general');

        if ($amount <= 0 || $termWeeks <= 0 || !in_array($assetType, [BankLoanCollateral::ASSET_STADIUM, BankLoanCollateral::ASSET_INFRA], true)) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Invalid request parameters.'));
            return $this->redirect(['/bank/index']);
        }

        $activeCount = BankLoan::find()->where(['team_id' => $team->id, 'status' => BankLoan::STATUS_ACTIVE])->count();
        if ($activeCount >= BankLoan::MAX_ACTIVE_LOANS) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Maximum active loans reached ({max}).', ['max' => BankLoan::MAX_ACTIVE_LOANS]));
            return $this->redirect(['/bank/index']);
        }

        $offers = BankCreditService::generateOffers($team, $amount, $termWeeks, $assetType, $assetId, $purpose);

        if (empty($offers)) {
            Yii::$app->session->setFlash('warning', Yii::t('app', 'No bank is willing to offer a loan for this request. Check collateral, LTV, and DSCR.'));
        } else {
            Yii::$app->session->setFlash('success', Yii::t('app', '{n} offer(s) received. Review them below.', ['n' => count($offers)]));
        }

        return $this->redirect(['/bank/index', '#' => 'offers']);
    }

    public function actionAccept(): Response
    {
        $team = $this->requireTeam();
        if ($team instanceof Response) {
            return $team;
        }

        $offerId = (int) Yii::$app->request->post('offer_id', 0);
        if (!$offerId) {
            throw new BadRequestHttpException();
        }

        $result = LoanPaymentService::acceptOffer((int) $team->id, $offerId);

        if (is_string($result)) {
            Yii::$app->session->setFlash('error', $result);
        } else {
            Yii::$app->session->setFlash('success', Yii::t('app', 'Loan accepted! Funds credited to your account.'));
        }

        return $this->redirect(['/bank/index']);
    }

    public function actionReject(): Response
    {
        $team = $this->requireTeam();
        if ($team instanceof Response) {
            return $team;
        }

        $offerId = (int) Yii::$app->request->post('offer_id', 0);
        if (!$offerId) {
            throw new BadRequestHttpException();
        }

        $offer = BankLoanOffer::findOne(['id' => $offerId, 'team_id' => $team->id, 'status' => BankLoanOffer::STATUS_OFFERED]);
        if ($offer) {
            $offer->status = BankLoanOffer::STATUS_REJECTED;
            $offer->save(false);
        }

        Yii::$app->session->setFlash('info', Yii::t('app', 'Offer rejected.'));
        return $this->redirect(['/bank/index']);
    }

    /**
     * AJAX — returns JSON amortization preview for a given set of params.
     */
    public function actionPlan(): Response
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $team = $this->currentTeam();
        if (!$team) {
            return $this->asJson(['error' => 'no team']);
        }

        $rawAmount = Yii::$app->request->get('amount', 0);
        $rawRate   = Yii::$app->request->get('rate', 0.09);
        $rawWeeks  = Yii::$app->request->get('weeks', 52);

        // Array/object input (e.g. amount[]=1) must never reach the casts below.
        if (!is_scalar($rawAmount) || !is_scalar($rawRate) || !is_scalar($rawWeeks)) {
            return $this->asJson(['error' => 'invalid']);
        }

        $principal = (int) $rawAmount;
        $rate      = (float) $rawRate;
        $weeks     = (int) $rawWeeks;

        // Bounds come from what the bank product actually originates (DEP-07):
        // the longest term/largest amount any active bank will approve, and the
        // calculator's own rate range (views/bank/index.php, #calc-rate). A huge
        // or non-finite weeks/rate value previously built one row per week with
        // no ceiling and no finiteness check.
        $maxWeeks  = Bank::maxActiveTermWeeks();
        $maxAmount = Bank::maxActiveLoanAmount();
        if (
            $maxWeeks <= 0 || $maxAmount <= 0
            || $principal <= 0 || $principal > $maxAmount
            || $weeks < 4 || $weeks > $maxWeeks
            || !is_finite($rate) || $rate < 0.001 || $rate > 0.40
        ) {
            return $this->asJson(['error' => 'invalid']);
        }

        $rows = LoanAmortizationService::preview($principal, $rate, $weeks);
        return $this->asJson(['rows' => $rows, 'weekly_payment' => $rows[0]['payment'] ?? 0]);
    }
}
