<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var array<int, array{user: app\models\User, lastMessage: app\models\ManagerMessage|null, unread: int}> $conversations */

use yii\helpers\Html;
use yii\helpers\Url;

$this->title = Yii::t('app', 'Messages');
?>

<div class="messages-inbox">
    <div class="d-flex align-items-center justify-content-between mb-4">
        <h1 class="h3 fw-black mb-0"><i class="bi bi-envelope text-gold me-2"></i><?= Yii::t('app', 'Messages') ?></h1>
        <ul class="nav nav-pills">
            <li class="nav-item"><span class="nav-link active bg-gold text-dark"><?= Yii::t('app', 'Inbox') ?></span></li>
            <li class="nav-item"><?= Html::a(Yii::t('app', 'Sent'), ['/message/sent'], ['class' => 'nav-link text-muted-gm']) ?></li>
        </ul>
    </div>

    <div class="gm-card p-0" style="overflow:hidden">
        <?php if (empty($conversations)): ?>
            <p class="text-muted-gm text-center py-4 mb-0"><?= Yii::t('app', 'No messages yet.') ?></p>
        <?php else: ?>
            <?php foreach ($conversations as $conv): ?>
                <?php $last = $conv['lastMessage']; ?>
                <a href="<?= Html::encode(Url::to(['/message/thread', 'userId' => $conv['user']->id])) ?>"
                   class="d-flex align-items-center justify-content-between px-3 py-3 text-decoration-none"
                   style="border-bottom:1px solid var(--border);color:inherit">
                    <div style="min-width:0">
                        <div class="fw-bold text-white">
                            <?= Html::encode($conv['user']->username) ?>
                            <?php if ($conv['unread'] > 0): ?>
                                <span class="badge ms-1" style="background:#b91c1c"><?= $conv['unread'] ?></span>
                            <?php endif; ?>
                        </div>
                        <?php if ($last): ?>
                            <div class="text-muted-gm text-truncate" style="max-width:32rem;font-size:.8rem">
                                <?= Html::encode($last->subject ?: mb_substr($last->body, 0, 80)) ?>
                            </div>
                        <?php endif; ?>
                    </div>
                    <?php if ($last): ?>
                        <div class="text-muted-gm flex-shrink-0 ms-3" style="font-size:.72rem"><?= date('d/m/Y H:i', $last->created_at) ?></div>
                    <?php endif; ?>
                </a>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</div>
