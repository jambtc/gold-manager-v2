<?php

declare(strict_types=1);

use app\models\ModerationEvent;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var ModerationEvent[] $pending */
/** @var ModerationEvent[] $recent */

$this->title = Yii::t('app', 'Moderation queue');

$fmt = static fn(?int $ts): string => $ts ? date('d/m H:i', $ts) : '—';

$badge = static function (string $status): string {
    [$cls, $label] = match ($status) {
        ModerationEvent::STATUS_CONFIRMED => ['bad', Yii::t('app', 'Violation confirmed')],
        ModerationEvent::STATUS_DISMISSED => ['off', Yii::t('app', 'False positive')],
        default                           => ['warn', Yii::t('app', 'Pending')],
    };
    return '<span class="ad-st ' . $cls . '">' . Html::encode($label) . '</span>';
};
?>
<div class="ad-head">
    <div>
        <h1><i class="bi bi-shield-exclamation" aria-hidden="true"></i><?= Html::encode(Yii::t('app', 'Moderation queue')) ?></h1>
        <p><?= Html::encode(Yii::t('app', 'Content attempts blocked by the filter, grouped and awaiting review.')) ?></p>
    </div>
</div>

<h2 class="ad-sec-title" style="margin-top:0"><?= Html::encode(Yii::t('app', 'Pending')) ?> <span class="ad-st <?= $pending ? 'warn' : 'off' ?>"><?= count($pending) ?></span></h2>
<?php if (empty($pending)): ?>
    <div class="ad-card ad-empty"><i class="bi bi-check-circle" style="color:#6ee7b7" aria-hidden="true"></i> <?= Html::encode(Yii::t('app', 'Nothing to review.')) ?></div>
<?php else: ?>
<div class="ad-tbl-wrap">
    <table class="ad-tbl">
        <thead>
            <tr>
                <th><?= Html::encode(Yii::t('app', 'When')) ?></th>
                <th><?= Html::encode(Yii::t('app', 'User')) ?></th>
                <th><?= Html::encode(Yii::t('app', 'Field')) ?></th>
                <th><?= Html::encode(Yii::t('app', 'Reason')) ?></th>
                <th><?= Html::encode(Yii::t('app', 'Attempted')) ?></th>
                <th class="c" title="<?= Html::encode(Yii::t('app', 'Repeated attempts')) ?>"><?= Html::encode(Yii::t('app', 'Times')) ?></th>
                <th class="r"><?= Html::encode(Yii::t('app', 'Decision')) ?></th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($pending as $ev): ?>
            <tr>
                <td class="muted"><?= $fmt((int) $ev->updated_at) ?></td>
                <td>
                    <?php if ($ev->user): ?>
                        <span class="strong"><?= Html::encode((string) $ev->user->username) ?></span> <span class="ad-hint">#<?= (int) $ev->user_id ?></span>
                    <?php else: ?>
                        <span class="muted">—</span>
                    <?php endif; ?>
                    <?php if ($ev->team): ?>
                        <div class="ad-hint"><?= Html::encode((string) $ev->team->name) ?></div>
                    <?php endif; ?>
                </td>
                <td><code><?= Html::encode((string) $ev->field) ?></code></td>
                <td>
                    <?= Html::encode((string) $ev->reason) ?>
                    <?php if ($ev->matched_term): ?>
                        <div style="color:#fca5a5;font-size:.78rem">“<?= Html::encode((string) $ev->matched_term) ?>”</div>
                    <?php endif; ?>
                </td>
                <td style="max-width:22rem;word-break:break-word"><?= Html::encode(mb_strimwidth((string) $ev->attempted_value, 0, 120, '…')) ?></td>
                <td class="c"<?= (int) $ev->occurrences > 1 ? ' style="color:#f87171;font-weight:800"' : '' ?>><?= (int) $ev->occurrences ?></td>
                <td class="acts">
                    <?php // SIP-0307 lot 13: the two normal decisions stay in view; sanctions sit apart and ask first. ?>
                    <?= Html::beginForm(['/admin/moderation-resolve'], 'post') ?>
                        <?= Html::hiddenInput('id', (int) $ev->id) ?>
                        <button type="submit" name="op" value="dismiss" class="ad-btn-mini" title="<?= Html::encode(Yii::t('app', 'False positive')) ?>"><?= Html::encode(Yii::t('app', 'Dismiss report')) ?></button>
                        <button type="submit" name="op" value="confirm" class="ad-btn-mini gold" title="<?= Html::encode(Yii::t('app', 'Mark as a real violation')) ?>"><?= Html::encode(Yii::t('app', 'Confirm violation')) ?></button>
                        <?php if (($ev->field !== 'chat' && $ev->team_id) || $ev->user_id): ?>
                        <span class="ad-sanct">
                            <?php if ($ev->field !== 'chat' && $ev->team_id): ?>
                            <button type="submit" name="op" value="force_rename" class="ad-btn-mini danger" data-gm-confirm="<?= Html::encode(Yii::t('app', 'Reset this name to a neutral placeholder?')) ?>"><?= Html::encode(Yii::t('app', 'Force rename')) ?></button>
                            <?php endif; ?>
                            <?php if ($ev->user_id): ?>
                            <button type="submit" name="op" value="ban" class="ad-btn-mini danger" data-gm-confirm="<?= Html::encode(Yii::t('app', 'Suspend this user? They will not be able to log in.')) ?>"><?= Html::encode(Yii::t('app', 'Ban')) ?></button>
                            <?php endif; ?>
                        </span>
                        <?php endif; ?>
                    <?= Html::endForm() ?>
                </td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>

<?php if (!empty($recent)): ?>
<h2 class="ad-sec-title"><?= Html::encode(Yii::t('app', 'Recently resolved')) ?></h2>
<div class="ad-tbl-wrap">
    <table class="ad-tbl">
        <thead>
            <tr>
                <th><?= Html::encode(Yii::t('app', 'When')) ?></th>
                <th><?= Html::encode(Yii::t('app', 'User')) ?></th>
                <th><?= Html::encode(Yii::t('app', 'Field')) ?></th>
                <th><?= Html::encode(Yii::t('app', 'Attempted')) ?></th>
                <th class="r"><?= Html::encode(Yii::t('app', 'Outcome')) ?></th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($recent as $ev): ?>
            <tr>
                <td class="muted"><?= $fmt((int) $ev->resolved_at) ?></td>
                <td><?= $ev->user ? Html::encode((string) $ev->user->username) : '—' ?></td>
                <td><code><?= Html::encode((string) $ev->field) ?></code></td>
                <td class="muted"><?= Html::encode(mb_strimwidth((string) $ev->attempted_value, 0, 80, '…')) ?></td>
                <td class="r"><?= $badge((string) $ev->status) ?></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>
