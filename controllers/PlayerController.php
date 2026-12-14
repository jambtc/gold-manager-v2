<?php

declare(strict_types=1);

namespace app\controllers;
use app\components\TeamAccessTrait;

use app\models\Contract;
use app\models\MarketBid;
use app\models\Player;
use app\models\PlayerPool;
use app\models\Team;
use app\models\Transfer;
use app\models\TransferOffer;
use app\components\SeasonHelper;
use Yii;
use yii\data\Pagination;
use yii\db\Expression;
use yii\filters\AccessControl;
use yii\web\Controller;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;

class PlayerController extends Controller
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

    public function actionIndex(): string
    {
        $user = Yii::$app->user->identity;
        if (!$user || !$user->isAdmin()) {
            throw new ForbiddenHttpException(Yii::t('app', 'Admin only.'));
        }

        $request = Yii::$app->request;
        $q = trim((string) $request->get('q', ''));
        $position = strtoupper(trim((string) $request->get('position', '')));
        $youth = (string) $request->get('youth', '');

        $query = Player::find()
            ->alias('p')
            ->joinWith(['team t'])
            ->with('team');

        if ($q !== '') {
            $query->andWhere([
                'or',
                ['like', 'p.name', $q],
                ['like', 't.name', $q],
                ['like', 'p.nationality', $q],
            ]);
        }

        if (in_array($position, ['GK', 'DF', 'MF', 'WG', 'FW'], true)) {
            $query->andWhere(['p.position' => $position]);
        }

        if ($youth === '0' || $youth === '1') {
            $query->andWhere(['p.is_youth' => (int) $youth]);
        }

        $countQuery = clone $query;
        $pagination = new Pagination([
            'totalCount' => (int) $countQuery->count(),
            'pageSize' => 50,
            'pageSizeParam' => false,
        ]);

        $players = $query
            ->orderBy(new Expression("p.is_youth ASC, FIELD(p.position,'GK','DF','MF','WG','FW') ASC, p.general_skill DESC, p.name ASC"))
            ->offset($pagination->offset)
            ->limit($pagination->limit)
            ->all();

        return $this->render('index', [
            'players' => $players,
            'pagination' => $pagination,
            'filters' => [
                'q' => $q,
                'position' => $position,
                'youth' => $youth,
            ],
        ]);
    }

    public function actionView(int $id, string $back = ''): string
    {
        $player = Player::findOne($id);
        if (!$player) {
            throw new NotFoundHttpException(Yii::t('app', 'Player not found.'));
        }

        $contract  = Contract::findOne(['player_id' => $id, 'status' => Contract::STATUS_ACTIVE]);
        $myTeam    = $this->currentTeam();
        $isMyPlayer = $myTeam && $player->team_id === $myTeam->id;
        // SIP-0250: stagioni di lega in cui il giocatore ha giocato (da fixture.season, non
        // competition.season che indica solo la corrente). Serve al selettore stagione.
        $playerSeasons = array_map('intval', Yii::$app->db->createCommand(
            'SELECT DISTINCT f.season
             FROM {{%player_stat}} ps
             JOIN {{%fixture}} f ON f.id = ps.fixture_id
             JOIN {{%competition}} c ON c.id = f.competition_id
             WHERE ps.player_id = :pid AND c.type = "league" AND f.season IS NOT NULL
             ORDER BY f.season DESC',
            [':pid' => $player->id]
        )->queryColumn());

        // La stagione corrente è sempre selezionabile (anche se non ancora giocata: mostra 0),
        // così è chiaro che il rollover è avvenuto; le stagioni passate restano consultabili.
        $currentSeason = SeasonHelper::currentLeagueSeason();
        $playerSeasons = array_values(array_unique(array_merge([$currentSeason], $playerSeasons)));
        rsort($playerSeasons);

        $requestedSeason = (int) Yii::$app->request->get('season', 0);
        $season = ($requestedSeason > 0 && in_array($requestedSeason, $playerSeasons, true))
            ? $requestedSeason
            : $currentSeason;

        $seasonStats = Yii::$app->db->createCommand(
            'SELECT
                COUNT(ps.id) AS matches,
                COALESCE(SUM(ps.minutes_played), 0) AS minutes_played,
                COALESCE(SUM(ps.goals), 0) AS goals,
                COALESCE(SUM(ps.assists), 0) AS assists,
                COALESCE(SUM(ps.yellow_cards), 0) AS yellow_cards,
                COALESCE(SUM(ps.red_cards), 0) AS red_cards,
                COALESCE(SUM(ps.saves), 0) AS saves,
                COALESCE(SUM(ps.clean_sheet), 0) AS clean_sheets,
                COALESCE(AVG(ps.rating), 0) AS avg_rating,
                (SELECT ps2.rating FROM {{%player_stat}} ps2
                 JOIN {{%fixture}} f2 ON f2.id = ps2.fixture_id
                 JOIN {{%competition}} c2 ON c2.id = f2.competition_id
                 WHERE ps2.player_id = :playerId2 AND c2.type = "league" AND f2.season = :season2
                 ORDER BY ps2.id DESC LIMIT 1) AS last_rating
             FROM {{%player_stat}} ps
             JOIN {{%fixture}} f ON f.id = ps.fixture_id
             JOIN {{%competition}} c ON c.id = f.competition_id
             WHERE ps.player_id = :playerId
               AND c.type = "league"
               AND f.season = :season',
            [':playerId' => $player->id, ':season' => $season,
             ':playerId2' => $player->id, ':season2' => $season]
        )->queryOne();

        // Totali di carriera (tutte le stagioni di lega).
        $careerStats = Yii::$app->db->createCommand(
            'SELECT
                COUNT(ps.id) AS matches,
                COALESCE(SUM(ps.minutes_played), 0) AS minutes_played,
                COALESCE(SUM(ps.goals), 0) AS goals,
                COALESCE(SUM(ps.assists), 0) AS assists,
                COALESCE(SUM(ps.yellow_cards), 0) AS yellow_cards,
                COALESCE(SUM(ps.red_cards), 0) AS red_cards,
                COALESCE(SUM(ps.saves), 0) AS saves,
                COALESCE(SUM(ps.clean_sheet), 0) AS clean_sheets,
                COALESCE(AVG(ps.rating), 0) AS avg_rating
             FROM {{%player_stat}} ps
             JOIN {{%fixture}} f ON f.id = ps.fixture_id
             JOIN {{%competition}} c ON c.id = f.competition_id
             WHERE ps.player_id = :playerId AND c.type = "league"',
            [':playerId' => $player->id]
        )->queryOne();

        $activeTransfer = Transfer::find()
            ->where(['player_id' => $id])
            ->andWhere(['status' => [Transfer::STATUS_LISTED, Transfer::STATUS_BID_MADE]])
            ->one();

        // Free agent in PlayerPool (no team) — show bid option on player detail
        $playerPool = null;
        $myPoolBid  = null;
        if ($player->team_id === null) {
            $playerPool = PlayerPool::find()
                ->where(['player_id' => $id])
                ->andWhere(['>', 'expires_at', time()])
                ->one();
            if ($playerPool && $myTeam) {
                $myPoolBid = MarketBid::find()
                    ->where([
                        'team_id'         => $myTeam->id,
                        'market_ref_id'   => $playerPool->id,
                        'status'          => MarketBid::STATUS_PENDING,
                    ])
                    ->andWhere(['market_type' => MarketBid::transferMarketTypes()])
                    ->one();
            }
        }

        // My pending TransferOffer for this player (if any team listed them)
        $myTransferOffer = null;
        if ($activeTransfer && $myTeam && (int) $activeTransfer->from_team_id !== (int) $myTeam->id) {
            $myTransferOffer = TransferOffer::find()
                ->where([
                    'transfer_id'  => $activeTransfer->id,
                    'from_team_id' => $myTeam->id,
                    'status'       => TransferOffer::STATUS_PENDING,
                ])
                ->one();
        }

        // SIP-0068: quadrant/cell experience heatmaps
        $quadrantHeatmap = $player->getQuadrantHeatmap();
        $cellHeatmap     = $player->getCellHeatmap();

        // Prev/next navigation ordered GK → DF → MF → FW, then by number.
        // Source decides roster: academy back => Primavera only, else first team only.
        $isYouthRoster = $back !== '' && (
            str_contains($back, '/academy/roster')
            || str_contains($back, 'academy%2Froster')
        );
        $teammates = Player::find()
            ->where(['team_id' => $player->team_id, 'is_youth' => $isYouthRoster ? 1 : 0])
            ->orderBy(new \yii\db\Expression("FIELD(position,'GK','DF','MF','WG','FW'), number ASC, name ASC"))
            ->select('id')
            ->column();
        $idx = array_search($player->id, $teammates);
        $prevPlayerId = ($idx !== false && $idx > 0) ? (int) $teammates[$idx - 1] : null;
        $nextPlayerId = ($idx !== false && $idx < count($teammates) - 1) ? (int) $teammates[$idx + 1] : null;

        return $this->render('view', [
            'player'           => $player,
            'contract'         => $contract,
            'valuator'         => Yii::$app->playerValuator,
            'myTeam'           => $myTeam,
            'isMyPlayer'       => $isMyPlayer,
            'seasonStats'      => $seasonStats,
            'careerStats'      => $careerStats,
            'season'           => $season,
            'playerSeasons'    => $playerSeasons,
            'currentSeason'    => $currentSeason,
            'backUrl'          => $back,
            'activeTransfer'   => $activeTransfer,
            'playerPool'       => $playerPool,
            'myPoolBid'        => $myPoolBid,
            'myTransferOffer'  => $myTransferOffer,
            'quadrantHeatmap'  => $quadrantHeatmap,
            'cellHeatmap'      => $cellHeatmap,
            'prevPlayerId'     => $prevPlayerId,
            'nextPlayerId'     => $nextPlayerId,
        ]);
    }
}
