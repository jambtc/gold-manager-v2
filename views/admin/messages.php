<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\ManagerMessage[] $messages */

use yii\helpers\Html;

$this->title = Yii::t('app', 'Reported messages');
?>
<div class="ad-head">
    <div>
        <h1><i class="bi bi-envelope-exclamation" aria-hidden="true"></i><?= Html::encode(Yii::t('app', 'Reported messages')) ?></h1>
        <p><?= Html::encode(Yii::t('app', 'Private messages reported by at least one manager.')) ?></p>
    </div>
</div>

<div class="ad-tbl-wrap">
    <table class="ad-tbl">
        <thead>
            <tr>
                <th><?= Html::encode(Yii::t('app', 'From')) ?></th>
                <th><?= Html::encode(Yii::t('app', 'To')) ?></th>
                <th><?= Html::encode(Yii::t('app', 'Subject')) ?></th>
                <th class="c"><?= Html::encode(Yii::t('app', 'Reports')) ?></th>
                <th><?= Html::encode(Yii::t('app', 'Date')) ?></th>
                <th><span class="visually-hidden"><?= Html::encode(Yii::t('app', 'Actions')) ?></span></th>
            </tr>
        </thead>
        <tbody>
            <?php if (empty($messages)): ?>
            <tr><td colspan="6" class="ad-empty"><?= Html::encode(Yii::t('app', 'No reported messages.')) ?></td></tr>
            <?php endif; ?>
            <?php foreach ($messages as $msg): ?>
            <tr>
                <td class="strong"><?= Html::encode($msg->fromUser->username ?? '—') ?></td>
                <td class="muted"><?= Html::encode($msg->toUser->username ?? '—') ?></td>
                <td>
                    <?php // SIP-0307 lot 13: the full text can be read before deciding. ?>
                    <details>
                        <summary style="cursor:pointer"><?= Html::encode($msg->subject ?: mb_strimwidth((string) $msg->body, 0, 60, '…')) ?></summary>
                        <p class="ad-hint" style="margin:.4rem 0 0;max-width:60ch;white-space:pre-wrap;word-break:break-word"><?= Html::encode((string) $msg->body) ?></p>
                    </details>
                </td>
                <td class="c" style="color:#f87171;font-weight:800"><?= (int) $msg->report_count ?></td>
                <td class="muted"><?= date('d/m/Y H:i', (int) $msg->created_at) ?></td>
                <td class="acts">
                    <?= Html::beginForm(['/admin/delete-message'], 'post') ?>
                    <?= Html::hiddenInput('id', (int) $msg->id) ?>
                    <?= Html::submitButton('<i class="bi bi-trash3" aria-hidden="true"></i> ' . Html::encode(Yii::t('app', 'Delete')), [
                        'class' => 'ad-btn-mini danger',
                        'data-gm-confirm' => Yii::t('app', 'This message will be permanently deleted.'),
                    ]) ?>
                    <?= Html::endForm() ?>
                </td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>
