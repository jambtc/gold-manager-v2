<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Player $player */
/** @var app\models\Contract|null $contract */
/** @var app\components\PlayerValuator $valuator */
/** @var app\models\Team|null $myTeam */
/** @var bool $isMyPlayer */
/** @var array<string,mixed>|false $seasonStats */
/** @var int $season */
/** @var string $backUrl */
/** @var app\models\Transfer|null $activeTransfer */
/** @var app\models\PlayerPool|null $playerPool */
/** @var app\models\MarketBid|null $myPoolBid */
/** @var app\models\TransferOffer|null $myTransferOffer */
/** @var int|null $prevPlayerId */
/** @var int|null $nextPlayerId */
/** @var array<string, array{official_credits:int, friendly_credits:int, bonus:float}> $quadrantHeatmap */
/** @var array<int, array{official_credits:int, friendly_credits:int, bonus:float}> $cellHeatmap */

use app\assets\PlayerViewAsset;
use yii\helpers\Html;
use yii\helpers\Json;
use app\components\CharacterTraitHelper;
use app\components\PhysicalHelper;
use app\components\PlayerAttributeHelper;
use app\components\UiIconHelper;
use app\components\QuadrantHelper;
use app\components\PitchZoneHelper;

$this->title = $player->name;
$this->params['breadcrumbs'][] = ['label' => Yii::t('app', 'Team'), 'url' => ['/team/view']];
$this->params['breadcrumbs'][] = $this->title;
PlayerViewAsset::register($this);

$skillColor = fn(int $v): string => $v >= 75 ? 'var(--accent-green)' : ($v >= 50 ? 'var(--gold)' : 'var(--accent-red)');

$posColors = ['GK' => '#ea580c', 'DF' => '#2563eb', 'MF' => '#15803d', 'WG' => '#6d28d9', 'FW' => '#b91c1c'];
$posColor  = $posColors[$player->position] ?? '#f59e0b';

$footLabel = match ($player->foot) {
    'R'  => Yii::t('app', 'Right foot'),
    'L'  => Yii::t('app', 'Left foot'),
    'LR' => Yii::t('app', 'Both feet'),
    default => $player->foot,
};
$isYouthPlayer = (int) $player->is_youth === 1;
$isAcademyPlayer = (int) ($player->is_academy_player ?? 0) === 1;

$pctCard = static function (string $label, int $val, string $color): string {
    $val = max(1, min(100, $val));
    return '<div style="background:rgba(255,255,255,.04);border:1px solid var(--border);border-radius:.75rem;padding:.65rem .7rem">'
        . '<div style="font-size:.72rem;font-weight:800;letter-spacing:.05em;text-transform:uppercase;color:var(--text-secondary);text-align:center">'
        . Html::encode($label)
        . '</div>'
        . '<div style="font-size:2rem;line-height:1.05;font-weight:900;color:' . $color . ';text-align:center;margin:.2rem 0 .4rem 0">'
        . $val
        . '</div>'
        . '<div style="background:rgba(255,255,255,.12);border-radius:4px;height:5px;overflow:hidden">'
        . '<div style="width:' . $val . '%;height:100%;background:' . $color . ';border-radius:4px"></div>'
        . '</div>'
        . '</div>';
};

$formColor = $player->form >= 80 ? 'var(--accent-green)' : ($player->form >= 55 ? 'var(--gold)' : 'var(--accent-red)');
$freshColor = $player->freshness >= 80 ? 'var(--accent-blue)' : ($player->freshness >= 55 ? 'var(--gold)' : 'var(--accent-red)');
$condColor = $player->condition >= 80 ? '#f97316' : ($player->condition >= 55 ? 'var(--gold)' : 'var(--accent-red)');
$technicalAttrs = PlayerAttributeHelper::technicalAttributes($player);
$playerTalents  = PlayerAttributeHelper::talents($player, 2);
$playerFootIcon = UiIconHelper::renderFootIcon((string) $player->foot, 16);
$trainingLogs = Yii::$app->db->createCommand(
    'SELECT week, season, stat, xp_gained, new_value, created_at
     FROM {{%training_log}}
     WHERE player_id=:p
     ORDER BY id DESC
     LIMIT 12',
    [':p' => (int) $player->id]
)->queryAll();
?>

