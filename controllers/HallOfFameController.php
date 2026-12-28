<?php
declare(strict_types=1);

namespace app\controllers;

use app\components\TeamAccessTrait;
use app\models\{Competition, CompetitionHonour, HallOfFameSearch, Standing};
use Yii;
use yii\data\ActiveDataProvider;
use yii\db\Expression;
use yii\filters\{AccessControl, VerbFilter};
use yii\web\{BadRequestHttpException, Controller, NotFoundHttpException};

final class HallOfFameController extends Controller
{
    use TeamAccessTrait;

    public function behaviors(): array
    {
        return ['access' => ['class' => AccessControl::class, 'rules' => [['allow' => true, 'roles' => ['@']]]],
            'verbs' => ['class' => VerbFilter::class, 'actions' => ['index' => ['GET']]]];
    }

    public function actionIndex(): string
    {
        $filter = new HallOfFameSearch();
        $filter->load(Yii::$app->request->get(), '');
        if (!$filter->validate()) { throw new BadRequestHttpException(Yii::t('app', 'Invalid filters.')); }
        $query = CompetitionHonour::find()->where(['source_kind' => $filter->kind]);
        foreach (['country' => 'country_code', 'tier' => 'tier', 'group' => 'group_number'] as $field => $column) {
            if ($filter->$field !== '') { $query->andWhere([$column => $filter->$field]); }
        }
        $options = (clone $query)->select(['series_key', 'competition_name', 'country_code', 'tier', 'group_number'])
            ->orderBy(['season' => SORT_DESC, 'id' => SORT_DESC])->asArray()->all();
        $series = [];
        foreach ($options as $option) { $series[$option['series_key']] ??= $option; }
        uasort($series, static fn(array $a, array $b): int => [$a['country_code'], $a['tier'], $a['group_number'], $a['competition_name']]
            <=> [$b['country_code'], $b['tier'], $b['group_number'], $b['competition_name']]);
        if ($filter->series !== '' && !isset($series[$filter->series])) { throw new NotFoundHttpException(); }
        if ($filter->series === '') {
            // Issue #82: with no choice made, open on the manager's own league or national cup.
            $own = $this->ownSeriesKey($filter);
            $filter->series = $own !== null && isset($series[$own]) ? $own : (array_key_first($series) ?? '');
        }
        $selected = (clone $query)->andWhere(['series_key' => $filter->series]);
        $latest = (clone $selected)->orderBy(['season' => SORT_DESC, 'id' => SORT_DESC])->asArray()->one();
        $seasons = (clone $selected)->select('season')->distinct()->orderBy(['season' => SORT_DESC])->column();
        $history = (clone $selected)->andFilterWhere(['season' => $filter->season])->andFilterWhere(['like', 'winner_name', $filter->q]);
        $provider = new ActiveDataProvider(['query' => $history->orderBy(['season' => $filter->order === 'asc' ? SORT_ASC : SORT_DESC, 'id' => SORT_DESC]),
            'sort' => false, 'pagination' => ['pageSize' => 20, 'pageSizeLimit' => [20, 20]]]);
        $clubs = (clone $selected)->select(['winner_identity', 'winner_name' => new Expression('MAX(winner_name)'),
            'titles' => new Expression('COUNT(*)')])->groupBy('winner_identity')->orderBy(['titles' => SORT_DESC, 'winner_name' => SORT_ASC])->limit(15)->asArray()->all();
        $countries = CompetitionHonour::find()->select('country_code')->distinct()->where(['source_kind' => $filter->kind])->orderBy('country_code')->column();
        return $this->render('index', compact('filter', 'series', 'latest', 'seasons', 'provider', 'clubs', 'countries'));
    }

    /** Series key of the manager's current league (or national cup), when no filter narrows the list. */
    private function ownSeriesKey(HallOfFameSearch $filter): ?string
    {
        if ($filter->country !== '' || $filter->tier !== '' || $filter->group !== '' || $filter->kind === 'champions') {
            return null;
        }
        $team = $this->currentTeam();
        $league = $team === null ? null : Competition::find()->alias('c')
            ->innerJoin(Standing::tableName() . ' s', 's.competition_id = c.id')
            ->where(['s.team_id' => $team->id, 'c.type' => 'league'])
            // Review on #120: if an older league row survives, the most recent season wins.
            ->orderBy(['c.season' => SORT_DESC, 's.id' => SORT_DESC])
            ->one();
        if ($league === null) {
            return null;
        }

        return $filter->kind === 'league' ? 'league:' . $league->id : 'national:' . $league->country_code;
    }
}
