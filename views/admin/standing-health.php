<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var array<int,array<string,mixed>> $rows */
/** @var bool $recoveryEnabled */
/** @var array<int,string> $missing */
/** @var array<int,array<string,mixed>> $alerts */

use yii\helpers\Html;
use yii\helpers\Url;

$this->title = Yii::t('app', 'Standings health');

// SIP-0307 lot 13: what needs an intervention goes to the top; drifting leagues lead the table
// and the reason is a readable detail line instead of a closed element.
$drifting = array_values(array_filter($rows, static fn (array $r): bool => !$r['healthy']));
usort($rows, static fn (array $a, array $b): int => (int) $a['healthy'] <=> (int) $b['healthy']);
$needsWork = $drifting !== [] || $alerts !== [] || $missing !== [];
?>
<div class="ad-head">
    <div>
        <h1><i class="bi bi-table" aria-hidden="true"></i><?= Html::encode(Yii::t('app', 'Standings health')) ?></h1>
        <p><?= Html::encode(Yii::t('app', 'Current standings compared with completed fixtures from each current season.')) ?></p>
    </div>
</div>

<?php if ($needsWork): ?>
<section class="ad-attn red" aria-labelledby="ad-sh-attn">
    <h2 id="ad-sh-attn"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> <?= Html::encode(Yii::t('app', 'To fix')) ?></h2>
    <ul class="ad-attn-list">
        <?php foreach ($drifting as $row): $competition = $row['competition']; ?>
        <li>
            <span class="n red">1</span>
            <span class="t"><?= Html::encode(Yii::t('app', 'Drifting standing: {league}', ['league' => $competition->country_code . ' · ' . $competition->name])) ?>
                <small><?= Html::encode($row['repairable'] ? Yii::t('app', 'Can be rebuilt from completed fixtures') : Yii::t('app', 'Cannot be rebuilt automatically')) ?></small></span>
            <a class="ad-btn-mini gold" href="#sh-<?= (int) $competition->id ?>"><?= Html::encode(Yii::t('app', 'Go')) ?></a>
        </li>
        <?php endforeach; ?>
        <?php if ($alerts !== []): ?>
        <li>
            <span class="n amber"><?= count($alerts) ?></span>
            <span class="t"><?= Html::encode(Yii::t('app', 'Squads to review: {n}', ['n' => count($alerts)])) ?>
                <?php foreach ($alerts as $alert): ?>
                <small>
                    <?= Html::a(Html::encode('#' . $alert['id'] . ' ' . $alert['name']), ['/admin/team-roster', 'id' => (int) $alert['id']], ['style' => 'color:' . ($alert['critical'] ? '#fca5a5' : 'var(--gold)')]) ?>:
                    <?= Html::encode(Yii::t('app', 'Squad: {n} (minimum {min}), available: {a}, goalkeepers available: {g}', [
                        'n' => $alert['total'], 'min' => $alert['minimum'], 'a' => $alert['available'], 'g' => $alert['keepers'],
                    ])) ?>
                </small>
                <?php endforeach; ?>
            </span>
        </li>
        <?php endif; ?>
        <?php foreach ($missing as $id => $name): ?>
        <li>
            <span class="n amber">1</span>
            <span class="t"><?= Html::encode(Yii::t('app', 'No league: {team}', ['team' => "#$id $name"])) ?></span>
        </li>
        <?php endforeach; ?>
    </ul>
</section>
<?php else: ?>
<section class="ad-attn calm">
    <p class="ad-attn-ok"><i class="bi bi-check-circle" aria-hidden="true"></i> <?= Html::encode(Yii::t('app', 'Every standing matches its completed fixtures.')) ?></p>
</section>
<?php endif; ?>

<div class="ad-tbl-wrap">
    <table class="ad-tbl">
        <thead><tr>
            <th><?= Html::encode(Yii::t('app', 'Competition')) ?></th>
            <th class="c"><?= Html::encode(Yii::t('app', 'Season')) ?></th>
            <th class="c"><?= Html::encode(Yii::t('app', 'Completed matches')) ?></th>
            <th class="c"><?= Html::encode(Yii::t('app', 'Standing rows played')) ?></th>
            <th class="c"><?= Html::encode(Yii::t('app', 'Expected')) ?></th>
            <th class="c"><?= Html::encode(Yii::t('app', 'Teams')) ?></th>
            <th class="c"><?= Html::encode(Yii::t('app', 'Calendar')) ?></th>
            <th><?= Html::encode(Yii::t('app', 'Status')) ?></th>
            <th><span class="visually-hidden"><?= Html::encode(Yii::t('app', 'Actions')) ?></span></th>
        </tr></thead>
        <tbody>
        <?php foreach ($rows as $row): ?>
            <?php $competition = $row['competition']; $off = $row['standing_played'] !== $row['expected_played']; ?>
            <tr id="sh-<?= (int) $competition->id ?>"<?= $row['healthy'] ? '' : ' class="flag"' ?>>
                <td class="strong"><?= Html::encode($competition->country_code . ' · ' . $competition->name) ?></td>
                <td class="c"><?= (int) $competition->season ?></td>
                <td class="c"><?= (int) $row['finished'] ?></td>
                <td class="c"<?= $off ? ' style="color:#fca5a5;font-weight:800"' : '' ?>><?= (int) $row['standing_played'] ?></td>
                <td class="c"><?= (int) $row['expected_played'] ?></td>
                <td class="c"><?= (int) $row['standing_teams'] ?> / <?= (int) $row['expected_teams'] ?></td>
                <td class="c"><?= (int) $row['calendar_teams'] ?> / <?= (int) $row['expected_teams'] ?></td>
                <td><span class="ad-st <?= $row['healthy'] ? 'ok' : 'bad' ?>"><?= Html::encode($row['healthy'] ? 'OK' : Yii::t('app', 'Drift')) ?></span></td>
                <td class="acts">
                    <?php if ($row['repairable'] && $recoveryEnabled): ?>
                        <?= Html::beginForm(['/admin/rebuild-standing'], 'post') ?>
                        <?= Html::hiddenInput('competition_id', (int) $competition->id) ?>
                        <?= Html::submitButton('<i class="bi bi-arrow-repeat" aria-hidden="true"></i> ' . Html::encode(Yii::t('app', 'Rebuild')), [
                            'class' => 'ad-btn-mini danger',
                            'data-gm-confirm' => Yii::t('app', 'Rebuild this current-season standing from completed fixtures?'),
                        ]) ?>
                        <?= Html::endForm() ?>
                    <?php endif; ?>
                </td>
            </tr>
            <?php if ($row['issues']): ?>
                <tr class="flag detail"><td colspan="9">
                    <i class="bi bi-info-circle" aria-hidden="true"></i>
                    <?= Html::encode(implode(' · ', array_map('strval', $row['issues']))) ?>
                </td></tr>
            <?php endif; ?>
            <?php if ($row['missing_youth']): ?>
                <tr class="warnrow">
                    <td class="strong"><?= Html::encode($competition->country_code . ' · ' . $competition->name . ' - ' . Yii::t('app', 'Primavera')) ?></td>
                    <td class="c"><?= (int) $competition->season ?></td>
                    <td class="c">-</td><td class="c">-</td><td class="c">-</td>
                    <td class="c">0 / 16</td>
                    <td class="c">0 / 16</td>
                    <td colspan="2"><span class="ad-st warn"><?= Html::encode(Yii::t('app', 'Missing league')) ?></span></td>
                </tr>
            <?php endif; ?>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