<div class="player-view">

    <div class="d-flex align-items-center justify-content-between mb-3">
        <div>
            <?php if (!empty($backUrl)): ?>
                <a href="<?= Html::encode($backUrl) ?>" class="btn btn-outline-secondary btn-sm">
                    <i class="bi bi-arrow-left me-1"></i><?= Yii::t('app', 'Back') ?>
                </a>
            <?php endif; ?>
        </div>
        <div class="d-flex gap-2">
            <?php if ($prevPlayerId): ?>
                <a href="<?= Html::encode(\yii\helpers\Url::to(['/player/view', 'id' => $prevPlayerId, 'back' => $backUrl])) ?>"
                    class="btn btn-outline-secondary btn-sm" title="<?= Yii::t('app', 'Previous player') ?>">
                    <i class="bi bi-chevron-left"></i>
                </a>
            <?php else: ?>
                <button class="btn btn-outline-secondary btn-sm" disabled><i class="bi bi-chevron-left"></i></button>
            <?php endif; ?>
            <?php if ($nextPlayerId): ?>
                <a href="<?= Html::encode(\yii\helpers\Url::to(['/player/view', 'id' => $nextPlayerId, 'back' => $backUrl])) ?>"
                    class="btn btn-outline-secondary btn-sm" title="<?= Yii::t('app', 'Next player') ?>">
                    <i class="bi bi-chevron-right"></i>
                </a>
            <?php else: ?>
                <button class="btn btn-outline-secondary btn-sm" disabled><i class="bi bi-chevron-right"></i></button>
            <?php endif; ?>
        </div>
    </div>

    <!-- Hero -->
    <div class="player-hero mb-4">
        <div class="row align-items-center position-relative" style="z-index:1">

            <!-- Jersey + skill badge -->
            <div class="col-md-auto text-center mb-3 mb-md-0 me-md-3">
                <div style="position:relative;display:inline-block">
                    <!-- Big jersey SVG -->
                    <svg width="90" height="104" viewBox="0 0 44 52" xmlns="http://www.w3.org/2000/svg">
                        <defs>
                            <linearGradient id="jgh" x1="0" y1="0" x2="1" y2="1">
                                <stop offset="0%" stop-color="<?= $posColor ?>cc" />
                                <stop offset="100%" stop-color="<?= $posColor ?>" />
                            </linearGradient>
                        </defs>
                        <ellipse cx="22" cy="51" rx="13" ry="1.5" fill="rgba(0,0,0,0.35)" />
                        <path d="M1,11 L4,22 L15,19 L13,6" fill="url(#jgh)" stroke="rgba(0,0,0,0.25)" stroke-width="0.6" />
                        <path d="M43,11 L40,22 L29,19 L31,6" fill="url(#jgh)" stroke="rgba(0,0,0,0.25)" stroke-width="0.6" />
                        <path d="M13,6 L15,19 L12,48 L32,48 L29,19 L31,6 C26,10 18,10 13,6 Z" fill="url(#jgh)" stroke="rgba(0,0,0,0.25)" stroke-width="0.6" />
                        <path d="M17,5 L22,13 L27,5" fill="<?= $posColor ?>aa" stroke="rgba(0,0,0,0.4)" stroke-width="0.8" />
                        <text x="22" y="35" text-anchor="middle" dominant-baseline="middle" fill="#fff" font-size="11" font-weight="900" font-family="system-ui,sans-serif"><?= $player->number ?></text>
                    </svg>
                    <!-- OVR circle -->
                    <div style="position:absolute;top:-8px;right:-12px;width:36px;height:36px;border-radius:50%;background:var(--gold);display:flex;align-items:center;justify-content:center;font-weight:900;font-size:.9rem;color:#000;border:2px solid rgba(0,0,0,0.3)">
                        <?= $player->getNaturalOverall() ?>
                    </div>
                </div>
            </div>

            <!-- Name + badges -->
            <div class="col-md">
                <div class="text-muted-gm small mb-1" style="letter-spacing:.05em;text-transform:uppercase">
                    <?= Html::encode($player->team->name ?? Yii::t('app', 'Free agent')) ?>
                </div>
                <h1 class="fw-black mb-2" style="font-size:2rem;letter-spacing:-.03em"><?= Html::encode($player->name) ?></h1>
                <div class="d-flex flex-wrap gap-2 align-items-center">
                    <span style="display:inline-flex;align-items:center;gap:.35rem;padding:.2rem .55rem;border-radius:.5rem;border:1px solid rgba(255,255,255,.2);background:rgba(255,255,255,.03);font-size:.72rem;font-weight:700;letter-spacing:.06em">
                        <?= UiIconHelper::renderPositionIcon((string) $player->position, 20) ?>
                        <span><?= Html::encode(strtoupper((string) $player->position)) ?></span>
                    </span>
                    <?php if (!empty($player->nationality)): ?>
                        <span style="display:inline-flex;align-items:center;gap:.35rem"><?= UiIconHelper::flagImg((string)$player->nationality, 22) ?> <span class="text-muted-gm" style="font-size:.72rem"><?= Html::encode($player->nationality) ?></span></span>
                    <?php endif; ?>
                    <span class="text-muted-gm small"><i class="bi bi-calendar3"></i> <?= $player->age ?> <?= Yii::t('app', 'years') ?></span>
                    <span class="text-muted-gm small" style="display:inline-flex;align-items:center;gap:.3rem">
                        <?= $playerFootIcon ?> <?= Html::encode($footLabel) ?>
                    </span>
                    <?php if (!empty($player->height_cm) && !empty($player->weight_kg)):
                        $bmi = PhysicalHelper::bmi((int)$player->height_cm, (int)$player->weight_kg);
                        $pfi = PhysicalHelper::pfi((int)$player->height_cm, (int)$player->weight_kg, (string)$player->position);
                        $pfiColor = $pfi >= 1.02 ? 'var(--gold)' : ($pfi >= 0.98 ? 'var(--bs-body-color)' : '#f87171');
                        $buildLabel = $pfi >= 1.02
                            ? Yii::t('app', 'Ideal build')
                            : ($pfi >= 0.98 ? Yii::t('app', 'Good build') : Yii::t('app', 'Off physical shape'));
                    ?>
                        <span class="text-muted-gm small" title="<?= Yii::t('app', 'Physical build (height/weight vs role optimum). Influences aerial/technical skill growth.') ?> — BMI <?= $bmi ?>, PFI <?= round($pfi, 2) ?>">
                            <i class="bi bi-rulers"></i> <?= $player->height_cm ?>cm
                            <i class="bi bi-speedometer2 ms-1"></i> <?= $player->weight_kg ?>kg
                            <span class="ms-1" style="color:<?= $pfiColor ?>;font-weight:700"><?= Html::encode($buildLabel) ?></span>
                        </span>
                    <?php endif; ?>
                    <span class="text-muted-gm small" style="font-style:italic"><?= Html::encode($player->character ? CharacterTraitHelper::display((string) $player->character) : '') ?></span>
                </div>
            </div>

            <!-- Market value -->
            <div class="col-md-auto text-md-end mt-3 mt-md-0">
                <div class="text-gold fw-black" style="font-size:1.6rem">
                    €<?= number_format($valuator->marketValue($player), 0, ',', '.') ?>
                </div>
                <div class="text-muted-gm" style="font-size:.72rem"><?= Yii::t('app', 'Market value') ?></div>
            </div>
        </div>
    </div>

    <?php
    // SIP-0307 lotto 3: what needs a decision now becomes a dominant zone between the identity strip and the consultation grid.
    $hasInjury = ((int) ($player->injury_weeks ?? 0)) > 0;
    $needsContract = $isMyPlayer && !$contract;
    $marketForSale = !$isMyPlayer && ($playerPool || $activeTransfer);
    $marketNotForSale = !$isMyPlayer && !$playerPool && !$activeTransfer;
    $hasPlayerActions = $hasInjury || $needsContract || $marketForSale || $marketNotForSale;
    ?>
    <?php if ($hasPlayerActions): ?>
        <section class="gm-card player-actions mb-4">
            <h2 class="player-actions-title"><i class="bi bi-exclamation-circle me-2"></i><?= Yii::t('app', 'Actions') ?></h2>

            <?php if ($hasInjury): ?>
                <div class="player-action-row is-alert">
                    <div class="txt">
                        <i class="bi bi-bandaid"></i> <?= Yii::t('app', 'Injury') ?>:
                        <?= match ($player->injury_type) {
                            'lieve' => '🏥 ' . Yii::t('app', 'Minor'),
                            'medio' => '🩹 ' . Yii::t('app', 'Medium'),
                            'grave' => '🚑 ' . Yii::t('app', 'Serious'),
                            default => '🏥',
                        } ?>
                        <small><?= Yii::t('app', 'Injured for {weeks} week(s).', ['weeks' => (int) $player->injury_weeks]) ?></small>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($needsContract): ?>
                <div class="player-action-row">
                    <div class="txt"><i class="bi bi-file-earmark-text"></i> <?= Yii::t('app', 'No active contract.') ?></div>
                    <?php if ($isYouthPlayer && $isAcademyPlayer): ?>
                        <button type="button" class="btn btn-warning btn-sm" data-bs-toggle="modal" data-bs-target="#promoteModal">
                            <i class="bi bi-person-up me-1"></i><?= Yii::t('app', 'Promote to first team') ?>
                        </button>
                    <?php else: ?>
                        <?php $offerMktSalary = (int) ($player->general_skill * 500 + $player->experience * 100); ?>
                        <button type="button" class="btn btn-gold btn-sm js-player-offer"
                            data-player-id="<?= (int) $player->id ?>"
                            data-player-name="<?= Html::encode($player->name) ?>"
                            data-market-value="<?= (int) $offerMktSalary ?>">
                            <i class="bi bi-file-earmark-plus me-1"></i><?= Yii::t('app', 'Offer contract') ?>
                        </button>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <?php if ($marketForSale): ?>
                <?php
                $saleType = $playerPool ? Yii::t('app', 'Free agent auction') : ($activeTransfer->transfer_type === 'loan' ? Yii::t('app', 'Loan') : Yii::t('app', 'Sale'));
                $salePrice = $playerPool ? (int) $playerPool->asking_fee : (int) ($activeTransfer->asking_fee ?: $activeTransfer->fee);
                ?>
                <div class="player-action-row">
                    <div class="txt"><i class="bi bi-shop"></i> <?= Html::encode($saleType) ?> <small>€<?= number_format($salePrice, 0, ',', '.') ?></small></div>
                    <a class="btn btn-gold btn-sm" href="#player-purchase-card"><?= Yii::t('app', 'Bid') ?></a>
                </div>
            <?php elseif ($marketNotForSale): ?>
                <div class="player-action-row">
                    <div class="txt"><i class="bi bi-shop"></i> <?= Yii::t('app', 'Not for sale.') ?></div>
                    <?= Html::a(Yii::t('app', 'Market'), ['/transfer/market'], ['class' => 'btn btn-outline-secondary btn-sm']) ?>
                </div>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <?php
    // ── SIP-0068 helpers (shared across columns) ──────────────────────────
    $qBonusMap = [];
    foreach ($quadrantHeatmap as $q => $qd) {
        $qBonusMap[$q] = (float) $qd['bonus'];
    }
    $heatCellVal = function (int $displayZone) use ($player, $cellHeatmap, $qBonusMap): array {
        $engineZone = PitchZoneHelper::normalizeDisplayZone($displayZone);
        $quadrant   = QuadrantHelper::zoneToQuadrant($engineZone);
        $base       = round($player->getOverallForPosition($engineZone), 1);
        $bonusQ     = round($qBonusMap[$quadrant] ?? 0.0, 1);
        $bonusC     = round((float) ($cellHeatmap[$displayZone]['bonus'] ?? 0.0), 1);
        $total      = round(max(1.0, min(99.0, $base + $bonusQ + $bonusC)), 1);
        return ['base' => $base, 'bonusQ' => $bonusQ, 'bonusC' => $bonusC, 'total' => $total];
    };

    // One structured source for the 3D texture, zone detail and accessible values table.
    $heatmapCells = [];
    for ($r = 1; $r <= 9; $r++) {
        for ($c = 1; $c <= 7; $c++) {
            $dz = ($r - 1) * 7 + $c;
            $cv = $heatCellVal($dz);
            $heatmapCells[] = ['zone' => $dz, 'base' => $cv['base'], 'bonusQ' => $cv['bonusQ'], 'bonusC' => $cv['bonusC'], 'total' => $cv['total'], 'bonus' => round($cv['bonusQ'] + $cv['bonusC'], 1)];
        }
    }
    $gkCvExport = $heatCellVal(PitchZoneHelper::DISPLAY_GK_ZONE);
    $heatmapCells[] = [
        'zone' => PitchZoneHelper::DISPLAY_GK_ZONE,
        'base' => $gkCvExport['base'],
        'bonusQ' => $gkCvExport['bonusQ'],
        'bonusC' => $gkCvExport['bonusC'],
        'total' => $gkCvExport['total'],
        'bonus' => round($gkCvExport['bonusQ'] + $gkCvExport['bonusC'], 1),
    ];
    $this->registerJs('window.GM_PLAYER_HEATMAP = ' . Json::htmlEncode($heatmapCells) . ';', \yii\web\View::POS_HEAD);
    $this->registerJs('window.GM_PLAYER_HEATMAP_LABELS = ' . Json::htmlEncode([
        'zone' => Yii::t('app', 'Zone'), 'base' => Yii::t('app', 'Base'),
        'bonusQ' => Yii::t('app', 'Quadrant bonus'), 'bonusC' => Yii::t('app', 'Cell bonus'),
        'total' => Yii::t('app', 'Total'),
    ]) . ';', \yii\web\View::POS_HEAD);
    ?>

    <div class="row g-4 align-items-start">

        <!-- ── COL 3: Attributi Tecnici ─────────────────────────────────── -->
        <div class="col-lg-3">

            <div class="gm-card">
                <h3 class="h5 mb-3 text-white"><i class="bi bi-bar-chart text-gold me-2"></i><?= Yii::t('app', 'Attributes') ?></h3>

                <div style="display:grid;grid-template-columns:1fr 1fr;gap:.5rem;margin-bottom:.8rem">
                    <?php foreach ($technicalAttrs as $attr):
                        $label = (string) $attr['label'];
                        $val   = (int)   $attr['value'];
                    ?>
                        <div class="skill-item">
                            <span class="skill-label"><?= $label ?></span>
                            <span class="skill-value" style="color:<?= $skillColor($val) ?>"><?= $val ?></span>
                            <div class="skill-bar mt-2">
                                <div class="skill-progress" style="width:<?= $val ?>%;background:<?= $skillColor($val) ?>"></div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>

                <!-- Forma / Freschezza / Condizione / XP -->
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:.5rem;margin-bottom:.8rem">
                    <?= $pctCard(Yii::t('app', 'Form'),      (int) $player->form,      $formColor)  ?>
                    <?= $pctCard(Yii::t('app', 'Freshness'), (int) $player->freshness, $freshColor) ?>
                    <?= $pctCard(Yii::t('app', 'Condition'), (int) $player->condition, $condColor)  ?>
                    <?= $pctCard(Yii::t('app', 'XP'),         min(100, (int) $player->experience),  'var(--text-secondary)') ?>
                </div>

                <!-- Talenti -->
                <?php if (!empty($playerTalents)): ?>
                    <div style="border-top:1px solid var(--border);padding-top:.7rem">
                        <div style="font-size:.7rem;font-weight:800;letter-spacing:.05em;text-transform:uppercase;color:var(--text-secondary);margin-bottom:.5rem"><?= Yii::t('app', 'Talents') ?></div>
                        <div style="display:flex;flex-direction:column;gap:.4rem">
                            <?php foreach ($playerTalents as $talent):
                                $tc = (string) $talent['code'];
                                $tl = (string) $talent['label'];
                                $tv = max(1, min(3, (int) $talent['level']));
                                $tp = (int) round(($tv / 3) * 100);
                                $tkc = $skillColor($tp);
                            ?>
                                <div>
                                    <div style="display:flex;align-items:center;gap:.35rem;font-size:.68rem;margin-bottom:.2rem">
                                        <?= UiIconHelper::renderTalentTypeIcon($tc, 13) ?>
                                        <span style="color:var(--text-secondary);flex:1"><?= Html::encode($tl) ?></span>
                                    </div>
                                    <div style="background:rgba(255,255,255,.12);border-radius:4px;height:5px;overflow:hidden">
                                        <div style="width:<?= $tp ?>%;height:100%;background:<?= $tkc ?>;border-radius:4px"></div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>
            </div>

        </div>

        <!-- ── COL 6: Esperienza in campo ──────────────────────────────── -->
        <div class="col-lg-6">
            <div class="gm-card h-100">
                <div class="d-flex align-items-center justify-content-between mb-3">
                    <h3 class="h5 mb-0 text-white"><i class="bi bi-map text-gold me-2"></i><?= Yii::t('app', 'Field experience') ?></h3>
                </div>

                <div id="player-heat-3d-wrap" hidden>
                    <div id="player-heat-3d-canvas" role="img" aria-label="<?= Html::encode(Yii::t('app', 'Field experience')) ?>" style="width:100%;max-width:420px;aspect-ratio:2/3;margin:0 auto;border-radius:.5rem;overflow:hidden"></div>
                    <div id="player-heat-detail" class="text-muted-gm small mt-2" aria-live="polite"></div>
                </div>
                <p id="player-heat-unavailable" class="text-muted-gm" role="status"><?= Yii::t('app', '3D view unavailable. Data remains available below.') ?></p>
                <details id="player-heat-values" open>
                    <summary class="text-gold mt-2"><?= Yii::t('app', 'Zone values') ?></summary>
                    <div class="table-responsive mt-2" style="max-height:320px;overflow-y:auto">
                        <table class="table-gm w-100 small">
                            <thead><tr>
                                <th><?= Yii::t('app', 'Zone') ?></th><th><?= Yii::t('app', 'Base') ?></th>
                                <th><?= Yii::t('app', 'Quadrant bonus') ?></th><th><?= Yii::t('app', 'Cell bonus') ?></th>
                                <th><?= Yii::t('app', 'Total') ?></th>
                            </tr></thead>
                            <tbody>
                            <?php $maxCellTotal = max(array_column($heatmapCells, 'total')); ?>
                            <?php foreach ($heatmapCells as $cell): ?>
                                <tr tabindex="0" data-heat-zone="<?= (int) $cell['zone'] ?>"<?= $cell['total'] === $maxCellTotal ? ' class="text-gold fw-bold"' : '' ?>>
                                    <th scope="row"><?= (int) $cell['zone'] ?></th>
                                    <td><?= $cell['base'] ?></td><td>+<?= $cell['bonusQ'] ?></td><td>+<?= $cell['bonusC'] ?></td>
                                    <td><?= $cell['total'] ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </details>
            </div>
        </div>

        <!-- ── COL 3: Info ──────────────────────────────────────────────── -->
        <div class="col-lg-3 d-flex flex-column gap-4">

            <div class="gm-card">
                <h3 class="h5 mb-3 text-white"><i class="bi bi-person-badge text-gold me-2"></i><?= Yii::t('app', 'Info') ?></h3>
                <ul class="attribute-list">
                    <li><span class="text-muted-gm"><?= Yii::t('app', 'Kit') ?></span> <span class="fw-bold">#<?= $player->number ?></span></li>
                    <li><span class="text-muted-gm"><?= Yii::t('app', 'Foot') ?></span> <span class="fw-bold" style="display:inline-flex;align-items:center;gap:.3rem"><?= $playerFootIcon ?> <?= Html::encode($footLabel) ?></span></li>
                    <li><span class="text-muted-gm"><?= Yii::t('app', 'Age') ?></span> <span class="fw-bold"><?= $player->age ?> <?= Yii::t('app', 'years') ?></span></li>
                    <li><span class="text-muted-gm"><?= Yii::t('app', 'Character') ?></span> <span class="fw-bold" style="font-style:italic"><?= Html::encode($player->character ? CharacterTraitHelper::display((string) $player->character) : '—') ?></span></li>
                    <?php
                    $mor = (int) $player->morale;
                    $morEmoji = $mor > 70 ? '😄' : ($mor >= 40 ? '😐' : '😠');
                    $morColor = $mor > 70 ? 'var(--accent-green)' : ($mor >= 40 ? 'var(--gold)' : 'var(--accent-red)');
                    ?>
                    <li>
                        <span class="text-muted-gm"><?= Yii::t('app', 'Morale') ?></span>
                        <span class="fw-bold d-inline-flex align-items-center gap-1">
                            <?= $morEmoji ?>
                            <span style="color:<?= $morColor ?>"><?= $mor ?>/100</span>
                            <?php if ((int) $player->morale_low_weeks > 0): ?>
                                <span style="font-size:.68rem;color:var(--accent-red)" title="<?= Yii::t('app', 'Low morale weeks') ?>">⚠ <?= (int) $player->morale_low_weeks ?>wk</span>
                            <?php endif; ?>
                        </span>
                    </li>
                </ul>
            </div>

            <div class="gm-card">
                <div class="d-flex align-items-center justify-content-between mb-3">
                    <h3 class="h5 mb-0 text-white"><i class="bi bi-graph-up text-gold me-2"></i><?= Yii::t('app', 'Season') ?> <?= (int) $season ?></h3>
                    <?php if (count($playerSeasons) > 1): ?>
                        <?php $seasonBase = \yii\helpers\Url::to(['/player/view', 'id' => $player->id, 'back' => $backUrl]); ?>
                        <select class="form-select form-select-sm" style="width:auto"
                                onchange="location.href='<?= $seasonBase ?>&season='+this.value">
                            <?php foreach ($playerSeasons as $s): ?>
                                <option value="<?= (int) $s ?>" <?= (int) $s === (int) $season ? 'selected' : '' ?>>
                                    <?= Yii::t('app', 'Season') ?> <?= (int) $s ?><?= (int) $s === (int) $currentSeason ? ' ★' : '' ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    <?php endif; ?>
                </div>
                <ul class="attribute-list">
                    <li><span class="text-muted-gm"><?= Yii::t('app', 'Matches') ?></span> <span class="fw-bold"><?= (int)($seasonStats['matches'] ?? 0) ?></span></li>
                    <li><span class="text-muted-gm"><?= Yii::t('app', 'Minutes') ?></span> <span class="fw-bold"><?= (int)($seasonStats['minutes_played'] ?? 0) ?></span></li>
                    <li><span class="text-muted-gm"><?= Yii::t('app', 'Goals / Assists') ?></span> <span class="fw-bold text-gold"><?= (int)($seasonStats['goals'] ?? 0) ?> / <?= (int)($seasonStats['assists'] ?? 0) ?></span></li>
                    <li><span class="text-muted-gm"><?= Yii::t('app', 'Cards') ?></span> <span class="fw-bold">🟨 <?= (int)($player->yellow_cards ?? 0) ?> · 🟥 <?= (int)($player->red_cards ?? 0) ?></span></li>
                    <?php if ($player->position === 'GK'): ?>
                        <li><span class="text-muted-gm"><?= Yii::t('app', 'Saves / CS') ?></span> <span class="fw-bold"><?= (int)($seasonStats['saves'] ?? 0) ?> / <?= (int)($seasonStats['clean_sheets'] ?? 0) ?></span></li>
                    <?php endif; ?>
                    <?php
                    $avgRating  = (float)($seasonStats['avg_rating'] ?? 0);
                    $lastRating = $seasonStats['last_rating'] !== null ? (float)$seasonStats['last_rating'] : null;
                    $ratColor   = fn(float $v) => $v >= 8.0 ? 'var(--gold)' : ($v >= 7.0 ? '#34d399' : ($v < 5.0 ? '#f87171' : 'inherit'));
                    ?>
                    <?php if ($avgRating > 0): ?>
                        <li>
                            <span class="text-muted-gm"><?= Yii::t('app', 'Avg rating') ?></span>
                            <span class="fw-bold" style="color:<?= $ratColor($avgRating) ?>"><?= number_format($avgRating, 1) ?></span>
                        </li>
                    <?php endif; ?>
                    <?php if ($lastRating !== null): ?>
                        <li>
                            <span class="text-muted-gm"><?= Yii::t('app', 'Last match rating') ?></span>
                            <span class="fw-bold" style="color:<?= $ratColor($lastRating) ?>"><?= number_format($lastRating, 1) ?></span>
                        </li>
                    <?php endif; ?>
                </ul>
            </div>

            <div class="gm-card">
                <h3 class="h5 mb-3 text-white"><i class="bi bi-trophy text-gold me-2"></i><?= Yii::t('app', 'Career totals') ?></h3>
                <ul class="attribute-list">
                    <li><span class="text-muted-gm"><?= Yii::t('app', 'Matches') ?></span> <span class="fw-bold"><?= (int)($careerStats['matches'] ?? 0) ?></span></li>
                    <li><span class="text-muted-gm"><?= Yii::t('app', 'Minutes') ?></span> <span class="fw-bold"><?= (int)($careerStats['minutes_played'] ?? 0) ?></span></li>
                    <li><span class="text-muted-gm"><?= Yii::t('app', 'Goals / Assists') ?></span> <span class="fw-bold text-gold"><?= (int)($careerStats['goals'] ?? 0) ?> / <?= (int)($careerStats['assists'] ?? 0) ?></span></li>
                    <li><span class="text-muted-gm"><?= Yii::t('app', 'Cards') ?></span> <span class="fw-bold">🟨 <?= (int)($careerStats['yellow_cards'] ?? 0) ?> · 🟥 <?= (int)($careerStats['red_cards'] ?? 0) ?></span></li>
                    <?php if ($player->position === 'GK'): ?>
                        <li><span class="text-muted-gm"><?= Yii::t('app', 'Saves / CS') ?></span> <span class="fw-bold"><?= (int)($careerStats['saves'] ?? 0) ?> / <?= (int)($careerStats['clean_sheets'] ?? 0) ?></span></li>
                    <?php endif; ?>
                    <?php $careerAvg = (float)($careerStats['avg_rating'] ?? 0); ?>
                    <?php if ($careerAvg > 0): ?>
                        <li><span class="text-muted-gm"><?= Yii::t('app', 'Avg rating') ?></span> <span class="fw-bold"><?= number_format($careerAvg, 1) ?></span></li>
                    <?php endif; ?>
                </ul>
            </div>

            <div class="gm-card">
                <h3 class="h5 mb-3 text-white"><i class="bi bi-activity text-gold me-2"></i><?= Yii::t('app', 'Training') ?></h3>
                <?php if (empty($trainingLogs)): ?>
                    <p class="text-muted-gm small mb-0"><?= Yii::t('app', 'No logs available.') ?></p>
                <?php else: ?>
                    <?php
                    // Build chart data: group by stat, oldest→newest
                    $logReversed = array_reverse($trainingLogs);
                    $statSeries  = []; // stat => [ [label, new_value], ... ]
                    foreach ($logReversed as $log) {
                        $s = (string) $log['stat'];
                        $statSeries[$s][] = [
                            'x' => 'S' . (int)$log['season'] . 'W' . (int)$log['week'],
                            'y' => (int) $log['new_value'],
                        ];
                    }
                    // Chart.js colors per stat
                    $statColors = [
                        'skill_po' => '#f97316',
                        'skill_df' => '#3b82f6',
                        'skill_cn' => '#22c55e',
                        'skill_pa' => '#a855f7',
                        'skill_rg' => '#06b6d4',
                        'skill_cr' => '#ef4444',
                        'skill_tc' => '#eab308',
                        'skill_tr' => '#ec4899',
                    ];
                    $defaultColors = ['#60a5fa', '#34d399', '#f59e0b', '#f87171', '#a78bfa', '#38bdf8'];
                    $colorIdx = 0;
                    $datasets = [];
                    foreach ($statSeries as $stat => $points) {
                        $shortLabel = str_replace('skill_', '', $stat);
                        $color = $statColors[$stat] ?? $defaultColors[$colorIdx++ % count($defaultColors)];
                        $datasets[] = [
                            'label'           => strtoupper($shortLabel),
                            'data'            => array_column($points, 'y'),
                            'borderColor'     => $color,
                            'backgroundColor' => $color . '22',
                            'pointRadius'     => 2,
                            'pointHoverRadius' => 4,
                            'borderWidth'     => 2,
                            'tension'         => 0.3,
                            'fill'            => false,
                        ];
                    }
                    // x labels: use entries from first stat (all share same timeline order)
                    $firstStat  = array_key_first($statSeries);
                    $xLabels    = array_column($statSeries[$firstStat] ?? [], 'x');
                    $chartJson  = \yii\helpers\Json::htmlEncode(['labels' => $xLabels, 'datasets' => $datasets]);
                    $chartId    = 'trainChart_' . $player->id;
                    ?>
                    <canvas id="<?= $chartId ?>" height="160"></canvas>
                    <script>
                        (function() {
                            var load = function() {
                                if (typeof Chart === 'undefined') {
                                    setTimeout(load, 80);
                                    return;
                                }
                                var d = <?= $chartJson ?>;
                                new Chart(document.getElementById('<?= $chartId ?>'), {
                                    type: 'line',
                                    data: d,
                                    options: {
                                        responsive: true,
                                        animation: false,
                                        plugins: {
                                            legend: {
                                                display: true,
                                                position: 'top',
                                                labels: {
                                                    color: 'rgba(255,255,255,.55)',
                                                    font: {
                                                        size: 9
                                                    },
                                                    boxWidth: 10,
                                                    padding: 6
                                                }
                                            },
                                            tooltip: {
                                                mode: 'index',
                                                intersect: false
                                            }
                                        },
                                        scales: {
                                            x: {
                                                ticks: {
                                                    color: 'rgba(255,255,255,.35)',
                                                    font: {
                                                        size: 8
                                                    },
                                                    maxRotation: 0
                                                },
                                                grid: {
                                                    color: 'rgba(255,255,255,.05)'
                                                }
                                            },
                                            y: {
                                                ticks: {
                                                    color: 'rgba(255,255,255,.35)',
                                                    font: {
                                                        size: 8
                                                    }
                                                },
                                                grid: {
                                                    color: 'rgba(255,255,255,.05)'
                                                }
                                            }
                                        }
                                    }
                                });
                            };
                            load();
                        }());
                    </script>
                <?php endif; ?>
                <?php if ($isMyPlayer): ?>
                <div class="mt-3">
                    <div class="d-flex align-items-center justify-content-between mb-2"
                         style="cursor:pointer" data-bs-toggle="collapse" data-bs-target="#forecastCollapse_<?= $player->id ?>">
                        <span class="small fw-semibold text-gold"><i class="bi bi-graph-up-arrow me-1"></i><?= Yii::t('app', 'Seasonal forecast') ?></span>
                        <i class="bi bi-chevron-down small text-muted-gm" id="forecastChevron_<?= $player->id ?>"></i>
                    </div>
                    <div class="collapse" id="forecastCollapse_<?= $player->id ?>">
                        <div class="d-flex gap-1 mb-2">
                            <button class="btn btn-sm forecast-pill btn-outline-secondary"
                                    style="font-size:.7rem;padding:.15rem .5rem"
                                    data-period="half"
                                    data-player="<?= $player->id ?>"><?= Yii::t('app', 'Half season') ?></button>
                            <button class="btn btn-sm forecast-pill btn-gold"
                                    style="font-size:.7rem;padding:.15rem .5rem"
                                    data-period="full"
                                    data-player="<?= $player->id ?>"><?= Yii::t('app', 'End season') ?></button>
                        </div>
                        <div id="forecastBody_<?= $player->id ?>">
                            <p class="text-muted-gm small mb-0"><?= Yii::t('app', 'Loading...') ?></p>
                        </div>
                    </div>
                </div>
                <script>
                (function () {
                    var playerId = <?= (int)$player->id ?>;
                    var forecastUrl = <?= \yii\helpers\Json::htmlEncode(\yii\helpers\Url::to(['/training/forecast'])) ?>;
                    var forecastI18n = <?= \yii\helpers\Json::htmlEncode([
                        'labels' => [
                            'skill_po' => 'PO', 'skill_df' => 'DF', 'skill_cn' => 'CN', 'skill_pa' => 'PA',
                            'skill_rg' => 'RG', 'skill_cr' => 'CR', 'skill_tc' => 'TC', 'skill_tr' => 'TR',
                            'skill_cp' => 'CP', 'form' => Yii::t('app', 'Form'), 'condition' => Yii::t('app', 'Condition'),
                        ],
                        'veteranDeclineRisk' => Yii::t('app', 'Veteran - seasonal physical decline risk'),
                        'loadError' => Yii::t('app', 'Loading error.'),
                    ]) ?>;
                    var activePeriod = 'full';

                    function deltaColor(d) {
                        if (d > 0) return '#4ade80';
                        if (d < 0) return '#f87171';
                        return 'rgba(255,255,255,.35)';
                    }

                    function renderForecast(data) {
                        var body = document.getElementById('forecastBody_' + playerId);
                        if (!body) return;
                        if (data.error) { body.innerHTML = '<p class="text-muted-gm small mb-0">' + data.error + '</p>'; return; }
                        var proj = data.projections || {};
                        var labels = forecastI18n.labels;
                        var html = '';
                        if (data.decline_risk) {
                            html += '<p style="font-size:.65rem;color:#f87171;margin-bottom:.35rem">'
                                  + '<i class="bi bi-exclamation-triangle-fill me-1"></i>' + forecastI18n.veteranDeclineRisk + '</p>';
                        }
                        html += '<div style="display:grid;grid-template-columns:1fr 1fr;gap:.25rem .75rem">';
                        Object.keys(labels).forEach(function (k) {
                            var p = proj[k];
                            if (!p) return;
                            var d = p.delta;
                            var sign = d > 0 ? '+' : '';
                            var col = deltaColor(d);
                            html += '<div style="font-size:.7rem;line-height:1.6">'
                                  + '<span style="color:rgba(255,255,255,.5);display:inline-block;width:2.2rem">' + labels[k] + '</span>'
                                  + '<span style="color:rgba(255,255,255,.8)">' + p.current + '</span>'
                                  + '<span style="color:rgba(255,255,255,.35)"> → </span>'
                                  + '<span style="color:' + col + ';font-weight:600">' + p.projected + '</span>'
                                  + (d !== 0 ? ' <span style="color:' + col + ';font-size:.65rem">(' + sign + d + ')</span>' : '')
                                  + '</div>';
                        });
                        html += '</div>';
                        body.innerHTML = html;
                    }

                    function loadForecast(period) {
                        var body = document.getElementById('forecastBody_' + playerId);
                        if (body) body.innerHTML = '<p class="text-muted-gm small mb-0"><?= Yii::t('app', 'Loading...') ?></p>';
                        fetch(forecastUrl + '?playerId=' + playerId + '&period=' + period, {credentials:'same-origin'})
                            .then(function (r) { return r.json(); })
                            .then(renderForecast)
                            .catch(function () {
                                var b = document.getElementById('forecastBody_' + playerId);
                                if (b) b.innerHTML = '<p class="text-muted-gm small mb-0">' + forecastI18n.loadError + '</p>';
                            });
                    }

                    // Pills
                    document.querySelectorAll('.forecast-pill[data-player="' + playerId + '"]').forEach(function (btn) {
                        btn.addEventListener('click', function () {
                            activePeriod = this.dataset.period;
                            document.querySelectorAll('.forecast-pill[data-player="' + playerId + '"]').forEach(function (b) {
                                b.className = b.className.replace('btn-gold', 'btn-outline-secondary');
                            });
                            this.className = this.className.replace('btn-outline-secondary', 'btn-gold');
                            loadForecast(activePeriod);
                        });
                    });

                    // Load on first collapse open (data-bs-toggle="collapse" itself is handled
                    // globally by web/js/bootstrap-shim.js, which dispatches these same events).
                    var collapseEl = document.getElementById('forecastCollapse_' + playerId);
                    var chevron = document.getElementById('forecastChevron_' + playerId);
                    var loaded = false;
                    if (collapseEl) {
                        collapseEl.addEventListener('shown.bs.collapse', function () {
                            if (chevron) chevron.className = chevron.className.replace('bi-chevron-down', 'bi-chevron-up');
                            if (!loaded) { loaded = true; loadForecast(activePeriod); }
                        });
                        collapseEl.addEventListener('hidden.bs.collapse', function () {
                            if (chevron) chevron.className = chevron.className.replace('bi-chevron-up', 'bi-chevron-down');
                        });
                    }
                }());
                </script>
                <?php endif; ?>
            </div>

            <div class="gm-card">
                <h3 class="h5 mb-3 text-white"><i class="bi bi-file-earmark-text text-gold me-2"></i><?= Yii::t('app', 'Contract') ?></h3>
                <?php if ($contract): ?>
                    <ul class="attribute-list mb-3">
                        <li><span class="text-muted-gm"><?= Yii::t('app', 'Wage') ?></span> <span class="fw-bold">€<?= number_format((int) round($contract->salary / 12), 0, ',', '.') ?>/<?= Yii::t('app', 'mo') ?></span> <span class="text-muted-gm" style="font-size:.75em">(€<?= number_format($contract->salary, 0, ',', '.') ?>/<?= Yii::t('app', 'yr') ?>)</span></li>
                        <li><span class="text-muted-gm"><?= Yii::t('app', 'Expiry') ?></span> <span class="fw-bold"><?= Yii::t('app', 'S') ?><?= $contract->season_end ?></span></li>
                        <li>
                            <span class="text-muted-gm"><?= Yii::t('app', 'Release clause') ?></span>
                            <span class="text-gold fw-bold"><?= $contract->release_clause ? '€' . number_format($contract->release_clause, 0, ',', '.') : Yii::t('app', 'None') ?></span>
                        </li>
                    </ul>
                    <?php if ($isMyPlayer): ?>
                        <div style="border-top:1px solid var(--border);padding-top:.75rem;margin-top:.25rem">
                            <?= Html::a(
                                '<i class="bi bi-file-earmark-text me-1"></i>' . Yii::t('app', 'Manage contract'),
                                ['/contract/view', 'player_id' => $player->id],
                                ['class' => 'btn btn-outline-secondary w-100 btn-sm', 'encode' => false]
                            ) ?>
                        </div>
                    <?php endif; ?>
                <?php else: ?>
                    <p class="text-muted-gm small mb-0"><?= Yii::t('app', 'No active contract.') ?></p>
                <?php endif; ?>
            </div>

            <?php if (!$isMyPlayer): ?>
                <div class="gm-card" id="player-purchase-card">
                    <h3 class="h5 mb-3 text-white"><i class="bi bi-shop text-gold me-2"></i><?= Yii::t('app', 'Purchase') ?></h3>
                    <ul class="attribute-list mb-3">
                        <li>
                            <span class="text-muted-gm"><?= Yii::t('app', 'Value') ?></span>
                            <span class="text-gold fw-bold">€<?= number_format($valuator->marketValue($player), 0, ',', '.') ?></span>
                        </li>
                        <?php if ($playerPool): ?>
                            <li><span class="text-muted-gm"><?= Yii::t('app', 'Type') ?></span> <span class="fw-bold"><?= Yii::t('app', 'Free agent auction') ?></span></li>
                            <li><span class="text-muted-gm"><?= Yii::t('app', 'Base price') ?></span> <span class="fw-bold text-white">€<?= number_format((int) $playerPool->asking_fee, 0, ',', '.') ?></span></li>
                            <li><span class="text-muted-gm"><?= Yii::t('app', 'Expires') ?></span>
                                <span class="fw-bold"><?= date('d/m/Y H:i', (int) $playerPool->expires_at) ?></span>
                            </li>
                            <?php if ($myPoolBid): ?>
                                <li><span class="text-muted-gm"><?= Yii::t('app', 'Your bid') ?></span>
                                    <span class="fw-bold text-warning">€<?= number_format((int) $myPoolBid->bid_amount, 0, ',', '.') ?></span>
                                </li>
                            <?php endif; ?>
                        <?php elseif ($activeTransfer): ?>
                            <li><span class="text-muted-gm"><?= Yii::t('app', 'Price') ?></span> <span class="fw-bold text-white">€<?= number_format((int)($activeTransfer->asking_fee ?: $activeTransfer->fee), 0, ',', '.') ?></span></li>
                            <li><span class="text-muted-gm"><?= Yii::t('app', 'Type') ?></span> <span class="fw-bold"><?= $activeTransfer->transfer_type === 'loan' ? Yii::t('app', 'Loan') : Yii::t('app', 'Sale') ?></span></li>
                            <?php if ($activeTransfer->expires_at): ?>
                                <li><span class="text-muted-gm"><?= Yii::t('app', 'Expires') ?></span>
                                    <span class="fw-bold"><?= date('d/m/Y H:i', (int) $activeTransfer->expires_at) ?></span>
                                </li>
                            <?php endif; ?>
                            <?php if ($myTransferOffer): ?>
                                <li><span class="text-muted-gm"><?= Yii::t('app', 'Your offer') ?></span>
                                    <span class="fw-bold text-warning">€<?= number_format((int) $myTransferOffer->offered_fee, 0, ',', '.') ?></span>
                                    <span class="badge ms-1" style="background:rgba(245,158,11,.15);color:#f59e0b;font-size:.6rem;border:1px solid rgba(245,158,11,.3)"><?= Yii::t('app', 'Pending') ?></span>
                                </li>
                            <?php endif; ?>
                        <?php endif; ?>
                    </ul>
                    <?php if ($playerPool): ?>
                        <?php if ($myTeam): ?>
                            <?= Html::beginForm(['/transfer/sign-free-agent', 'id' => $playerPool->id], 'post', ['class' => 'd-flex flex-column gap-2']) ?>
                            <input type="number" name="offered_fee"
                                value="<?= $myPoolBid ? (int) $myPoolBid->bid_amount : (int) $playerPool->asking_fee ?>"
                                min="0" step="100"
                                style="flex:1;background:rgba(255,255,255,.06);border:1px solid var(--border);color:#fff;border-radius:.5rem;padding:.4rem .6rem;font-size:.85rem">
                            <button type="submit" class="btn btn-gold btn-sm px-3 w-100">
                                <i class="bi bi-hammer me-1"></i><?= $myPoolBid ? Yii::t('app', 'Edit bid') : Yii::t('app', 'Bid') ?>
                            </button>
                            <?= Html::endForm() ?>
                        <?php else: ?>
                            <p class="text-muted-gm small mb-0"><?= Yii::t('app', 'Login to place a bid.') ?></p>
                        <?php endif; ?>
                    <?php elseif ($activeTransfer): ?>
                        <?php if ($myTransferOffer): ?>
                            <?= Html::beginForm(['/transfer/make-offer', 'id' => $activeTransfer->id], 'post', ['class' => 'd-flex flex-column gap-2']) ?>
                            <input type="number" name="offered_fee"
                                value="<?= (int) $myTransferOffer->offered_fee ?>"
                                min="0" step="100"
                                style="flex:1;background:rgba(255,255,255,.06);border:1px solid var(--border);color:#fff;border-radius:.5rem;padding:.4rem .6rem;font-size:.85rem">
                            <button type="submit" class="btn btn-outline-warning btn-sm px-3 w-100">
                                <i class="bi bi-pencil me-1"></i><?= Yii::t('app', 'Edit offer') ?>
                            </button>
                            <?= Html::endForm() ?>
                        <?php else: ?>
                            <?= Html::beginForm(['/transfer/make-offer', 'id' => $activeTransfer->id], 'post', ['class' => 'd-flex flex-column gap-2']) ?>
                            <input type="number" name="offered_fee"
                                value="<?= (int)($activeTransfer->asking_fee ?: $activeTransfer->fee) ?>"
                                min="0" step="100"
                                style="flex:1;background:rgba(255,255,255,.06);border:1px solid var(--border);color:#fff;border-radius:.5rem;padding:.4rem .6rem;font-size:.85rem">
                            <button type="submit" class="btn btn-gold btn-sm px-3 w-100">
                                <i class="bi bi-cart-plus me-1"></i><?= Yii::t('app', 'Offer') ?>
                            </button>
                            <?= Html::endForm() ?>
                        <?php endif; ?>
                    <?php else: ?>
                        <p class="text-muted-gm small mb-3"><?= Yii::t('app', 'Not for sale.') ?></p>
                        <?= Html::a('<i class="bi bi-shop"></i> ' . Yii::t('app', 'Market'), ['/transfer/market'], ['class' => 'btn btn-outline-secondary w-100 btn-sm', 'encode' => false]) ?>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

        </div>
    </div>

