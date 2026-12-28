<?php

declare(strict_types=1);

namespace app\controllers;
use app\components\TeamAccessTrait;

use app\components\SeasonHelper;
use app\components\MatchRevenueService;
use app\components\SponsorService;
use app\components\WagePaymentService;
use yii\filters\VerbFilter;
use Yii;
use app\models\Competition;
use app\models\Team;
use app\models\Contract;
use app\models\ClubInfrastructure;
use app\models\Fixture;
use app\models\Staff;
use app\models\Stadium;
use app\models\TeamTransaction;
use yii\data\ActiveDataProvider;
use yii\web\Controller;
use yii\web\Response;
use yii\filters\AccessControl;

class EconomyController extends Controller
{
    use TeamAccessTrait;

    public function behaviors(): array
    {
        return [
            'access' => [
                'class' => AccessControl::class,
                'rules' => [
                    [
                        'allow' => true,
                        'roles' => ['@'],
                    ],
                ],
            ],
            'verbs' => [
                'class' => VerbFilter::class,
                'actions' => ['pay-wages' => ['post']],
            ],
        ];
    }

    /** SIP-0317: the manager pays the open player wages due. */
    public function actionPayWages(): Response
    {
        $team = $this->requireTeam();
        $result = WagePaymentService::payNow($team, time());
        Yii::$app->session->setFlash($result['ok'] ? 'success' : 'error', $result['message']);

        return $this->redirect(['index']);
    }

    /**
     * Financial Dashboard.
     */
    public function actionIndex(): string|Response
    {
        $team = $this->currentTeam();
        if (!$team) return $this->redirect(['/site/index']);

        // Expenses. SIP-0157: Contract::salary/Staff::salary are season totals; issue #73
        // standardized the weekly figure everywhere on SeasonHelper::periodicWage() (1/12 of
        // the season total, the same formula Dashboard and DigestBuilder already use), instead
        // of the season-length-dependent "/ seasonDays * 7" this page used to compute on its own.
        $playerWagesSeasonTotal = (int) Contract::find()
            ->where(['team_id' => $team->id, 'status' => Contract::STATUS_ACTIVE])
            ->sum('salary');
        $staffWagesSeasonTotal = (int) Staff::find()
            ->where(['team_id' => $team->id])
            ->sum('salary');
        $playerWagesWeekly = SeasonHelper::periodicWage($playerWagesSeasonTotal);
        $totalWagesWeekly = SeasonHelper::periodicWage($playerWagesSeasonTotal + $staffWagesSeasonTotal);
        // Staff is the remainder, not its own periodicWage(): rounding player and staff
        // separately can be off by €1 from the combined total shown on Dashboard.
        $staffWagesWeekly = $totalWagesWeekly - $playerWagesWeekly;

        // Income
        $stadium = Stadium::findOne(['team_id' => $team->id]);
        $nextLeagueFixture = Fixture::find()
            ->alias('f')
            ->innerJoin(Competition::tableName() . ' c', 'c.id = f.competition_id')
            ->where(['or', ['f.home_team_id' => $team->id], ['f.away_team_id' => $team->id]])
            ->andWhere(['f.status' => Fixture::STATUS_SCHEDULED])
            ->andWhere(['c.type' => 'league'])
            ->orderBy(['f.match_date' => SORT_ASC])
            ->one();
        $weeklyStadiumIncome = MatchRevenueService::estimateForTeam(
            $nextLeagueFixture,
            $stadium,
            (int) $team->id
        );

        // Issue #86: say what the stadium estimate is based on, so a €0 row is explained.
        $stadiumIncomeBasis = match (true) {
            $nextLeagueFixture === null || $stadium === null => 'none',
            (int) $nextLeagueFixture->home_team_id === (int) $team->id => 'home',
            default => 'away',
        };

        $sponsor = SponsorService::getActiveContractForTeam((int) $team->id);
        $weeklySponsorIncome = SponsorService::weeklyInstallment($sponsor);
        $weeklyTvRights = \app\components\TvRightsService::weeklyInstallment((int) $team->id);
        $weeklyAmenityIncome = \app\components\StadiumAmenityService::weeklyInstallment((int) $team->id);

        // SIP-0172: weekly maintenance cost of stadium + all built infrastructures.
        $stadiumMaintenance = $stadium ? $stadium->maintenanceCost() : 0;
        $infrastructureMaintenance = 0;
        foreach (ClubInfrastructure::find()->where(['team_id' => $team->id])->all() as $infra) {
            /** @var ClubInfrastructure $infra */
            $infrastructureMaintenance += $infra->maintenanceCost();
        }

        // Actual cash flow (last 7 days), from the real budget ledger.
        $sevenDaysAgo = time() - 7 * 24 * 3600;
        $actualIncome = (int) TeamTransaction::find()
            ->where(['team_id' => $team->id, 'wallet' => TeamTransaction::WALLET_BUDGET])
            ->andWhere(['>=', 'created_at', $sevenDaysAgo])
            ->andWhere(['>', 'amount', 0])
            ->sum('amount');
        $actualExpenses = abs((int) TeamTransaction::find()
            ->where(['team_id' => $team->id, 'wallet' => TeamTransaction::WALLET_BUDGET])
            ->andWhere(['>=', 'created_at', $sevenDaysAgo])
            ->andWhere(['<', 'amount', 0])
            ->sum('amount'));

        return $this->render('index', [
            'team' => $team,
            'playerWagesWeekly' => $playerWagesWeekly,
            'staffWagesWeekly' => $staffWagesWeekly,
            'totalWagesWeekly' => $totalWagesWeekly,
            'weeklyStadiumIncome' => $weeklyStadiumIncome,
            'stadiumIncomeBasis' => $stadiumIncomeBasis,
            'weeklySponsorIncome' => $weeklySponsorIncome,
            'hasActiveSponsor' => $sponsor !== null,
            'weeklyTvRights' => $weeklyTvRights,
            'weeklyAmenityIncome' => $weeklyAmenityIncome,
            'stadiumMaintenance' => $stadiumMaintenance,
            'infrastructureMaintenance' => $infrastructureMaintenance,
            'actualIncome' => $actualIncome,
            'actualExpenses' => $actualExpenses,
            'wageDue' => WagePaymentService::pendingFor((int) $team->id),
        ]);
    }

    /**
     * Bugfix E2: ledger of all budget/academy_budget movements with real dates.
     */
    public function actionMovements(): string|Response
    {
        $team = $this->currentTeam();
        if (!$team) return $this->redirect(['/site/index']);

        $wallet = (string) Yii::$app->request->get('wallet', '');
        $query = TeamTransaction::find()->where(['team_id' => $team->id]);
        if (in_array($wallet, [TeamTransaction::WALLET_BUDGET, TeamTransaction::WALLET_ACADEMY], true)) {
            $query->andWhere(['wallet' => $wallet]);
        }

        $dataProvider = new ActiveDataProvider([
            'query' => $query,
            'sort' => ['defaultOrder' => ['created_at' => SORT_DESC, 'id' => SORT_DESC]],
            'pagination' => ['pageSize' => 25],
        ]);

        return $this->render('movements', [
            'team' => $team,
            'wallet' => $wallet,
            'dataProvider' => $dataProvider,
        ]);
    }
}
