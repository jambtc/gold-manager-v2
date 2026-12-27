<?php

declare(strict_types=1);

namespace app\controllers;

use app\components\CupCompetitionService;
use app\components\SeasonHelper;
use app\components\TeamAccessTrait;
use app\models\CupParticipant;
use app\models\CupTournament;
use yii\filters\AccessControl;
use yii\web\Controller;

/** Read-only cup bracket pages. Progression belongs to the orchestrator. */
final class CupController extends Controller
{
    use TeamAccessTrait;

    public function behaviors(): array
    {
        return [
            'access' => [
                'class' => AccessControl::class,
                'rules' => [['allow' => true, 'roles' => ['@']]],
            ],
        ];
    }

    public function actionNational(?int $season = null, string $mode = 'calendar', ?int $round = null): string
    {
        $team = $this->requireTeam();

        return $this->renderCup(
            CupTournament::SCOPE_NATIONAL,
            strtoupper((string) $team->country_code),
            $season,
            $mode,
            $round
        );
    }

    public function actionChampions(?int $season = null, string $mode = 'calendar', ?int $round = null): string
    {
        return $this->renderCup(CupTournament::SCOPE_CHAMPIONS, 'XX', $season, $mode, $round);
    }

    private function renderCup(
        string $scope,
        string $countryCode,
        ?int $season,
        string $mode,
        ?int $round
    ): string
    {
        $query = CupTournament::find()
            ->where(['scope' => $scope, 'country_code' => $countryCode])
            ->orderBy(['season' => SORT_DESC, 'id' => SORT_DESC]);
        $available = (clone $query)->all();

        $cup = $season === null
            ? ($available[0] ?? null)
            : (clone $query)->andWhere(['season' => $season])->one();

        if ($cup !== null) {
            $cup = CupTournament::find()
                ->with([
                    'competition',
                    'participants.team',
                    'ties.fixture.homeTeam',
                    'ties.fixture.awayTeam',
                    'ties.homeTeam',
                    'ties.awayTeam',
                    'ties.winnerTeam',
                    'winnerTeam',
                    'runnerUpTeam',
                ])
                ->where(['id' => (int) $cup->id])
                ->one();
        }

        $myTeam = $this->currentTeam();
        $qualified = $cup !== null && $myTeam !== null
            ? CupParticipant::find()->where(['cup_id' => (int) $cup->id, 'team_id' => (int) $myTeam->id])->exists()
            : false;

        // Issue #81: until the current season's cup is drawn (SIP-0295 timing), say when it
        // starts instead of silently showing last season's completed edition.
        $currentSeason = SeasonHelper::currentLeagueSeason();
        $currentCupExists = false;
        foreach ($available as $option) {
            if ((int) $option->season === $currentSeason) {
                $currentCupExists = true;
                break;
            }
        }
        $upcomingSeason = $currentCupExists ? null : $currentSeason;
        $upcomingOpensAt = $upcomingSeason === null
            ? null
            : CupCompetitionService::expectedOpenDate($scope, $countryCode, $upcomingSeason);

        $mode = $mode === 'bracket' ? 'bracket' : 'calendar';
        $selectedRound = 1;
        if ($cup !== null) {
            $totalRounds = max(1, (int) $cup->total_rounds);
            $defaultRound = $cup->status === CupTournament::STATUS_COMPLETED
                ? $totalRounds
                : max(1, (int) $cup->current_round);
            $selectedRound = max(1, min($totalRounds, $round ?? $defaultRound));
        }

        return $this->render('index', [
            'scope' => $scope,
            'cup' => $cup,
            'available' => $available,
            'myTeamId' => $myTeam?->id,
            'qualified' => $qualified,
            'currentSeason' => $currentSeason,
            'upcomingSeason' => $upcomingSeason,
            'upcomingOpensAt' => $upcomingOpensAt,
            'mode' => $mode,
            'selectedRound' => $selectedRound,
        ]);
    }
}