</div>


<?php if ($isMyPlayer && !$contract && !($isYouthPlayer && $isAcademyPlayer)): ?>
    <div class="modal fade" id="offerModal" tabindex="-1" aria-labelledby="offerModalLabel" aria-hidden="true"
        data-estimated-value-label="<?= Html::encode(Yii::t('app', 'estimated value')) ?>"
        data-minimum-accepted-label="<?= Html::encode(Yii::t('app', 'Minimum accepted')) ?>">
        <div class="modal-dialog modal-sm">
            <div class="modal-content" style="background:#1a2235;border:1px solid var(--border)">
                <div class="modal-header border-0 pb-0">
                    <div>
                        <h5 class="modal-title text-white mb-0" id="offerModalLabel"><?= Yii::t('app', 'Offer contract') ?></h5>
                        <div class="text-muted-gm" style="font-size:.72rem" id="offerModalName"></div>
                    </div>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" data-gm-dismiss-modal="offerModal"></button>
                </div>
                <form id="offerModalForm" method="post" action="<?= \yii\helpers\Url::to(['/contract/offer']) ?>">
                    <input type="hidden" name="<?= Yii::$app->request->csrfParam ?>" value="<?= Yii::$app->request->csrfToken ?>">
                    <input type="hidden" name="player_id" id="offerModalPlayerId" value="">
                    <div class="modal-body pt-3">
                        <div class="mb-3">
                            <label class="text-muted-gm small d-block mb-1"><?= Yii::t('app', 'Salary (€/season)') ?></label>
                            <input type="number" name="new_salary" id="offerModalSalary"
                                min="0" step="100"
                                class="form-control bg-dark text-white border-secondary">
                            <div id="offerModalHint" style="font-size:.7rem;color:var(--text-secondary);margin-top:.25rem"></div>
                        </div>
                        <div class="mb-3">
                            <label class="text-muted-gm small d-block mb-1"><?= Yii::t('app', 'Seasons') ?></label>
                            <select name="seasons" id="offerModalSeasons" class="form-select bg-dark text-white border-secondary">
                                <?php foreach ([1, 2, 3, 4, 5] as $s): ?>
                                    <option value="<?= $s ?>" <?= $s === 2 ? 'selected' : '' ?>><?= $s ?> <?= Yii::t('app', 'yr') ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="modal-footer border-0 pt-0">
                        <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal" data-gm-dismiss-modal="offerModal"><?= Yii::t('app', 'Cancel') ?></button>
                        <button type="button" class="btn btn-gold btn-sm" id="offerModalConfirm"><?= Yii::t('app', 'Confirm') ?></button>
                    </div>
                </form>
            </div>
        </div>
    </div>
