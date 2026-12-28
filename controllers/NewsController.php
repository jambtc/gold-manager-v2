<?php

declare(strict_types=1);

namespace app\controllers;

use app\components\NewsService;
use app\models\NewsItem;
use Yii;
use yii\data\Pagination;
use yii\filters\AccessControl;
use yii\web\Controller;
use yii\web\Response;

class NewsController extends Controller
{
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
        $userId   = Yii::$app->user->id;
        $category = (string) Yii::$app->request->get('category', '');
        NewsService::markAllRead($userId);
        // SIP-0213: the daily news mission. A no-op on days it was not drawn.
        \app\components\AchievementService::markDaily((int) $userId, 'news_read');

        $query = NewsItem::find()
            ->where(['user_id' => $userId]);

        if ($category !== '') {
            $query->andWhere(['category' => $category]);
        }

        // Issue #83: paginated instead of the latest 200 in one page.
        $pagination = new Pagination([
            'totalCount' => (int) (clone $query)->count(),
            'pageSize' => 30,
            'pageSizeParam' => false,
        ]);
        $items = $query
            ->orderBy(['created_at' => SORT_DESC, 'id' => SORT_DESC])
            ->offset($pagination->offset)
            ->limit($pagination->limit)
            ->all();

        $grouped = [];
        foreach ($items as $item) {
            $day = date('Y-m-d', $item->created_at);
            $grouped[$day][] = $item;
        }

        // Collect all categories present for this user
        $allCategories = NewsItem::find()
            ->select('category')
            ->where(['user_id' => $userId])
            ->distinct()
            ->column();
        sort($allCategories);

        return $this->render('index', [
            'grouped'       => $grouped,
            'allCategories' => $allCategories,
            'activeCategory' => $category,
            'pagination'    => $pagination,
        ]);
    }

    public function actionMarkRead(): Response
    {
        NewsService::markAllRead(Yii::$app->user->id);
        return $this->redirect(['index']);
    }
}
