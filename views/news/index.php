<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var array<string, app\models\NewsItem[]> $grouped */
/** @var string[] $allCategories */
/** @var string $activeCategory */
/** @var yii\data\Pagination $pagination */

use app\models\NewsItem;
use yii\helpers\Html;
use yii\widgets\LinkPager;

$this->title = Yii::t('app', 'News');
$this->params['breadcrumbs'][] = $this->title;

$priorityColors = [0 => 'var(--text-secondary)', 1 => 'var(--gold)', 2 => '#f87171'];

$dayLabel = function (string $date): string {
    $ts    = strtotime($date);
    $today = date('Y-m-d');
    $yest  = date('Y-m-d', strtotime('-1 day'));
    if ($date === $today) return Yii::t('app', 'Today');
    if ($date === $yest)  return Yii::t('app', 'Yesterday');
    // Issue #83: month name in the manager's language.
    return Yii::$app->formatter->asDate($ts, 'd MMM yyyy');
};

?>

<div class="py-2">
    <div class="d-flex align-items-center justify-content-between mb-3">
        <h1 class="h3 fw-black mb-0"><i class="bi bi-bell text-gold me-2"></i><?= Yii::t('app', 'News') ?></h1>
    </div>

    <?php if (!empty($allCategories)): ?>
    <div class="d-flex gap-2 flex-wrap mb-4">
        <?= Html::a(
            '<i class="bi bi-grid me-1"></i>' . Yii::t('app', 'All'),
            ['/news/index'],
            ['class' => 'btn btn-sm ' . ($activeCategory === '' ? 'btn-gold' : 'btn-outline-secondary'), 'encode' => false]
        ) ?>
        <?php foreach ($allCategories as $cat): ?>
        <?= Html::a(
            '<i class="bi ' . NewsItem::categoryIcon($cat) . ' me-1" aria-hidden="true"></i>' . Html::encode(NewsItem::categoryLabel($cat)),
            ['/news/index', 'category' => $cat],
            ['class' => 'btn btn-sm ' . ($activeCategory === $cat ? 'btn-gold' : 'btn-outline-secondary'), 'encode' => false, 'aria-current' => $activeCategory === $cat ? 'page' : null]
        ) ?>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php if (empty($grouped)): ?>
    <div class="gm-card text-center py-5 text-muted-gm">
        <i class="bi bi-bell-slash fs-1 d-block mb-2"></i>
        <?= Yii::t('app', 'No news for now.') ?>
    </div>
    <?php else: ?>
    <?php foreach ($grouped as $date => $items): ?>
    <div class="mb-1" style="font-size:.68rem;color:var(--text-secondary);text-transform:uppercase;letter-spacing:.08em;padding:.4rem 0">
        <?= $dayLabel($date) ?>
    </div>
    <div class="gm-card mb-4 p-0" style="overflow:hidden">
        <?php foreach ($items as $i => $item): ?>
        <div style="display:flex;align-items:flex-start;gap:.8rem;padding:.85rem 1rem;
                    <?= $i > 0 ? 'border-top:1px solid var(--border)' : '' ?>;
                    background:<?= $item->is_read ? 'transparent' : 'rgba(245,158,11,.04)' ?>">
            <?php $emoji = $item->displayEmoji(); ?>
            <div style="font-size:1.35rem;flex-shrink:0;margin-top:.1rem" aria-hidden="true"><?= $emoji !== null ? Html::encode($emoji) : '<i class="bi ' . NewsItem::categoryIcon((string) $item->category) . ' text-muted-gm"></i>' ?></div>
            <div style="flex:1;min-width:0">
                <div style="display:flex;align-items:center;gap:.4rem;margin-bottom:.15rem">
                    <span style="font-weight:700;font-size:.85rem;color:<?= $priorityColors[$item->priority] ?? 'var(--text-primary)' ?>">
                        <?= Html::encode($item->title) ?>
                    </span>
                    <?php if ($activeCategory === ''): ?>
                    <span class="badge" style="background:rgba(255,255,255,.07);color:var(--text-secondary);font-size:.6rem;font-weight:500">
                        <i class="bi <?= NewsItem::categoryIcon((string) $item->category) ?> me-1" aria-hidden="true"></i><?= Html::encode(NewsItem::categoryLabel((string) $item->category)) ?>
                    </span>
                    <?php endif; ?>
                </div>
                <?= $this->render('_digest', ['item' => $item]) ?>
                <?php if ($item->link_url): ?>
                <a href="<?= Html::encode($item->link_url) ?>" class="btn btn-outline-secondary btn-sm py-0 px-2" style="font-size:.7rem"
                   aria-label="<?= Html::encode(Yii::t('app', 'View: {title}', ['title' => $item->title])) ?>">
                    <?= Yii::t('app', 'View →') ?>
                </a>
                <?php endif; ?>
            </div>
            <div style="flex-shrink:0;font-size:.65rem;color:var(--text-secondary);white-space:nowrap;margin-top:.2rem">
                <?= date('H:i', $item->created_at) ?>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endforeach; ?>
    <?php if ($pagination->getPageCount() > 1): ?>
    <nav aria-label="<?= Html::encode(Yii::t('app', 'News pages')) ?>">
        <?= LinkPager::widget([
            'pagination' => $pagination,
            'options' => ['class' => 'pagination pagination-sm flex-wrap mb-0'],
            'linkOptions' => ['class' => 'page-link'],
            'pageCssClass' => 'page-item',
            'prevPageCssClass' => 'page-item prev',
            'nextPageCssClass' => 'page-item next',
            'activePageCssClass' => 'active',
            'disabledPageCssClass' => 'disabled',
            'disabledListItemSubTagOptions' => ['tag' => 'span', 'class' => 'page-link'],
            'prevPageLabel' => '<span aria-hidden="true">‹</span><span class="visually-hidden">' . Html::encode(Yii::t('app', 'Previous page')) . '</span>',
            'nextPageLabel' => '<span aria-hidden="true">›</span><span class="visually-hidden">' . Html::encode(Yii::t('app', 'Next page')) . '</span>',
        ]) ?>
    </nav>
    <?php endif; ?>
    <?php endif; ?>
</div>
