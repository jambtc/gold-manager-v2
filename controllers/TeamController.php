<?php

declare(strict_types=1);

namespace app\controllers;

use app\components\TeamAccessTrait;
use Yii;
use app\components\CoachTraitService;
use app\components\SeasonHelper;
use app\components\StandingsHelper;
use app\components\NotificationService;
use app\components\TrophyService;
use app\models\ClubRivalry;
use app\models\ClubFixturesSearch;
use app\models\Staff;
use app\models\Fixture;
use app\models\ManagerReputation;
use app\models\NewsItem;
use app\models\Standing;
use app\models\Team;
use app\models\Player;
use yii\web\Controller;
use yii\web\NotFoundHttpException;
use yii\filters\AccessControl;
use yii\web\Response;

class TeamController extends Controller
{
    use TeamAccessTrait;

    public function behaviors(): array
    {
        return [
            'access' => [
                'class' => AccessControl::class,
                'except' => ['profile'],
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
     * Displays the squad of the logged-in user's team.
     */
    public function actionView(): Response|string
    {
        $team = $this->currentTeam();

        if (!$team) {
            // If no team, maybe redirect to creation (future step)
            return $this->redirect(['/site/index']);
        }

        $players = Player::find()
            ->where(['team_id' => $team->id, 'is_youth' => 0])
            ->orderBy(['position' => SORT_ASC, 'general_skill' => SORT_DESC])
            ->all();

        $season = SeasonHelper::currentLeagueSeason();

        $seasonStatsMap = \app\components\SquadSeasonStats::goalsAssists((int) $team->id, $season);

        $skillPreviousMap = [];
        $playerIds = array_map(static fn(Player $player): int => (int) $player->id, $players);
        $playerIds = array_values(array_filter(array_unique($playerIds), static fn(int $id): bool => $id > 0));
        if (!empty($playerIds)) {
            $placeholders = [];
            $params = [
                ':teamId' => (int) $team->id,
                ':teamIdPrev' => (int) $team->id,
            ];
            foreach ($playerIds as $idx => $playerId) {
                $ph = ':playerId' . $idx;
                $placeholders[] = $ph;
                $params[$ph] = $playerId;
            }

            $snapshotRows = Yii::$app->db->createCommand(
                'SELECT
                    ts.player_id,
                    ts.snapshot_date,
                    ts.skill_po,
                    ts.skill_df,
                    ts.skill_cn,
                    ts.skill_pa,
                    ts.skill_rg,
                    ts.skill_cr,
                    ts.skill_tc,
                    ts.skill_tr,
                    ts.form,
                    ts.freshness,
                    ts.condition_val
                 FROM {{%training_snapshot}} ts
                 JOIN (
                    SELECT player_id, MAX(snapshot_date) AS snapshot_date
                    FROM {{%training_snapshot}}
                    WHERE team_id = :teamIdPrev
                      AND snapshot_date < CURDATE()
                      AND player_id IN (' . implode(',', $placeholders) . ')
                    GROUP BY player_id
                 ) prev ON prev.player_id = ts.player_id AND prev.snapshot_date = ts.snapshot_date
                 WHERE ts.team_id = :teamId',
                $params
            )->queryAll();

            foreach ($snapshotRows as $row) {
                $skillPreviousMap[(int) $row['player_id']] = [
                    'skill_po' => (int) $row['skill_po'],
                    'skill_df' => (int) $row['skill_df'],
                    'skill_cn' => (int) $row['skill_cn'],
                    'skill_pa' => (int) $row['skill_pa'],
                    'skill_rg' => (int) $row['skill_rg'],
                    'skill_cr' => (int) $row['skill_cr'],
                    'skill_tc' => (int) $row['skill_tc'],
                    'skill_tr' => (int) $row['skill_tr'],
                    'form' => (int) $row['form'],
                    'freshness' => (int) $row['freshness'],
                    'condition_val' => (int) $row['condition_val'],
                ];
            }
        }

        // Issue #87: the reason next to condition below the floor and morale in crisis.
        $recentMinutes = \app\components\ConditionRhythmHelper::recentMinutes($playerIds, time());
        $contracts = $playerIds === [] ? [] : \app\models\Contract::find()
            ->where(['player_id' => $playerIds, 'status' => \app\models\Contract::STATUS_ACTIVE])
            ->indexBy('player_id')
            ->all();
        $statusReasons = [];
        foreach ($players as $player) {
            $pid = (int) $player->id;
            $minutes = $recentMinutes[$pid] ?? 0;
            $statusReasons[$pid] = [
                'condition' => \app\components\PlayerStatusReason::condition($player, $minutes),
                'morale' => \app\components\PlayerStatusReason::morale($player, $contracts[$pid] ?? null, $season, $minutes),
            ];
        }

        return $this->render('view', [
            'team' => $team,
            'players' => $players,
            'valuator' => Yii::$app->get('playerValuator'),
            'seasonStatsMap' => $seasonStatsMap,
            'season' => $season,
            'skillPreviousMap' => $skillPreviousMap,
            'statusReasons' => $statusReasons,
        ]);
    }

    /**
     * SIP-0211 Part B: grant the head-coach "Rest Day" after a win. It does NOT change
     * any freshness or gym values directly — it flags the team so the NEXT daily
     * training cycle treats the gym as 0 (rest, freshness recovery) ONLY for the
     * players who actually played the last match, bypassing their stored gym plan.
     */
    public function actionCoachRestDay(): Response
    {
        $team = $this->currentTeam();
        if (!$team || !Yii::$app->request->isPost) {
            return $this->redirect(['/training/index']);
        }
        if (CoachTraitService::teamTrait((int) $team->id) !== Staff::TRAIT_REST_DAY) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Your head coach does not have this trait.'));
            return $this->redirect(['/training/index']);
        }
        if ((int) $team->coach_rest_available !== 1) {
            Yii::$app->session->setFlash('info', Yii::t('app', 'A rest day becomes available after a win.'));
            return $this->redirect(['/training/index']);
        }

        // The last finished match: its players are the ones who earned the rest.
        $lastFixture = Fixture::find()
            ->where(['status' => Fixture::STATUS_FINISHED])
            ->andWhere(['or', ['home_team_id' => $team->id], ['away_team_id' => $team->id]])
            ->orderBy(['match_date' => SORT_DESC])
            ->one();

        $team->coach_rest_pending = 1;
        $team->coach_rest_fixture_id = $lastFixture ? (int) $lastFixture->id : null;
        $team->coach_rest_available = 0;
        $team->save(false, ['coach_rest_pending', 'coach_rest_fixture_id', 'coach_rest_available']);

        // SIP-0211: news that the coach granted a rest day.
        NotificationService::notify(
            (int) $team->user_id,
            NewsItem::CAT_STAFF,
            '😴',
            Yii::t('app', 'Rest day granted'),
            Yii::t('app', 'The head coach gave the squad a rest day after the match: players who featured will recover freshness instead of training.'),
            '/training/index',
            0,
            Yii::t('app', 'Rest day granted') . "\n" . Yii::t('app', 'The players who featured will rest and recover freshness.')
        );

        Yii::$app->session->setFlash('success', Yii::t('app', 'Rest day granted: the players who featured will rest at the next training cycle.'));
        return $this->redirect(['/training/index']);
    }

    /**
     * SIP-0211 Part B: use the head-coach "Motivator" trait to boost squad morale.
     * Has a cooldown of a few games between uses.
     */
    public function actionCoachMotivator(): Response
    {
        $team = $this->currentTeam();
        if (!$team || !Yii::$app->request->isPost) {
            return $this->redirect(['view']);
        }
        if (CoachTraitService::teamTrait((int) $team->id) !== Staff::TRAIT_MOTIVATOR) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Your head coach does not have this trait.'));
            return $this->redirect(['view']);
        }
        if ((int) $team->coach_motivator_cd > 0) {
            Yii::$app->session->setFlash('info', Yii::t('app', 'The motivator is on cooldown for {n} more game(s).', ['n' => (int) $team->coach_motivator_cd]));
            return $this->redirect(['view']);
        }

        $boost = CoachTraitService::MOTIVATOR_MORALE;
        Player::updateAll(
            ['morale' => new \yii\db\Expression('LEAST(100, morale + :b)', [':b' => $boost])],
            ['team_id' => (int) $team->id, 'is_youth' => 0]
        );
        $team->coach_motivator_cd = CoachTraitService::MOTIVATOR_COOLDOWN_GAMES;
        $team->save(false, ['coach_motivator_cd']);

        Yii::$app->session->setFlash('success', Yii::t('app', 'Team talk delivered: squad morale +{b}.', ['b' => $boost]));
        return $this->redirect(['view']);
    }

    /**
     * Public club page: crest, current standings, season history,
     * trophies (if managed by a user) and rivalries. Reachable for
     * any team, including CPU-controlled ones (SIP-0171 follow-up).
     */
    public function actionProfile(int $id): string
    {
        $team = Team::findOne($id);
        if (!$team) {
            throw new NotFoundHttpException(Yii::t('app', 'Team not found.'));
        }

        $manager = $team->user_id ? \app\models\User::findOne((int) $team->user_id) : null;
        $trophies   = $team->user_id ? TrophyService::forUser((int) $team->user_id) : [];
        $reputation = $team->user_id ? ManagerReputation::findOne(['user_id' => (int) $team->user_id]) : null;

        $standings = Standing::find()
            ->where(['team_id' => $team->id])
            ->with('competition')
            ->all();

        $standingRows = [];
        foreach ($standings as $standing) {
            if ($standing->competition->type !== 'league') {
                continue;
            }
            $standingRows[] = [
                'competition' => $standing->competition,
                'position'    => StandingsHelper::tablePosition($standing),
                'standing'    => $standing,
            ];
        }
        usort($standingRows, static function (array $a, array $b): int {
            $tierA = (int) ($a['competition']->tier ?? 0);
            $tierB = (int) ($b['competition']->tier ?? 0);
            if ($tierA !== $tierB) {
                return $tierB <=> $tierA; // Serie C first for new managers, Serie A last
            }
            $groupA = (int) ($a['competition']->group_number ?? 0);
            $groupB = (int) ($b['competition']->group_number ?? 0);
            return $groupA <=> $groupB;
        });

        $matchFilters = null;
        $matchProvider = null;
        if (!Yii::$app->user->isGuest) {
            $matchFilters = new ClubFixturesSearch();
            $matchProvider = $matchFilters->search((int) $team->id, Yii::$app->request->queryParams);
        }

        return $this->render('profile', [
            'team'          => $team,
            'manager'       => $manager,
            'trophies'      => $trophies,
            'reputation'    => $reputation,
            'seasonHistory' => $this->loadTeamSeasonHistory((int) $team->id),
            'clubRivalries' => $this->loadClubRivalries((int) $team->id),
            'standingRows'  => $standingRows,
            'matchFilters' => $matchFilters,
            'matchProvider' => $matchProvider,
        ]);
    }

    /**
     * Archived final standings for this team across past seasons,
     * regardless of whether the team is/was user-managed.
     */
    private function loadTeamSeasonHistory(int $teamId): array
    {
        return Yii::$app->db->createCommand(
            'SELECT sa.season, c.name AS comp, sa.final_position AS position, sa.points, c.tier
             FROM {{%standing_archive}} sa
             JOIN {{%competition}} c ON c.id = sa.competition_id
             WHERE sa.team_id = :teamId
             ORDER BY sa.season DESC, sa.final_position ASC
             LIMIT 30',
            [':teamId' => $teamId]
        )->queryAll();
    }

    /**
     * Head-to-head rivalry stats for this team, from the opponent's
     * perspective normalized to "my_*" / "opp_*".
     */
    private function loadClubRivalries(int $teamId): array
    {
        $rivalries = [];
        $raw = ClubRivalry::find()
            ->where(['OR', ['team_a_id' => $teamId], ['team_b_id' => $teamId]])
            ->orderBy(['score' => SORT_DESC])
            ->limit(5)
            ->all();

        foreach ($raw as $r) {
            $isA     = $teamId === (int) $r->team_a_id;
            $oppId   = $isA ? (int) $r->team_b_id : (int) $r->team_a_id;
            $oppTeam = Team::findOne($oppId);
            $rivalries[] = [
                'opponent_id'   => $oppId,
                'opponent_name' => $oppTeam ? (string) $oppTeam->name : '?',
                'matches'       => (int) $r->matches_played,
                'my_wins'       => $isA ? (int) $r->team_a_wins : (int) $r->team_b_wins,
                'opp_wins'      => $isA ? (int) $r->team_b_wins : (int) $r->team_a_wins,
                'draws'         => (int) $r->draws,
                'goals'         => (int) $r->goals_total,
                'score'         => (int) $r->score,
            ];
        }

        return $rivalries;
    }
}
