<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Team $team */
/** @var app\models\Player[] $players */
/** @var app\components\PlayerValuator $valuator */
/** @var array<int,array{goals:int,assists:int}> $seasonStatsMap */
/** @var int $season */
/** @var array<int,array<string,int>> $skillPreviousMap */
/** @var array<int,array{condition:?string,morale:?string}> $statusReasons */
/** @var bool|null $showActions SIP-0231: false hides the per-row actions menu (admin read-only reuse). */

use app\assets\TeamViewAsset;
use yii\helpers\Html;
use yii\helpers\Url;
use app\components\CharacterTraitHelper;
use app\components\FormatHelper;
use app\components\PlayerAttributeHelper;
use app\components\UiIconHelper;

$this->title = Yii::t('app', 'Squad') . ': ' . $team->name;
$this->params['breadcrumbs'][] = $this->title;
TeamViewAsset::register($this);

$showActions = $showActions ?? true;

// SIP-0307 lotto 2: group by position (same order as sortByPositionAndOvr) to render role separator rows.
$roleGroups = [
    'GK' => Yii::t('app', 'Goalkeepers'),
    'DF' => Yii::t('app', 'Defenders'),
    'MF' => Yii::t('app', 'Midfielders'),
    'WG' => Yii::t('app', 'Wingers'),
    'FW' => Yii::t('app', 'Forwards'),
];
$roleCounts = array_fill_keys(array_keys($roleGroups), 0);
foreach ($players as $_p) {
    $pos = strtoupper((string) $_p->position);
    if (isset($roleCounts[$pos])) {
        $roleCounts[$pos]++;
    }
}

?>

