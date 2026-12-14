<?php

declare(strict_types=1);

namespace app\models;

use app\components\SeasonHelper;
use Yii;
use yii\base\Model;
use yii\data\ActiveDataProvider;
use yii\web\BadRequestHttpException;

/** Read-only team history, independent of the team's current competition. */
final class ClubFixturesSearch extends Model
{
    public $season;
    public $type = 'all';
    public $status = 'all';
    public $page = 1;
    public array $seasons = [];

    public function rules(): array
    {
        return [
            [['season', 'page'], 'required'],
            [['season', 'page'], 'integer', 'min' => 1, 'max' => 1000000],
            [['type'], 'in', 'range' => ['all', Competition::TYPE_LEAGUE, Competition::TYPE_CUP,
                Competition::TYPE_FRIENDLY, Competition::TYPE_PLAYOFF, Competition::TYPE_YOUTH]],
            [['status'], 'in', 'range' => ['all', 'scheduled', 'playing', 'finished']],
        ];
    }

    public function search(int $teamId, array $params): ActiveDataProvider
    {
        $currentSeason = SeasonHelper::currentLeagueSeason();
        $this->season = $currentSeason;
        $this->load($params, '');
        if (!$this->validate()) {
            throw new BadRequestHttpException(Yii::t('app', 'Invalid filters.'));
        }

        $query = Fixture::find()->alias('f')
            ->innerJoin(['c' => Competition::tableName()], 'c.id = f.competition_id')
            ->where(['or', ['f.home_team_id' => $teamId], ['f.away_team_id' => $teamId]])
            ->andWhere(['c.type' => [Competition::TYPE_LEAGUE, Competition::TYPE_CUP,
                Competition::TYPE_FRIENDLY, Competition::TYPE_PLAYOFF, Competition::TYPE_YOUTH]]);
        $this->seasons = array_map('intval', (clone $query)->select('f.season')->distinct()->column());
        $this->seasons[] = $currentSeason;
        $this->seasons = array_values(array_unique($this->seasons));
        rsort($this->seasons, SORT_NUMERIC);
        if (!in_array((int) $this->season, $this->seasons, true)) {
            throw new BadRequestHttpException(Yii::t('app', 'Invalid filters.'));
        }
        $query->andWhere(['f.season' => (int) $this->season]);
        if ($this->type !== 'all') {
            $query->andWhere(['c.type' => $this->type]);
        }
        $statuses = ['scheduled' => Fixture::STATUS_SCHEDULED, 'playing' => Fixture::STATUS_PLAYING,
            'finished' => Fixture::STATUS_FINISHED];
        if ($this->status !== 'all') {
            $query->andWhere(['f.status' => $statuses[$this->status]]);
        }

        return new ActiveDataProvider([
            'query' => $query->select('f.*')->with(['homeTeam', 'awayTeam', 'competition'])
                ->orderBy(['f.match_date' => SORT_ASC, 'f.id' => SORT_ASC]),
            'sort' => false,
            'pagination' => ['pageSize' => 20, 'pageSizeLimit' => [20, 20], 'page' => (int) $this->page - 1,
                'route' => '/team/profile', 'params' => ['id' => $teamId, 'season' => (int) $this->season,
                    'type' => $this->type, 'status' => $this->status, '#' => 'club-matches']],
        ]);
    }
}
