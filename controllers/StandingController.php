<?php

declare(strict_types=1);

namespace app\controllers;

use app\components\SeasonHelper;
use app\components\StandingsHelper;
use app\components\TeamAccessTrait;
use app\components\YouthLeagueService;
use app\models\Competition;
use app\models\Fixture;
use app\models\Standing;
use app\models\StandingArchive;
use app\models\Team;
use Yii;
use yii\filters\AccessControl;
use yii\web\Controller;
use yii\web\NotFoundHttpException;

class StandingController extends Controller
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
        ];
    }

    /**
     * Displays the standing for a specific competition.
     */
    public function actionIndex(?int $competitionId = null, ?int $season = null): string
    {
        // Default: show the competition the logged-in manager belongs to
        if ($competitionId === null) {
            $myTeam = $this->currentTeam();
            if ($myTeam) {
                $myStanding = Standing::find()
                    ->alias('s')
                    ->innerJoin(Competition::tableName() . ' c', 'c.id = s.competition_id')
                    ->where(['s.team_id' => $myTeam->id, 'c.type' => 'league'])
                    ->one();
                $competitionId = $myStanding?->competition_id;
            }
            // Fallback: first competition ordered by tier desc (lowest tier first)
            if (!$competitionId) {
                $comp = Competition::find()
                    ->where(['type' => 'league'])
                    ->orderBy(['tier' => SORT_DESC, 'id' => SORT_ASC])
                    ->one();
                $competitionId = $comp?->id;
            }
        }

        $competition = Competition::findOne($competitionId);
        if (!$competition) {
            throw new NotFoundHttpException(Yii::t('app', 'Competition not found.'));
        }

        $currentSeason = (int) $competition->season;
        $availableSeasons = array_map('intval', StandingArchive::find()
            ->select('season')
            ->where(['competition_id' => $competitionId])
            ->distinct()
            ->column());
        $availableSeasons[] = $currentSeason;
        $availableSeasons = array_values(array_unique($availableSeasons));
        rsort($availableSeasons, SORT_NUMERIC);
        $selectedSeason = $season !== null && in_array($season, $availableSeasons, true)
            ? $season
            : $currentSeason;

        if ($selectedSeason === $currentSeason) {
            $standings = Standing::find()
                ->where(['competition_id' => $competitionId])
                ->with('team.user')
                ->orderBy(StandingsHelper::orderExpression())
                ->all();
        } else {
            $standings = StandingArchive::find()
                ->where(['competition_id' => $competitionId, 'season' => $selectedSeason])
                ->with('team.user')
                ->orderBy(['final_position' => SORT_ASC])
                ->all();
        }

        // All non-friendly competitions for the switcher
        $allComps = Competition::find()
            ->where(['type' => 'league'])
            ->orderBy(['tier' => SORT_ASC, 'group_number' => SORT_ASC])
            ->all();

        $myTeam = $this->currentTeam();

        $formByTeam = [];
        $teamIds = array_map(fn($s) => (int) $s->team_id, $standings);
        if (!empty($teamIds)) {
            foreach ($teamIds as $tid) {
                $fixtures = Fixture::find()
                    ->where([
                        'competition_id' => $competitionId,
                        'season' => $selectedSeason,
                        'status' => Fixture::STATUS_FINISHED,
                    ])
                    ->andWhere(['or', ['home_team_id' => $tid], ['away_team_id' => $tid]])
                    ->orderBy(['match_date' => SORT_DESC])
                    ->limit(5)
                    ->all();
                $form = [];
                foreach ($fixtures as $f) {
                    $isHome = (int) $f->home_team_id === $tid;
                    $gf = $isHome ? (int) $f->home_score : (int) $f->away_score;
                    $ga = $isHome ? (int) $f->away_score : (int) $f->home_score;
                    $form[] = $gf > $ga ? 'W' : ($gf === $ga ? 'D' : 'L');
                }
                $formByTeam[$tid] = array_reverse($form);
            }
        }

        return $this->render('index', [
            'competition' => $competition,
            'standings'   => $standings,
            'allComps'    => $allComps,
            'myTeamId'    => $myTeam?->id,
            'formByTeam'  => $formByTeam,
            'selectedSeason' => $selectedSeason,
            'availableSeasons' => $availableSeasons,
        ]);
    }

    /**
     * Mirror of actionIndex for the Primavera (youth) standings.
     */
    public function actionYouth(int $competitionId = null): string
    {
        $myTeam = $this->currentTeam();

        if ($competitionId === null) {
            $competition = $myTeam ? (new YouthLeagueService())->ensureForTeam($myTeam) : null;
        } else {
            $competition = Competition::findOne(['id' => $competitionId, 'type' => 'youth']);
        }

        if (!$competition) {
            throw new NotFoundHttpException(Yii::t('app', 'Primavera competition not ready yet.'));
        }

        $standings = Standing::find()
            ->where(['competition_id' => $competition->id])
            ->orderBy(StandingsHelper::orderExpression())
            ->all();

        // Issue #82: past seasons keep their youth rows; the switcher lists only this season's leagues.
        $allComps = Competition::find()
            ->where(['type' => 'youth', 'season' => SeasonHelper::currentLeagueSeason()])
            ->orderBy(['tier' => SORT_ASC, 'group_number' => SORT_ASC, 'country_code' => SORT_ASC])
            ->all();
        if (!in_array((int) $competition->id, array_map(static fn(Competition $c): int => (int) $c->id, $allComps), true)) {
            $allComps[] = $competition;
        }

        return $this->render('youth', [
            'competition' => $competition,
            'standings'   => $standings,
            'allComps'    => $allComps,
            'myTeamId'    => $myTeam?->id,
        ]);
    }
}
