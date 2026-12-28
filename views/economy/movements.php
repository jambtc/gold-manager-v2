<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Team $team */
/** @var string $wallet */
/** @var yii\data\ActiveDataProvider $dataProvider */

use yii\helpers\Html;
use app\models\TeamTransaction;

$this->title = Yii::t('app', 'Movements');
$this->params['breadcrumbs'][] = ['label' => Yii::t('app', 'Financial Balance'), 'url' => ['/economy/index']];
$this->params['breadcrumbs'][] = $this->title;

$transactions = $dataProvider->getModels();
?>

<div class="economy-movements">
    <div class="d-flex align-items-center justify-content-between mb-4">
        <div>
            <h1 class="mb-0"><?= Html::encode($this->title) ?></h1>
            <p class="text-muted-gm"><?= Yii::t('app', 'Full history of cash and academy budget movements, with real dates.') ?></p>
        </div>
    </div>

    <ul class="nav nav-tabs mb-4">
        <?php
        $walletTabs = [
            ''                                  => Yii::t('app', 'All'),
            TeamTransaction::WALLET_BUDGET      => Yii::t('app', 'Cash balance'),
            TeamTransaction::WALLET_ACADEMY     => Yii::t('app', 'Academy budget'),
        ];
        foreach ($walletTabs as $wId => $wLabel):
            $isActive = $wallet === $wId;
            $route = $wId === '' ? ['/economy/movements'] : ['/economy/movements', 'wallet' => $wId];
        ?>
            <li class="nav-item"><?= Html::a(Html::encode($wLabel), $route, ['class' => 'nav-link' . ($isActive ? ' active' : '')]) ?></li>
        <?php endforeach; ?>
    </ul>

    <div class="gm-card">
        <?php if (empty($transactions)): ?>
            <div class="text-muted-gm"><?= Yii::t('app', 'No movements recorded yet.') ?></div>
        <?php else: ?>
            <div class="table-responsive">
<?php /* SIP-0236: transparent house table (was table-dark grey) so the card background shows through. */ ?>
                <table class="table-gm table-hover align-middle w-100 mb-0">
                    <thead>
                    <tr>
                        <th><?= Yii::t('app', 'Date') ?></th>
                        <th><?= Yii::t('app', 'Wallet') ?></th>
                        <th><?= Yii::t('app', 'Category') ?></th>
                        <th><?= Yii::t('app', 'Description') ?></th>
                        <th class="text-end"><?= Yii::t('app', 'Amount') ?></th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($transactions as $tx): /** @var TeamTransaction $tx */ ?>
                        <?php $meta = TeamTransaction::meta((string) $tx->category); ?>
                        <tr>
                            <td class="text-muted-gm text-nowrap"><?= date('d/m/Y H:i', (int) $tx->created_at) ?></td>
                            <td>
                                <?= $tx->wallet === TeamTransaction::WALLET_ACADEMY
                                    ? Yii::t('app', 'Academy budget')
                                    : Yii::t('app', 'Cash balance') ?>
                            </td>
                            <td><?= $meta['icon'] ?> <?= Yii::t('app', $meta['label']) ?></td>
                            <td class="text-muted-gm"><?= Html::encode((string) $tx->description) ?></td>
                            <td class="text-end fw-bold <?= (int) $tx->amount >= 0 ? 'text-success' : 'text-danger' ?>">
                                <?= Html::encode(TeamTransaction::formatAmount((int) $tx->amount)) ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <?php
    $pagination = $dataProvider->pagination;
    $pageCount  = $pagination->pageCount;
    $currentPage = $pagination->page; // 0-based
    if ($pageCount > 1):
        $walletParam = $wallet !== '' ? ['wallet' => $wallet] : [];
    ?>
    <nav class="mt-3 d-flex align-items-center justify-content-between" style="font-size:.82rem" aria-label="<?= Html::encode(Yii::t('app', 'Movements pages')) ?>">
        <div class="text-muted-gm small">
            <?= Yii::t('app', 'Page') ?> <?= $currentPage + 1 ?> / <?= $pageCount ?>
        </div>
        <ul class="pagination mb-0" style="gap:4px">
            <?php
            $btnStyle  = 'background:rgba(255,255,255,.06);border:1px solid rgba(255,255,255,.1);color:rgba(255,255,255,.7);border-radius:6px;padding:4px 10px';
            $actStyle  = 'background:var(--gold);border:1px solid var(--gold);color:#000;font-weight:700;border-radius:6px;padding:4px 10px';
            $dotStyle  = 'background:transparent;border:none;color:rgba(255,255,255,.3);padding:4px 6px';
            $pageRoute = static fn(int $p) => array_merge(['/economy/movements', 'page' => $p], $walletParam);
            $window = 2;
            $first  = max(0, $currentPage - $window);
            $last   = min($pageCount - 1, $currentPage + $window);
            $prevDisabled = $currentPage === 0;
            $nextDisabled = $currentPage >= $pageCount - 1;
            ?>
            <?php /* Issue #83: named arrows; a disabled arrow is not a link. */ ?>
            <li class="page-item<?= $prevDisabled ? ' disabled' : '' ?>">
                <?= $prevDisabled
                    ? Html::tag('span', '‹', ['class' => 'page-link', 'style' => $btnStyle, 'aria-hidden' => 'true'])
                    : Html::a('‹', $pageRoute($currentPage - 1), ['class' => 'page-link', 'style' => $btnStyle, 'aria-label' => Yii::t('app', 'Previous page')]) ?>
            </li>
            <?php if ($first > 0): ?>
                <li class="page-item"><?= Html::a('1', $pageRoute(0), ['class' => 'page-link', 'style' => $btnStyle]) ?></li>
                <?php if ($first > 1): ?><li class="page-item disabled"><span class="page-link" style="<?= $dotStyle ?>">…</span></li><?php endif; ?>
            <?php endif; ?>
            <?php for ($p = $first; $p <= $last; $p++): $isActive = $p === $currentPage; ?>
                <li class="page-item<?= $isActive ? ' active' : '' ?>">
                    <?= $isActive
                        ? Html::tag('span', (string) ($p + 1), ['class' => 'page-link', 'style' => $actStyle, 'aria-current' => 'page'])
                        : Html::a((string) ($p + 1), $pageRoute($p), ['class' => 'page-link', 'style' => $btnStyle]) ?>
                </li>
            <?php endfor; ?>
            <?php if ($last < $pageCount - 1): ?>
                <?php if ($last < $pageCount - 2): ?><li class="page-item disabled"><span class="page-link" style="<?= $dotStyle ?>">…</span></li><?php endif; ?>
                <li class="page-item"><?= Html::a((string)$pageCount, $pageRoute($pageCount - 1), ['class' => 'page-link', 'style' => $btnStyle]) ?></li>
            <?php endif; ?>
            <li class="page-item<?= $nextDisabled ? ' disabled' : '' ?>">
                <?= $nextDisabled
                    ? Html::tag('span', '›', ['class' => 'page-link', 'style' => $btnStyle, 'aria-hidden' => 'true'])
                    : Html::a('›', $pageRoute($currentPage + 1), ['class' => 'page-link', 'style' => $btnStyle, 'aria-label' => Yii::t('app', 'Next page')]) ?>
            </li>
        </ul>
    </nav>
    <?php endif; ?>
</div>