<div class="team-view">
    <div class="squad-head">
        <div>
            <h1 class="squad-head-name"><?= Html::encode($team->name) ?></h1>
            <?php
            $sumOvr = 0;
            foreach ($players as $_p) {
                $sumOvr += (int) $_p->getNaturalOverall();
            }
            $avgOvr = count($players) > 0 ? ($sumOvr / count($players)) : 0;
            ?>
            <p class="squad-head-sub"><?= count($players) ?> <?= Yii::t('app', 'Players') ?> • <?= Yii::t('app', 'Squad Avg OVR') ?>: <?= FormatHelper::dec($avgOvr) ?></p>
        </div>
    </div>

    <div class="role-depth">
        <?php foreach ($roleGroups as $posCode => $label): ?>
            <?php if ($roleCounts[$posCode] > 0): ?>
            <div class="role-depth-chip">
                <?= UiIconHelper::renderPositionBadge($posCode, true, 10, 'font-size:.62rem;padding:.14rem .34rem') ?>
                <span class="role-depth-n"><?= $roleCounts[$posCode] ?></span> <?= Html::encode($label) ?>
            </div>
            <?php endif; ?>
        <?php endforeach; ?>
    </div>

    <div class="gm-card p-0 overflow-hidden">
        <div class="table-responsive">
            <table class="table-gm team-table-compact w-100 mb-0">
                <?php
                // Helper: color skill value
                $sc = fn(int $v): string => $v >= 70 ? 'var(--accent-green)' : ($v >= 50 ? 'var(--gold)' : 'var(--text-secondary)');
                $fc = fn(int $v): string => $v >= 80 ? 'var(--accent-green)' : ($v >= 55 ? 'var(--gold)' : 'var(--accent-red)');
                $skillTrend = static function($player, string $attr, int $value) use ($skillPreviousMap): string {
                    $previous = $skillPreviousMap[(int) $player->id][$attr] ?? null;
                    $suffix = ($attr === 'form' || $attr === 'freshness' || $attr === 'condition_val') ? '%' : '';
                    $valueHtml = Html::tag('span', (string) $value . $suffix, ['class' => 'team-skill-value']);

                    if ($previous === null) {
                        return Html::tag('span', $valueHtml . Html::tag('span', '▲', [
                            'class' => 'team-skill-delta flat',
                            'aria-hidden' => 'true',
                        ]), ['class' => 'team-skill-trend-cell']);
                    }

                    $delta = $value - (int) $previous;
                    if ($delta === 0) {
                        return Html::tag('span', $valueHtml . Html::tag('span', '▲', [
                            'class' => 'team-skill-delta flat',
                            'aria-hidden' => 'true',
                        ]), ['class' => 'team-skill-trend-cell']);
                    }

                    $isUp = $delta > 0;
                    $deltaLabel = ($isUp ? '+' : '') . $delta;
                    $title = Yii::t('app', 'Previous day: {previous}. Delta: {delta}.', [
                        'previous' => (int) $previous,
                        'delta' => $deltaLabel,
                    ]);
                    $arrow = Html::tag('span', $isUp ? '▲' : '▼', [
                        'class' => 'team-skill-delta ' . ($isUp ? 'up' : 'down'),
                        'title' => $title,
                        'aria-label' => $title,
                    ]);

                    return Html::tag('span', $valueHtml . $arrow, ['class' => 'team-skill-trend-cell']);
                };
                // SIP-0210 #3: position, OVR desc, then form/freshness/condition (SIP-0217 §6).
                $players = PlayerAttributeHelper::sortByPositionAndOvr($players);
                $totalCols = 22 + ($showActions ? 1 : 0);
                $lastRoleSeen = null;
                ?>
                <thead>
                    <tr class="team-group-row">
                        <th class="name-cell" colspan="2"></th>
                        <th colspan="3"><?= Yii::t('app', 'Identity') ?></th>
                        <th colspan="8"><?= Yii::t('app', 'Skills') ?></th>
                        <th colspan="5"><?= Yii::t('app', 'Form &amp; status') ?></th>
                        <th colspan="4"><?= Yii::t('app', 'Season {season}', ['season' => (int) $season]) ?></th>
                        <?php if ($showActions): ?><th></th><?php endif; ?>
                    </tr>
                    <tr class="team-field-row">
                        <th class="name-cell" style="width:44px"><?= Yii::t('app', 'Pos') ?></th>
                        <th class="name-cell"><?= Yii::t('app', 'Player') ?></th>
                        <th class="text-center" style="width:32px" title="<?= Yii::t('app', 'Age') ?>"><?= Yii::t('app', 'Age') ?></th>
                        <th class="text-center" style="width:36px" title="<?= Yii::t('app', 'Role Value (Overall)') ?>"><?= Yii::t('app', 'Ovr') ?></th>
                        <th style="width:120px" title="<?= Yii::t('app', 'Player talents (separate from skills)') ?>"><?= Yii::t('app', 'Talents') ?></th>
                        <!-- Individual skills -->
                        <th class="text-center" style="width:32px;color:#ea580c" title="<?= Yii::t('app', 'Saves') ?>"><?= Yii::t('app', 'PO') ?></th>
                        <th class="text-center" style="width:32px;color:#2563eb" title="<?= Yii::t('app', 'Defence') ?>"><?= Yii::t('app', 'DF') ?></th>
                        <th class="text-center" style="width:32px;color:#16a34a" title="<?= Yii::t('app', 'Tackles') ?>"><?= Yii::t('app', 'CN') ?></th>
                        <th class="text-center" style="width:32px;color:#16a34a" title="<?= Yii::t('app', 'Passes') ?>"><?= Yii::t('app', 'PA') ?></th>
                        <th class="text-center" style="width:32px;color:#16a34a" title="<?= Yii::t('app', 'Playmaker') ?>"><?= Yii::t('app', 'RG') ?></th>
                        <th class="text-center" style="width:32px;color:var(--gold)" title="<?= Yii::t('app', 'Cross') ?>"><?= Yii::t('app', 'CR') ?></th>
                        <th class="text-center" style="width:32px;color:var(--gold)" title="<?= Yii::t('app', 'Technique') ?>"><?= Yii::t('app', 'TC') ?></th>
                        <th class="text-center" style="width:32px;color:#b91c1c" title="<?= Yii::t('app', 'Shot') ?>"><?= Yii::t('app', 'TR') ?></th>
                        <!-- Status -->
                        <th class="text-center" style="width:48px" title="<?= Yii::t('app', 'Availability') ?>">
                            <i class="bi bi-heart-pulse"></i>
                        </th>
                        <th class="text-center" style="width:44px" title="<?= Yii::t('app', 'Form') ?>"><?= Yii::t('app', 'For%') ?></th>
                        <th class="text-center" style="width:44px" title="<?= Yii::t('app', 'Freshness') ?>"><?= Yii::t('app', 'Fr%') ?></th>
                        <th class="text-center" style="width:44px" title="<?= Yii::t('app', 'Condition') ?>"><?= Yii::t('app', 'Cond.') ?></th>
                        <th class="text-center" style="width:36px" title="<?= Yii::t('app', 'Morale') ?>">😄</th>
                        <th class="text-center" style="width:42px" title="<?= Yii::t('app', 'Season goals') ?>"><?= Yii::t('app', 'Goals') ?></th>
                        <th class="text-center" style="width:42px" title="<?= Yii::t('app', 'Season assists') ?>"><?= Yii::t('app', 'Ast') ?></th>
                        <th class="text-center" style="width:42px" title="<?= Yii::t('app', 'Season yellows') ?>">🟨</th>
                        <th class="text-center" style="width:42px" title="<?= Yii::t('app', 'Season reds') ?>">🟥</th>
                        <?php if ($showActions): ?>
                        <th class="text-end actions-col" style="position:sticky;right:0;background:var(--card-bg)"></th>
                        <?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($players as $player): ?>
                        <?php
                        $ss = $seasonStatsMap[$player->id] ?? ['goals' => 0, 'assists' => 0];
                        $posCode = strtoupper((string) $player->position);
                        if ($posCode !== $lastRoleSeen && isset($roleGroups[$posCode])) {
                            $lastRoleSeen = $posCode;
                            ?>
                            <tr class="team-role-sep"><td colspan="<?= $totalCols ?>"><?= Html::encode($roleGroups[$posCode]) ?></td></tr>
                        <?php } ?>
                        <tr>
                            <td class="name-cell team-grp-identity">
                                <?= UiIconHelper::renderPositionBadge((string) $player->position, true, 10, 'font-size:.62rem;padding:.14rem .34rem') ?>
                            </td>
                            <td class="name-cell team-grp-identity">
                                <div class="fw-semibold text-white" style="font-size:.85rem;white-space:nowrap">
                                    <?php if (!empty($player->nationality)): ?><?= UiIconHelper::flagImg((string)$player->nationality, 16) ?> <?php endif; ?><?= Html::encode($player->name) ?>
                                </div>
                                <div class="text-muted-gm" style="font-size:.65rem">
                                    <span style="display:inline-flex;align-items:center;gap:.2rem"><?= UiIconHelper::renderFootIcon((string) $player->foot, 11) ?><?= $player->foot === 'LR' ? 'Amb' : $player->foot ?></span>
                                    <?php if ($player->character): ?>
                                     · <em><?= Html::encode(CharacterTraitHelper::display((string) $player->character)) ?></em>
                                    <?php endif; ?>
                                </div>
                            </td>
                            <td class="text-center text-muted-gm team-grp-identity" style="font-size:.82rem"><?= $player->age ?></td>
                            <td class="text-center team-grp-identity">
                                <span style="font-weight:800;font-size:.85rem;color:var(--gold)"><?= $player->getNaturalOverall() ?></span>
                            </td>
                            <td class="team-grp-identity">
                                <?php $talents = PlayerAttributeHelper::talents($player, 2); ?>
                                <?php if ($talents): ?>
                                    <div class="d-flex flex-wrap gap-1 align-items-center">
                                        <?php foreach ($talents as $tal): ?>
                                            <?= UiIconHelper::renderTalentIcon((string) $tal['code'], (string) $tal['label'], (int) $tal['level'], 13) ?>
                                        <?php endforeach; ?>
                                    </div>
                                <?php else: ?>
                                    <span class="text-muted-gm" style="font-size:.72rem">—</span>
                                <?php endif; ?>
                            </td>
                            <!-- Individual skill columns -->
                            <?php foreach ([
                                'skill_po' => (int) $player->skill_po,
                                'skill_df' => (int) $player->skill_df,
                                'skill_cn' => (int) $player->skill_cn,
                                'skill_pa' => (int) $player->skill_pa,
                                'skill_rg' => (int) $player->skill_rg,
                                'skill_cr' => (int) $player->skill_cr,
                                'skill_tc' => (int) $player->skill_tc,
                                'skill_tr' => (int) $player->skill_tr,
                            ] as $attr => $sv): ?>
                            <td class="text-center team-grp-skills" style="font-size:.78rem;font-weight:600;color:<?= $sc($sv) ?>"><?= $skillTrend($player, $attr, $sv) ?></td>
                            <?php endforeach; ?>
                            <?php
                            $injuryWeeks = (int) ($player->injury_weeks ?? 0);
                            $suspendedMatches = (int) ($player->suspended_matches ?? 0);
                            ?>
                            <td class="text-center team-grp-status">
                                <?php if ($injuryWeeks > 0): ?>
                                    <span class="text-danger"
                                          style="font-size:1rem"
                                          title="<?= Html::encode(Yii::t('app', 'Injured for {weeks} week(s).', ['weeks' => $injuryWeeks])) ?>">
                                        <i class="bi bi-bandaid-fill"></i>
                                    </span>
                                    <div class="text-danger" style="font-size:.58rem;font-weight:700"><?= $injuryWeeks ?><?= Yii::t('app', 'wk.') ?></div>
                                <?php elseif ($suspendedMatches > 0): ?>
                                    <span class="text-danger"
                                          title="<?= Html::encode(Yii::t('app', 'Suspended for {matches} match(es)', ['matches' => $suspendedMatches])) ?>">
                                        <i class="bi bi-slash-circle-fill"></i>
                                    </span>
                                <?php else: ?>
                                    <span class="text-success" title="<?= Html::encode(Yii::t('app', 'Available')) ?>">
                                        <i class="bi bi-check-circle-fill"></i>
                                    </span>
                                <?php endif; ?>
                            </td>
                            <!-- Forma / Freschezza / Condizione -->
                            <td class="text-center team-grp-status" style="font-size:.78rem;color:<?= $fc((int) $player->form) ?>"><?= $skillTrend($player, 'form', (int) $player->form) ?></td>
                            <td class="text-center team-grp-status" style="font-size:.78rem;color:<?= $fc((int) $player->freshness) ?>"><?= $skillTrend($player, 'freshness', (int) $player->freshness) ?></td>
                            <?php if ($injuryWeeks > 0 && (int) $player->condition === 0): ?>
                            <?php /* Issue #42: condition 0 is the engine's injury marker, not a value to read. */ ?>
                            <td class="text-center team-grp-status text-danger" style="font-size:.78rem" title="<?= Html::encode(Yii::t('app', 'Injured: condition returns to 50% once healed.')) ?>">—<span class="visually-hidden"><?= Html::encode(Yii::t('app', 'Injured: condition returns to 50% once healed.')) ?></span></td>
                            <?php elseif (($condReason = $statusReasons[(int) $player->id]['condition'] ?? null) !== null): ?>
                            <?php /* Issue #87: below the bench floor the value needs its reason. */ ?>
                            <td class="text-center text-nowrap team-grp-status" style="font-size:.78rem;color:<?= $fc((int) $player->condition) ?>" title="<?= Html::encode($condReason) ?>"><?= $skillTrend($player, 'condition_val', (int) $player->condition) ?> <i class="bi bi-info-circle team-status-reason" aria-hidden="true"></i><span class="visually-hidden"><?= Html::encode($condReason) ?></span></td>
                            <?php else: ?>
                            <td class="text-center team-grp-status" style="font-size:.78rem;color:<?= $fc((int) $player->condition) ?>"><?= $skillTrend($player, 'condition_val', (int) $player->condition) ?></td>
                            <?php endif; ?>
                            <?php
                            $m = (int) $player->morale;
                            $moraleReason = $statusReasons[(int) $player->id]['morale'] ?? null;
                            $moraleTitle = Yii::t('app', 'Morale: {value}/100', ['value' => $m]) . ($moraleReason !== null ? ' · ' . $moraleReason : '');
                            ?>
                            <td class="text-center text-nowrap team-grp-status" style="font-size:.85rem" title="<?= Html::encode($moraleTitle) ?>"><span aria-hidden="true"><?= $m > 70 ? '😄' : ($m >= 40 ? '😐' : '😠') ?></span><?php if ($moraleReason !== null): ?> <i class="bi bi-info-circle team-status-reason" aria-hidden="true"></i><?php endif; ?><span class="visually-hidden"><?= Html::encode($moraleTitle) ?></span></td>
                            <td class="text-center team-grp-season" style="font-size:.78rem;font-weight:700;color:var(--gold)"><?= (int) $ss['goals'] ?></td>
                            <td class="text-center team-grp-season" style="font-size:.78rem"><?= (int) $ss['assists'] ?></td>
                            <td class="text-center team-grp-season" style="font-size:.78rem"><?= (int) $player->yellow_cards ?></td>
                            <td class="text-center team-grp-season" style="font-size:.78rem"><?= (int) $player->red_cards ?></td>
                            <?php if ($showActions): ?>
                            <td class="text-end actions-col" style="position:sticky;right:0;background:var(--card-bg)">
                                <div class="dropdown">
                                    <button type="button" class="btn btn-link text-muted-gm p-0" data-bs-toggle="dropdown" aria-expanded="false"
                                            aria-label="<?= Html::encode(Yii::t('app', 'Actions for {name}', ['name' => $player->name])) ?>">
                                        <i class="bi bi-three-dots-vertical" aria-hidden="true"></i>
                                    </button>
                                    <ul class="dropdown-menu dropdown-menu-end dropdown-menu-dark gm-card">
                                        <li><?= Html::a('<i class="bi bi-person-lines-fill"></i> ' . Yii::t('app', 'Details'), ['player/view', 'id' => $player->id, 'back' => Url::current()], ['class' => 'dropdown-item']) ?></li>
                                        <li><?= Html::a('<i class="bi bi-person-arms-up"></i> ' . Yii::t('app', 'Training'), ['/training/index', 'player_id' => $player->id], ['class' => 'dropdown-item']) ?></li>
                                        <li><?= Html::a('<i class="bi bi-file-earmark-text"></i> ' . Yii::t('app', 'Contract'), ['contract/view', 'player_id' => $player->id], ['class' => 'dropdown-item']) ?></li>
                                    </ul>
                                </div>
                            </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
