<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var \app\models\NewsItem $item */

use yii\helpers\Html;

$digest = $item->digestPayload();
?>
<?php if ($digest !== null): ?>
<div style="font-size:.75rem;color:var(--text-secondary);margin-bottom:.2rem">
    <div class="d-flex flex-wrap gap-3 mb-1">
        <span><?= Yii::t('app', 'Avg form') ?>: <span class="text-white fw-bold"><?= (int) $digest['squad']['avgForm'] ?>%</span></span>
        <span><?= Yii::t('app', 'Avg freshness') ?>: <span class="text-white fw-bold"><?= (int) $digest['squad']['avgFreshness'] ?>%</span></span>
        <span>🏥 <?= Yii::t('app', 'Injured') ?>: <span class="text-white fw-bold"><?= (int) $digest['squad']['injured'] ?></span></span>
        <span>🟥 <?= Yii::t('app', 'Suspended') ?>: <span class="text-white fw-bold"><?= (int) $digest['squad']['suspended'] ?></span></span>
    </div>
    <div class="d-flex flex-wrap gap-3 mb-1">
        <span><?= Yii::t('app', 'Budget') ?>: <span class="text-gold fw-bold">€<?= number_format((int) $digest['finance']['budget'], 0, ',', '.') ?></span></span>
        <span><?= Yii::t('app', 'Wages/week') ?>: <span class="text-white fw-bold">€<?= number_format((int) $digest['finance']['weeklyWages'], 0, ',', '.') ?></span></span>
        <span><?= Yii::t('app', 'Sponsor/week') ?>: <span class="text-white fw-bold">€<?= number_format((int) $digest['finance']['weeklySponsors'], 0, ',', '.') ?></span></span>
        <?php $tb = (int) $digest['finance']['transferBalance']; ?>
        <span><?= Yii::t('app', 'Transfer balance (season)') ?>: <span class="fw-bold <?= $tb >= 0 ? 'text-success' : 'text-danger' ?>"><?= $tb >= 0 ? '+' : '' ?>€<?= number_format($tb, 0, ',', '.') ?></span></span>
    </div>
    <?php if (!empty($digest['improvers']) || !empty($digest['decliners'])): ?>
    <div class="d-flex flex-wrap gap-3 mb-1">
        <?php if (!empty($digest['improvers'])): ?>
        <span>📈 <?= Yii::t('app', 'Top growth (24h)') ?>:
            <?php foreach ($digest['improvers'] as $mi => $r): ?>
                <span class="text-success fw-bold"><?= Html::encode((string) $r['name']) ?> +<?= (int) $r['delta'] ?></span><?= $mi < count($digest['improvers']) - 1 ? ',' : '' ?>
            <?php endforeach; ?>
        </span>
        <?php endif; ?>
        <?php if (!empty($digest['decliners'])): ?>
        <span>📉 <?= Yii::t('app', 'Top decline (24h)') ?>:
            <?php foreach ($digest['decliners'] as $di => $r): ?>
                <span class="text-danger fw-bold"><?= Html::encode((string) $r['name']) ?> <?= (int) $r['delta'] ?></span><?= $di < count($digest['decliners']) - 1 ? ',' : '' ?>
            <?php endforeach; ?>
        </span>
        <?php endif; ?>
    </div>
    <?php endif; ?>
    <?php if ((int) $digest['market']['expiringBids'] > 0 || (int) $digest['market']['incomingBids'] > 0): ?>
    <div class="d-flex flex-wrap gap-3 mb-1">
        <span>🛒 <?= Yii::t('app', 'Market') ?>:</span>
        <?php if ((int) $digest['market']['expiringBids'] > 0): ?>
        <span>⏳ <?= Yii::t('app', '{n} bid(s) expiring within 24h.', ['n' => (int) $digest['market']['expiringBids']]) ?></span>
        <?php endif; ?>
        <?php if ((int) $digest['market']['incomingBids'] > 0): ?>
        <span>💬 <?= Yii::t('app', '{n} incoming transfer offer(s) to review.', ['n' => (int) $digest['market']['incomingBids']]) ?></span>
        <?php endif; ?>
    </div>
    <?php endif; ?>
    <?php if (!empty($digest['nextFixture'])): ?>
    <div>
        ⏰ <?= Yii::t('app', 'Next match') ?>:
        <span class="text-white"><?= Html::encode((string) $digest['nextFixture']['home']) ?> vs <?= Html::encode((string) $digest['nextFixture']['away']) ?></span>
        — <?= date('d/m H:i', (int) $digest['nextFixture']['matchDate']) ?>
    </div>
    <?php endif; ?>
</div>
<?php elseif ($item->body): ?>
<div style="font-size:.78rem;color:var(--text-secondary);margin-bottom:.2rem">
    <?= Html::encode($item->body) ?>
</div>
<?php endif; ?>
