<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\ManagerMessage[] $messages */

use yii\helpers\Html;

$this->title = Yii::t('app', 'Messages');
?>

<div class="messages-sent">
    <div class="d-flex align-items-center justify-content-between mb-4">
        <h1 class="h3 fw-black mb-0"><i class="bi bi-envelope text-gold me-2"></i><?= Yii::t('app', 'Messages') ?></h1>
        <ul class="nav nav-pills">
            <li class="nav-item"><?= Html::a(Yii::t('app', 'Inbox'), ['/message/inbox'], ['class' => 'nav-link text-muted-gm']) ?></li>
            <li class="nav-item"><span class="nav-link active bg-gold text-dark"><?= Yii::t('app', 'Sent') ?></span></li>
        </ul>
    </div>

    <div class="gm-card p-0" style="overflow:hidden">
        <table class="table-gm w-100 mb-0">
            <thead>
                <tr>
                    <th><?= Yii::t('app', 'To') ?></th>
                    <th><?= Yii::t('app', 'Subject') ?></th>
                    <th><?= Yii::t('app', 'Date') ?></th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($messages)): ?>
                <tr>
                    <td colspan="3" class="text-center text-muted-gm py-4"><?= Yii::t('app', 'No messages sent yet.') ?></td>
                </tr>
                <?php endif; ?>
                <?php foreach ($messages as $msg): ?>
                <tr>
                    <td class="fw-semibold text-white">
                        <?= Html::a(Html::encode($msg->toUser->username ?? '—'), ['/message/thread', 'userId' => $msg->to_user_id], ['style' => 'color:inherit']) ?>
                    </td>
                    <td class="text-muted-gm text-truncate" style="max-width:24rem">
                        <?= Html::encode($msg->subject ?: mb_substr($msg->body, 0, 80)) ?>
                    </td>
                    <td class="text-muted-gm small"><?= date('d/m/Y H:i', $msg->created_at) ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
