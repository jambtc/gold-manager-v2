<?php

declare(strict_types=1);

namespace app\controllers;

use app\components\NewsService;
use app\models\NewsItem;
use Yii;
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
        $category = Yii::$app->request->get('category', '');
        NewsService::markAllRead($userId);
        // SIP-0213: the daily news mission. A no-op on days it was not drawn.
        \app\components\AchievementService::markDaily((int) $userId, 'news_read');

        $query = NewsItem::find()
            ->where(['user_id' => $userId])
            ->orderBy(['created_at' => SORT_DESC])
            ->limit(200);

        if ($category !== '') {
            $query->andWhere(['category' => $category]);
        }

        $items = $query->all();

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
        ]);
    }

    public function actionMarkRead(): Response
    {
        NewsService::markAllRead(Yii::$app->user->id);
        return $this->redirect(['index']);
    }
}
