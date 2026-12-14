<?php

/** @var yii\web\View $this */
/** @var app\models\ManagerMessage[] $messages */

use yii\helpers\Html;
use yii\helpers\Url;

$this->title = 'Reported messages';
?>

<div class="py-4">

    <div class="d-flex align-items-center justify-content-between mb-4">
        <h1 class="h3 fw-black mb-0">
            <i class="bi bi-envelope-exclamation text-gold me-2"></i><?= Yii::t('app', 'Reported messages') ?>
        </h1>
        <?= Html::a('<i class="bi bi-arrow-left"></i> Admin', ['/admin/index'], ['class' => 'btn btn-outline-gold btn-sm', 'encode' => false]) ?>
    </div>

    <div class="gm-card p-0" style="overflow:hidden">
        <table class="table-gm w-100 mb-0">
            <thead>
                <tr>
                    <th><?= Yii::t('app', 'From') ?></th>
                    <th><?= Yii::t('app', 'To') ?></th>
                    <th><?= Yii::t('app', 'Subject') ?></th>
                    <th class="text-center"><?= Yii::t('app', 'Reports') ?></th>
                    <th><?= Yii::t('app', 'Date') ?></th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($messages)): ?>
                <tr>
                    <td colspan="6" class="text-center text-muted-gm py-4"><?= Yii::t('app', 'No reported messages.') ?></td>
                </tr>
                <?php endif; ?>
                <?php foreach ($messages as $msg): ?>
                <tr>
                    <td class="fw-semibold text-white"><?= Html::encode($msg->fromUser->username ?? '—') ?></td>
                    <td class="text-muted-gm"><?= Html::encode($msg->toUser->username ?? '—') ?></td>
                    <td class="text-muted-gm text-truncate" style="max-width:24rem">
                        <?= Html::encode($msg->subject ?: mb_substr($msg->body, 0, 80)) ?>
                    </td>
                    <td class="text-center text-danger fw-bold"><?= (int) $msg->report_count ?></td>
                    <td class="text-muted-gm small"><?= date('d/m/Y H:i', $msg->created_at) ?></td>
                    <td class="text-end pe-4">
                        <button type="button"
                                class="btn btn-outline-danger btn-sm"
                                data-bs-toggle="modal"
                                data-bs-target="#confirmDeleteMessage"
                                data-message-id="<?= (int) $msg->id ?>">
                            <i class="bi bi-trash3"></i>
                        </button>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

</div>

<!-- Delete confirmation modal -->
<div class="modal fade" id="confirmDeleteMessage" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content" style="background:var(--bg-dark);border:1px solid var(--border)">
            <div class="modal-header" style="border-color:var(--border)">
                <h5 class="modal-title text-white"><i class="bi bi-trash3 text-danger me-2"></i><?= Yii::t('app', 'Delete message') ?></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" style="color:var(--text-secondary)">
                <p class="mb-0"><?= Yii::t('app', 'This message will be permanently deleted.') ?></p>
            </div>
            <div class="modal-footer" style="border-color:var(--border)">
                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal"><?= Yii::t('app', 'Cancel') ?></button>
                <form id="delete-message-form" method="post" action="<?= Url::to(['/admin/delete-message']) ?>" style="display:inline">
                    <input type="hidden" name="<?= Yii::$app->request->csrfParam ?>" value="<?= Yii::$app->request->getCsrfToken() ?>">
                    <input type="hidden" name="id" id="delete-message-id" value="">
                    <button type="submit" class="btn btn-danger btn-sm">
                        <i class="bi bi-trash3"></i> <?= Yii::t('app', 'Delete') ?>
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>

<script>
document.getElementById('confirmDeleteMessage').addEventListener('show.bs.modal', function (e) {
    const btn = e.relatedTarget;
    document.getElementById('delete-message-id').value = btn.dataset.messageId;
});
</script>