<?php endif; ?>

<?php if ($isMyPlayer && !$contract && $isYouthPlayer && $isAcademyPlayer): ?>
    <?php
    $promoteSalary = max(10000, (int) round($player->general_skill * 500, -3));
    $promoteFee = \app\models\Contract::calcTerminationFee($promoteSalary, 1, 0.35);
    $promoteFormId = 'promotePlayerForm';
    ?>
    <div class="modal fade" id="promoteModal" tabindex="-1" aria-labelledby="promoteModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content" style="background:#1a1a2e;border:1px solid rgba(245,158,11,.5);color:#fff">
                <div class="modal-header border-0 pb-0">
                    <h5 class="modal-title text-white" id="promoteModalLabel">
                        ⬆ <?= Yii::t('app', 'Promote to first team') ?>
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <?= Html::beginForm(['/academy/promote', 'id' => $player->id], 'post', ['id' => $promoteFormId]) ?>
                <div class="modal-body">
                    <div class="d-flex align-items-center gap-3 mb-3">
                        <div>
                            <div class="fw-bold text-white fs-5"><?= Html::encode($player->name) ?></div>
                            <div class="small text-muted-gm">
                                <span class="badge bg-secondary me-1"><?= Html::encode(UiIconHelper::normalizePosition((string) $player->position)) ?></span>
                                OVR <strong class="text-gold"><?= (int) $player->general_skill ?></strong>
                            </div>
                        </div>
                    </div>
                    <div class="p-3 rounded mb-3" style="background:var(--gm-surface-2)">
                        <div class="small text-muted-gm mb-2 fw-bold text-uppercase" style="letter-spacing:.05em">
                            <?= Yii::t('app', 'Proposed contract') ?>
                        </div>
                        <div class="d-flex justify-content-between small mb-1">
                            <span class="text-muted-gm"><?= Yii::t('app', 'Duration') ?></span>
                            <span class="text-white">1 <?= Yii::t('app', 'season') ?></span>
                        </div>
                        <div class="d-flex justify-content-between small mb-1">
                            <span class="text-muted-gm"><?= Yii::t('app', 'Weekly salary') ?></span>
                            <span class="text-gold fw-bold">€<?= number_format($promoteSalary, 0, ',', '.') ?></span>
                        </div>
                        <div class="d-flex justify-content-between small">
                            <span class="text-muted-gm"><?= Yii::t('app', 'Termination fee') ?></span>
                            <span class="text-white">€<?= number_format($promoteFee, 0, ',', '.') ?></span>
                        </div>
                    </div>
                    <div class="small text-muted-gm">
                        <?= Yii::t('app', 'The player will leave the youth squad and appear in the first team roster.') ?>
                    </div>
                </div>
                <div class="modal-footer border-0 pt-0">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
                        <?= Yii::t('app', 'Cancel') ?>
                    </button>
                    <button type="submit" class="btn btn-warning fw-bold">
                        ⭐ <?= Yii::t('app', 'Confirm promotion') ?>
                    </button>
                </div>
                <?= Html::endForm() ?>
            </div>
        </div>
    </div>
<?php endif; ?>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
