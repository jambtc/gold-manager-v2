<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Player[] $players */
/** @var yii\data\Pagination $pagination */
/** @var array{q:string,position:string,youth:string} $filters */

use app\components\FormatHelper;
use app\components\UiIconHelper;
use yii\helpers\Html;
use yii\helpers\Url;
use yii\widgets\LinkPager;

$this->title = Yii::t('app', 'Players');
$positions = ['' => Yii::t('app', 'All roles'), 'GK' => 'GK', 'DF' => 'DF', 'MF' => 'MF', 'WG' => 'WG', 'FW' => 'FW'];
$rosters = ['' => Yii::t('app', 'All rosters'), '0' => Yii::t('app', 'First team'), '1' => Yii::t('app', 'Youth')];
$fmtPct = static fn(int $v): string => Html::tag('span', $v . '%', [
    'style' => 'color:' . ($v >= 80 ? 'var(--accent-green)' : ($v >= 55 ? 'var(--gold)' : 'var(--accent-red)')),
]);
$back = Url::to(['/player/index', 'q' => $filters['q'], 'position' => $filters['position'], 'youth' => $filters['youth']]);
?>
<div class="ad-head">
    <div>
        <h1><i class="bi bi-person-badge" aria-hidden="true"></i><?= Html::encode(Yii::t('app', 'Players')) ?></h1>
        <p><?= Html::encode(Yii::t('app', '{count} players found', ['count' => FormatHelper::int((int) $pagination->totalCount)])) ?></p>
    </div>
</div>

<?= Html::beginForm(['/player/index'], 'get', ['class' => 'ad-filters']) ?>
    <label class="ad-fld grow"><?= Html::encode(Yii::t('app', 'Search')) ?>
        <?= Html::input('search', 'q', $filters['q'], ['class' => 'ad-ctl', 'placeholder' => Yii::t('app', 'Player, team or nationality')]) ?>
    </label>
    <label class="ad-fld"><?= Html::encode(Yii::t('app', 'Role')) ?>
        <?= Html::dropDownList('position', $filters['position'], $positions, ['class' => 'ad-ctl']) ?>
    </label>
    <label class="ad-fld"><?= Html::encode(Yii::t('app', 'Roster')) ?>
        <?= Html::dropDownList('youth', $filters['youth'], $rosters, ['class' => 'ad-ctl']) ?>
    </label>
    <button type="submit" class="ad-btn-gold"><i class="bi bi-search" aria-hidden="true"></i> <?= Html::encode(Yii::t('app', 'Filter')) ?></button>
    <?= Html::a(Html::encode(Yii::t('app', 'Reset')), ['/player/index'], ['class' => 'ad-btn-ghost']) ?>
<?= Html::endForm() ?>

<div class="ad-tbl-wrap">
    <table class="ad-tbl">
        <thead>
            <tr class="ad-grp">
                <th colspan="6"><?= Html::encode(Yii::t('app', 'Identity')) ?></th>
                <th colspan="3" class="phys"><?= Html::encode(Yii::t('app', 'Physical state')) ?></th>
                <th></th>
            </tr>
            <tr>
                <th><?= Html::encode(Yii::t('app', 'Pos')) ?></th>
                <th><?= Html::encode(Yii::t('app', 'Player')) ?></th>
                <th><?= Html::encode(Yii::t('app', 'Team')) ?></th>
                <th class="c"><?= Html::encode(Yii::t('app', 'Age')) ?></th>
                <th class="c"><?= Html::encode(Yii::t('app', 'Ovr')) ?></th>
                <th class="c"><?= Html::encode(Yii::t('app', 'Gen')) ?></th>
                <th class="c"><?= Html::encode(Yii::t('app', 'For%')) ?></th>
                <th class="c"><?= Html::encode(Yii::t('app', 'Fr%')) ?></th>
                <th class="c"><?= Html::encode(Yii::t('app', 'Cond.')) ?></th>
                <th><?= Html::encode(Yii::t('app', 'Roster')) ?></th>
            </tr>
        </thead>
        <tbody>
            <?php if (empty($players)): ?>
            <tr><td colspan="10" class="ad-empty"><?= Html::encode(Yii::t('app', 'No players found.')) ?></td></tr>
            <?php endif; ?>
            <?php foreach ($players as $player): $team = $player->team; ?>
            <tr>
                <td><?= UiIconHelper::renderPositionBadge((string) $player->position, true, 10, 'font-size:.72rem;padding:.12rem .36rem') ?></td>
                <td>
                    <?php // SIP-0307 lot 13: the name is the link to the player card (was a separate eye button). ?>
                    <a class="strong" style="color:#fff;white-space:nowrap" href="<?= Url::to(['/player/view', 'id' => $player->id, 'back' => $back]) ?>">
                        <?php if (!empty($player->nationality)): ?><?= UiIconHelper::flagImg((string) $player->nationality, 16) ?> <?php endif; ?><?= Html::encode((string) $player->name) ?>
                    </a>
                    <div class="ad-hint">#<?= (int) $player->id ?> · <?= Html::encode((string) $player->nationality) ?></div>
                </td>
                <td class="muted">
                    <?= $team
                        ? Html::a(Html::encode((string) $team->name), ['/club/' . (int) $team->id], ['style' => 'color:inherit'])
                        : Html::encode(Yii::t('app', 'Free agent')) ?>
                </td>
                <td class="c muted"><?= (int) $player->age ?></td>
                <td class="c" style="color:var(--gold);font-weight:800"><?= (int) $player->getNaturalOverall() ?></td>
                <td class="c muted"><?= (int) $player->general_skill ?></td>
                <td class="c"><?= $fmtPct((int) $player->form) ?></td>
                <td class="c"><?= $fmtPct((int) $player->freshness) ?></td>
                <td class="c"><?= $fmtPct((int) $player->condition) ?></td>
                <td>
                    <?php if ((int) $player->is_youth === 1): ?>
                        <span class="ad-st info"><?= Html::encode(Yii::t('app', 'Youth')) ?></span>
                    <?php else: ?>
                        <span class="ad-st ok"><?= Html::encode(Yii::t('app', 'First team')) ?></span>
                    <?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>

<div class="ad-pager">
    <?= LinkPager::widget([
        'pagination' => $pagination,
        'options' => ['class' => 'pagination pagination-sm mb-0'],
        'linkOptions' => ['class' => 'page-link'],
        'pageCssClass' => 'page-item',
        'activePageCssClass' => 'active',
        'disabledPageCssClass' => 'disabled',
    ]) ?>
</div>
