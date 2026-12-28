<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Team $team */
/** @var app\models\Stadium $stadium */
/** @var app\models\ClubInfrastructure[] $amenities */
/** @var app\models\ClubInfrastructure[] $infrastructure */
/** @var app\models\StadiumDamageIncident[] $damageIncidents */
/** @var app\models\ClubInfrastructureIncident[] $buildingIncidentsByBuilding */
/** @var list<array{collateral: app\models\BankLoanCollateral, value: int, debt: int}> $foreclosures */

use app\assets\StadiumAsset;
use app\components\ClubInfrastructureIncidentService;
use app\components\SeasonHelper;
use app\components\StadiumDamageService;
use app\models\ClubInfrastructure;
use app\models\ClubInfrastructureIncident;
use app\models\Stadium;
use app\models\StadiumDamageIncident;
use app\models\Team;
use yii\helpers\Html;
use yii\helpers\Json;

StadiumAsset::register($this);
$this->title = Yii::t('app', 'Stadium');
$this->params['breadcrumbs'][] = $this->title;

$season = SeasonHelper::currentSeason();

// SIP-0254: upgrade stadio rimanenti questa stagione (conteggio separato dagli impianti).
$stadiumUpgradesLeft = $team->seasonUpgradesRemaining($season, Team::UPGRADE_GROUP_STADIUM);

// SIP-0279: tetto stagionale separato per gli ampliamenti stadio (parcheggio/museo/ecc.).
$amenityUpgradesLeft = $team->seasonUpgradesRemaining($season, Team::UPGRADE_GROUP_STADIUM_AMENITY);

// Issue #77: percentuale di penalità incasso per guasto attivo, mostrata accanto a ogni stima.
$stadiumFailurePenaltyPct = (int) round((1 - $stadium->revenueMultiplier()) * 100);

$stat = function (string $label, string $value, string $color = 'var(--text-primary)'): string {
    return '<div class="stadium-stat-box" style="text-align:center;padding:.8rem 1rem;background:rgba(255,255,255,.03);border:1px solid var(--border);border-radius:.6rem">'
         . '<div style="font-size:.72rem;color:var(--text-secondary);text-transform:uppercase;letter-spacing:.06em;margin-bottom:.3rem">' . $label . '</div>'
         . '<div class="stadium-stat-value" style="font-size:1.3rem;font-weight:900;color:' . $color . ';overflow-wrap:anywhere">' . $value . '</div>'
         . '</div>';
};
?>

<div class="py-2" id="stadium-root"
     data-capacity="<?= (int) $stadium->operativeCapacity() ?>"
     data-revenue-multiplier="<?= $stadium->revenueMultiplier() ?>"
     data-comp-price="<?= (int)$stadium->ticket_price ?>"
     data-friendly-price="<?= (int)$stadium->friendly_ticket_price ?>"
     data-locale="<?= Html::encode(Yii::$app->language) ?>"
     data-comp-preview-template="<?= Html::encode(Yii::t('app', 'Average attendance (70%): {spectators} spectators -> {revenue} revenue')) ?>"
     data-friendly-preview-template="<?= Html::encode(Yii::t('app', 'Estimated {spectators} spectators ({percent}) · {revenue} revenue')) ?>"
     data-form-bonus="<?= Html::encode(Yii::t('app', '+1 team form')) ?>"
     data-empty-stadium="<?= Html::encode(Yii::t('app', 'Empty stadium - no revenue, -3 freshness')) ?>">
    <div class="d-flex align-items-center justify-content-between mb-4 flex-wrap gap-2">
        <h1 class="h3 fw-black mb-0"><i class="bi bi-building text-gold me-2"></i><?= Html::encode($stadium->name) ?></h1>
        <span style="font-size:.75rem;color:var(--text-secondary)"><?= Yii::t('app', 'Level') ?> <span class="text-gold fw-bold"><?= $stadium->level ?></span></span>
    </div>

    <?php foreach ($foreclosures as $foreclosure):
        $collateral = $foreclosure['collateral'];
        $isStadiumAsset = $collateral->asset_type === \app\models\BankLoanCollateral::ASSET_STADIUM;
        $saleLabel = '€' . number_format($foreclosure['value'], 0, ',', '.');
        $debtLabel = '€' . number_format($foreclosure['debt'], 0, ',', '.');
        $titleId = 'foreclosure-title-' . (int) $collateral->id;
    ?>
        <section class="stadium-foreclosure mb-4" aria-labelledby="<?= $titleId ?>">
            <div class="stadium-foreclosure-icon" aria-hidden="true"><i class="bi bi-hammer"></i></div>
            <div class="stadium-foreclosure-text">
                <h2 id="<?= $titleId ?>"><?= Html::encode(Yii::t('app', '{asset} foreclosed', ['asset' => $collateral->asset_label])) ?></h2>
                <p><?= Html::encode(Yii::t('app', 'The loan is in default: upgrades, repairs and demolition are blocked. Sale value {value}, debt still owed {debt}. The proceeds pay the debt first, the rest goes to the budget.', ['value' => $saleLabel, 'debt' => $debtLabel])) ?></p>
                <p class="stadium-foreclosure-note"><?= Html::encode($isStadiumAsset
                    ? Yii::t('app', 'After the sale the stadium goes back to level 1 with up to 5,000 seats.')
                    : Yii::t('app', 'After the sale the building goes back to level 0.')) ?></p>
            </div>
            <div class="stadium-foreclosure-actions">
                <?= Html::beginForm(['/stadium/sell-foreclosed'], 'post') ?>
                <?= Html::hiddenInput('collateral_id', (string) $collateral->id) ?>
                <?= Html::submitButton('<i class="bi bi-cash-stack me-1" aria-hidden="true"></i>' . Html::encode(Yii::t('app', 'Sell for {value}', ['value' => $saleLabel])), [
                    'class' => 'btn btn-outline-danger',
                    'data-gm-confirm' => Yii::t('app', 'Sell {asset} for {value}? The sale cannot be undone.', ['asset' => $collateral->asset_label, 'value' => $saleLabel]),
                ]) ?>
                <?= Html::endForm() ?>
            </div>
        </section>
    <?php endforeach; ?>

    <div class="row g-4 mb-4">
        <div class="col-lg-9 d-flex flex-column gap-4" id="stadium-main-column">
            <div class="gm-card">
                <div class="d-flex align-items-center justify-content-between mb-3">
                    <h2 class="h5 fw-bold text-white mb-0"><i class="bi bi-building text-gold me-2"></i><?= Yii::t('app', 'Stadium') ?></h2>
                </div>
                <?php /* SIP-0271: 3D is the only rendering now — no 2D/toggle, fixed camera. */ ?>
                <?php /* SIP-0279 step 2: wider column (col-lg-9, was col-lg-6) + bigger canvas — the
                       single scene now also carries all the amenities (parking, museum, etc.) around
                       the bowl, not just the stand, so it needs real room to read clearly. */ ?>
                <div class="mb-3" id="stadium-3d-wrap">
                    <div id="stadium-3d-canvas" style="width:100%;aspect-ratio:4/3;margin:0 auto;border-radius:.5rem;overflow:hidden"></div>
                </div>
                <?php
                // SIP-0279 step 2: the single stadium canvas is enriched with the amenities'
                // levels instead of each amenity getting its own standalone 3D preview.
                $amenityLevels = array_fill_keys(ClubInfrastructure::STADIUM_AMENITY_TYPES, 0);
                foreach ($amenities as $amenity) {
                    $amenityLevels[(string) $amenity->type] = (int) $amenity->level;
                }
                $infrastructureLevels = [];
                foreach ($infrastructure as $building) {
                    $infrastructureLevels[(string) $building->type] = [
                        'level' => (int) $building->level,
                        'maxLevel' => ClubInfrastructure::getMaxLevel((string) $building->type),
                    ];
                }
                ?>
                <script type="application/json" id="stadium-3d-data"><?= Json::htmlEncode([
                    'level' => (int) $stadium->level,
                    'amenities' => $amenityLevels,
                    'infrastructure' => $infrastructureLevels,
                ]) ?></script>
                <div class="row g-3">
                    <div class="col-7">
                        <?= $stat(Yii::t('app', 'Capacity'), number_format($stadium->capacity, 0, ',', '.'), 'var(--text-primary)') ?>
                    </div>
                    <div class="col-5">
                        <?= $stat(Yii::t('app', 'Ticket (league)'), '€' . $stadium->ticket_price, 'var(--gold)') ?>
                    </div>
                </div>
            </div>
            <!-- Ticket price editor -->
            <div class="gm-card" id="stadium-ticket-prices">
                <h3 class="h5 fw-bold text-white mb-1"><i class="bi bi-ticket-perforated text-gold me-2"></i><?= Yii::t('app', 'Ticket prices') ?></h3>
                <p class="text-muted-gm small mb-4"><?= Yii::t('app', 'League attendance varies by ranking, opponent, and matchday phase (season opening/closing).') ?></p>

                <?= Html::beginForm(['stadium/update-price'], 'post') ?>

                <!-- Campionato -->
                <div class="mb-4">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <label for="comp-slider" style="font-size:.82rem;font-weight:700;color:#fff"><?= Yii::t('app', 'League ticket price') ?></label>
                        <span id="comp-display" style="font-size:1.2rem;font-weight:900;color:var(--gold)">€<?= $stadium->ticket_price ?></span>
                    </div>
                    <input type="range" name="ticket_price" id="comp-slider"
                           min="5" max="200" step="1" value="<?= $stadium->ticket_price ?>"
                           style="width:100%;accent-color:var(--gold);margin-bottom:.3rem">
                    <div style="display:flex;justify-content:space-between;font-size:.72rem;color:var(--text-secondary);margin-bottom:.5rem">
                        <span><?= Yii::t('app', '€5 max attendance') ?></span><span><?= Yii::t('app', '€200 max revenue/ticket') ?></span>
                    </div>
                    <div id="comp-preview" style="font-size:.75rem;color:var(--text-secondary)"></div>
                    <?php if ($stadiumFailurePenaltyPct > 0): ?>
                    <div class="stadium-failure-note"><?= Yii::t('app', 'Failure active: revenue −{percent}% until repaired', ['percent' => $stadiumFailurePenaltyPct]) ?></div>
                    <?php endif; ?>
                </div>

                <!-- Amichevoli -->
                <div class="mb-4 pt-3" style="border-top:1px solid var(--border)">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <label for="friendly-slider" style="font-size:.82rem;font-weight:700;color:#fff"><?= Yii::t('app', 'Friendly ticket price') ?></label>
                        <span id="friendly-display" style="font-size:1.2rem;font-weight:900;color:var(--accent-blue)">€<?= $stadium->friendly_ticket_price ?></span>
                    </div>
                    <input type="range" name="friendly_ticket_price" id="friendly-slider"
                           min="0" max="100" step="1" value="<?= $stadium->friendly_ticket_price ?>"
                           style="width:100%;accent-color:var(--accent-blue);margin-bottom:.3rem">
                    <div style="display:flex;justify-content:space-between;font-size:.72rem;color:var(--text-secondary);margin-bottom:.5rem">
                        <span><?= Yii::t('app', '€0 free (more spectators)') ?></span><span><?= Yii::t('app', '€100 premium') ?></span>
                    </div>
                    <div id="friendly-preview" style="font-size:.75rem;color:var(--text-secondary)"></div>
                </div>

                <button type="submit" class="btn btn-gold fw-bold px-4"><?= Yii::t('app', 'Save prices') ?></button>
                <?= Html::endForm() ?>
            </div>

        </div>

        <!-- ── Right: upgrade / construction ── -->
        <div class="col-lg-3 d-flex flex-column gap-4" id="stadium-management-column">
            <div class="gm-card">
                <div class="mb-3">
                    <div class="text-muted-gm small"><?= Yii::t('app', 'Estimated revenue per league match') ?></div>
                    <div class="mt-1">
                        <div class="text-muted-gm" style="font-size:.72rem"><?= Yii::t('app', 'Seasonal revenue') ?></div>
                        <div class="fw-bold" style="color:var(--accent-green)">€<?= number_format($stadium->season_revenue, 0, ',', '.') ?></div>
                    </div>
                </div>
                <div class="d-flex flex-column gap-2">
                    <?php foreach (
                    [
                        [Yii::t('app', 'Sold out (100%)'), 1.0],
                        [Yii::t('app', 'Average (70%)'), 0.7],
                        [Yii::t('app', 'Poor (40%)'), 0.4],
                    ] as [$label, $factor]
): ?>
                        <div>
                            <div class="stadium-revenue-row d-flex justify-content-between align-items-center gap-2 px-2 py-2 h-100" style="background:rgba(255,255,255,.02);border-radius:.4rem;font-size:.72rem">
                                <span class="text-muted-gm"><?= $label ?></span>
                                <span class="fw-bold text-white">€<?= number_format($stadium->calculateMatchRevenue($factor), 0, ',', '.') ?></span>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
                <?php if ($stadiumFailurePenaltyPct > 0): ?>
                <div class="stadium-failure-note mt-2"><?= Yii::t('app', 'Failure active: revenue −{percent}% until repaired', ['percent' => $stadiumFailurePenaltyPct]) ?></div>
                <?php endif; ?>
            </div>
            <div class="gm-card" id="stadium-expansion">
                <h3 class="h5 fw-bold text-white mb-4"><i class="bi bi-hammer text-gold me-2"></i><?= Yii::t('app', 'Expansion') ?></h3>

                <?php if ($stadium->isUnderConstruction()): ?>
                <!-- Construction in progress banner -->
                <div style="background:rgba(255,165,0,.08);border:1px solid var(--gold);border-radius:.7rem;padding:1rem 1.1rem;margin-bottom:1.2rem">
                    <div style="font-size:.72rem;text-transform:uppercase;letter-spacing:.07em;color:var(--gold);margin-bottom:.5rem">
                        <i class="bi bi-cone-striped me-1"></i><?= Yii::t('app', 'Works in progress') ?>
                    </div>
                    <div class="progress mb-2" style="height:8px;background:rgba(255,255,255,.08);border-radius:4px">
                        <div class="progress-bar" role="progressbar"
                             style="width:<?= $stadium->constructionProgressPct() ?>%;background:var(--gold);border-radius:4px"></div>
                    </div>
                    <div style="display:flex;justify-content:space-between;font-size:.73rem;color:var(--text-secondary)">
                        <span><?= $stadium->constructionProgressPct() ?>%</span>
                        <span><?= Yii::t('app', '{days} days left', ['days' => $stadium->constructionDaysLeft()]) ?></span>
                    </div>
                    <div class="mt-2" style="font-size:.72rem;color:var(--text-secondary)">
                        <?= Yii::t('app', 'Completes') ?>:
                        <strong style="color:#fff"><?= Yii::$app->formatter->asDate($stadium->construction_ends_at, 'dd MMM yyyy') ?></strong>
                    </div>
                </div>

                <div class="text-center mb-3">
                    <div class="text-muted-gm small mb-1"><?= Yii::t('app', 'Capacity on completion') ?></div>
                    <div style="font-size:1.6rem;font-weight:900;color:var(--gold)"><?= number_format($stadium->capacity + $stadium->construction_capacity_delta, 0, ',', '.') ?></div>
                </div>

                <button class="btn btn-outline-secondary w-100 fw-bold py-2" disabled>
                    <i class="bi bi-cone-striped me-1"></i><?= Yii::t('app', 'Under construction') ?>
                </button>

                <?php else: ?>
                <?php
                // SIP-0293 point 2: 5,000 is the implicit default (no pending choice
                // persisted); 10,000 is only active once chosen, with its discount
                // already rolled and locked by Stadium::chooseExpansionSize().
                $expansionSize = $stadium->pending_expansion_size === Stadium::EXPANSION_SIZE_LARGE
                    ? Stadium::EXPANSION_SIZE_LARGE
                    : Stadium::EXPANSION_SIZE_STANDARD;
                $expansionCost = $stadium->pendingUpgradeCost();
                $expansionDelta = $stadium->pendingCapacityDelta();
                $largeDiscountPct = ($expansionSize === Stadium::EXPANSION_SIZE_LARGE && $stadium->upgrade_cost > 0)
                    ? (int) round((1 - $stadium->pending_expansion_cost / ($stadium->upgrade_cost * 2)) * 100)
                    : null;
                ?>
                <div class="text-center mb-3">
                    <div class="text-muted-gm small mb-1"><?= Yii::t('app', 'Next level') ?> (<?= $stadium->level + 1 ?>)</div>
                </div>

                <?= Html::beginForm(['stadium/choose-expansion-size'], 'post', ['id' => 'frmExpansionStandard']) ?>
                <?= Html::hiddenInput('size', (string) Stadium::EXPANSION_SIZE_STANDARD) ?>
                <?= Html::endForm() ?>
                <?= Html::beginForm(['stadium/choose-expansion-size'], 'post', ['id' => 'frmExpansionLarge']) ?>
                <?= Html::hiddenInput('size', (string) Stadium::EXPANSION_SIZE_LARGE) ?>
                <?= Html::endForm() ?>
                <div class="d-flex flex-column gap-2 mb-3">
                    <button type="submit" form="frmExpansionStandard"
                            class="btn <?= $expansionSize === Stadium::EXPANSION_SIZE_STANDARD ? 'btn-gold' : 'btn-outline-secondary' ?> w-100 fw-bold py-2 px-3">
                        <div class="d-flex justify-content-between align-items-center">
                            <span>+<?= number_format(Stadium::EXPANSION_SIZE_STANDARD, 0, ',', '.') ?> <?= Yii::t('app', 'seats') ?></span>
                            <span>€<?= number_format($stadium->upgrade_cost, 0, ',', '.') ?></span>
                        </div>
                    </button>
                    <button type="submit" form="frmExpansionLarge"
                            class="btn <?= $expansionSize === Stadium::EXPANSION_SIZE_LARGE ? 'btn-gold' : 'btn-outline-secondary' ?> w-100 fw-bold py-2 px-3">
                        <div class="d-flex justify-content-between align-items-center">
                            <span>+<?= number_format(Stadium::EXPANSION_SIZE_LARGE, 0, ',', '.') ?> <?= Yii::t('app', 'seats') ?></span>
                            <span>
                                <?php if ($largeDiscountPct !== null): ?>
                                €<?= number_format($stadium->pending_expansion_cost, 0, ',', '.') ?>
                                <span class="text-gold" style="font-size:.72rem">(<?= Yii::t('app', '{percent}% off', ['percent' => $largeDiscountPct]) ?>)</span>
                                <?php else: ?>
                                <span style="font-size:.7rem"><?= Yii::t('app', 'up to {percent}% off', ['percent' => Stadium::EXPANSION_LARGE_MAX_DISCOUNT_PCT]) ?></span>
                                <?php endif; ?>
                            </span>
                        </div>
                    </button>
                </div>

                <div class="text-center mb-3">
                    <div class="text-muted-gm small mt-1">
                        <i class="bi bi-clock me-1"></i><?= Yii::t('app', '{days} days construction', ['days' => max(3, $stadium->level) * 3]) ?>
                    </div>
                    <div class="small mt-1">
                        <i class="bi bi-arrow-up-circle me-1"></i><?= Yii::t('app', 'Stadium upgrades this season') ?>:
                        <span class="fw-bold" style="color:<?= $stadiumUpgradesLeft > 0 ? 'var(--accent-green)' : 'var(--accent-red)' ?>"><?= $stadiumUpgradesLeft ?></span> / <?= Team::MAX_STADIUM_UPGRADES ?>
                    </div>
                </div>

                    <?php if ($stadiumUpgradesLeft <= 0): ?>
                <button type="button" class="btn btn-outline-secondary w-100 fw-bold py-2" disabled
                        title="<?= Html::encode(Yii::t('app', 'Season upgrade limit reached for this group (max {max} per season).', ['max' => Team::MAX_STADIUM_UPGRADES])) ?>">
                    <i class="bi bi-lock me-1"></i>0/<?= Team::MAX_STADIUM_UPGRADES ?>
                </button>
                    <?php elseif ($team->budget >= $expansionCost): ?>
                        <?= Html::beginForm(['stadium/upgrade'], 'post', ['id' => 'frmStadiumUpgrade']) ?>
                        <?= Html::endForm() ?>
                <button type="submit" form="frmStadiumUpgrade" class="btn btn-gold w-100 fw-bold py-2"
                        data-gm-confirm="<?= Html::encode(Yii::t('app', 'Spend €{amount} to start construction? Capacity grows in {days} days.', ['amount' => number_format($expansionCost, 0, ',', '.'), 'days' => max(3, $stadium->level) * 3])) ?>">
                    <i class="bi bi-arrow-up-circle me-1"></i> <?= Yii::t('app', 'Start construction') ?>
                </button>
                    <?php else: ?>
                <button class="btn btn-outline-secondary w-100 fw-bold py-2" disabled>
                    <?= Yii::t('app', 'Insufficient budget: €{amount} needed', ['amount' => number_format($expansionCost, 0, ',', '.')]) ?>
                </button>
                    <?php endif; ?>

                <div class="mt-4 pt-3" style="border-top:1px solid var(--border)">
                    <ul class="attribute-list small">
                        <li><span class="text-muted-gm"><?= Yii::t('app', 'Capacity after') ?></span><span class="fw-bold"><?= number_format($stadium->capacity + $expansionDelta, 0, ',', '.') ?></span></li>
                        <li><span class="text-muted-gm"><?= Yii::t('app', 'Avg. revenue +') ?></span><span class="text-gold fw-bold">+€<?= number_format($expansionDelta * 0.7 * $stadium->ticket_price, 0, ',', '.') ?>/<?= Yii::t('app', 'match') ?></span></li>
                    </ul>
                </div>

                <?php endif; ?>

            </div>

            <!-- Rename stadium -->
            <div class="gm-card" id="stadium-rename">
                <h3 class="h5 fw-bold text-white mb-4"><i class="bi bi-tag text-gold me-2"></i><?= Yii::t('app', 'Rename stadium') ?></h3>

                <?= Html::beginForm(['stadium/rename'], 'post', ['id' => 'frmStadiumRename']) ?>
                <div class="mb-3">
                    <label class="text-muted-gm small mb-1 d-block" for="stadium-rename-input"><?= Yii::t('app', 'Stadium name') ?></label>
                    <input type="text" name="name" id="stadium-rename-input" class="form-control" minlength="3" maxlength="40"
                           value="<?= Html::encode($stadium->name) ?>" <?= $stadium->canRename() ? '' : 'disabled' ?>>
                </div>
                <?= Html::endForm() ?>

                <?php if ($stadium->canRename()): ?>
                <button type="submit" form="frmStadiumRename" formnovalidate class="btn btn-gold w-100 fw-bold py-2"
                        data-gm-confirm="<?= Html::encode(Yii::t('app', 'Rename for €{amount}', ['amount' => number_format($stadium->renameCost(), 0, ',', '.')]) . '?') ?>">
                    <i class="bi bi-tag me-1"></i> <?= Yii::t('app', 'Rename for €{amount}', ['amount' => number_format($stadium->renameCost(), 0, ',', '.')]) ?>
                </button>
                <?php else: ?>
                <button class="btn btn-outline-secondary w-100 fw-bold py-2" disabled>
                    <?= Yii::t('app', 'Rename for €{amount}', ['amount' => number_format($stadium->renameCost(), 0, ',', '.')]) ?>
                </button>
                <div class="text-center mt-2" style="font-size:.75rem;color:var(--text-secondary)">
                    <?= Yii::t('app', 'You can rename your stadium again in {days} days.', ['days' => $stadium->renameCooldownRemainingDays()]) ?>
                </div>
                <?php endif; ?>
            </div>

            <!-- Maintenance & condition -->
            <div class="gm-card" id="stadium-maintenance">
                <h3 class="h5 fw-bold text-white mb-3"><i class="bi bi-tools text-gold me-2"></i><?= Yii::t('app', 'Maintenance') ?></h3>

                <div class="d-flex justify-content-between align-items-center mb-2" style="font-size:.8rem">
                    <span class="text-muted-gm"><?= Yii::t('app', 'Condition') ?></span>
                    <span class="fw-bold" style="color:<?= $stadium->condition >= 50 ? 'var(--accent-green)' : 'var(--accent-red)' ?>"><?= (int) $stadium->condition ?>%</span>
                </div>
                <div class="progress mb-3" style="height:8px;background:rgba(255,255,255,.08);border-radius:4px">
                    <div class="progress-bar" style="width:<?= (int) $stadium->condition ?>%;background:<?= $stadium->condition >= 50 ? 'var(--accent-green)' : 'var(--accent-red)' ?>;border-radius:4px"></div>
                </div>

                <div class="text-muted-gm small mb-3">
                    <?= Yii::t('app', 'Weekly maintenance cost') ?>: €<?= number_format($stadium->maintenanceCost(), 0, ',', '.') ?>
                </div>

                <?php if ($stadium->failure_active): ?>
                <div style="background:rgba(239,68,68,.08);border:1px solid var(--accent-red);border-radius:.6rem;padding:.8rem;margin-bottom:1rem;font-size:.78rem;color:var(--accent-red);font-weight:700">
                    <i class="bi bi-exclamation-triangle me-1"></i><?= Yii::t('app', 'Failure! {name} is damaged and underperforming until repaired.', ['name' => $stadium->name]) ?>
                    <span class="stadium-failure-cap"><?= Yii::t('app', 'Until then, condition cannot exceed {pct}%.', ['pct' => \app\models\Stadium::failureConditionThreshold()]) ?></span>
                </div>

                    <?= Html::beginForm(['stadium/repair'], 'post', ['id' => 'frmStadiumRepair']) ?>
                    <?= Html::endForm() ?>
                    <?php if ($team->budget >= $stadium->repairCost()): ?>
                <button type="submit" form="frmStadiumRepair" class="btn btn-gold w-100 fw-bold py-2"
                        data-gm-confirm="<?= Html::encode(Yii::t('app', 'Repair for €{amount}', ['amount' => number_format($stadium->repairCost(), 0, ',', '.')]) . '?') ?>">
                    <i class="bi bi-wrench-adjustable me-1"></i> <?= Yii::t('app', 'Repair for €{amount}', ['amount' => number_format($stadium->repairCost(), 0, ',', '.')]) ?>
                </button>
                    <?php else: ?>
                <button class="btn btn-outline-secondary w-100 fw-bold py-2" disabled><?= Yii::t('app', 'Insufficient budget: €{amount} needed', ['amount' => number_format($stadium->repairCost(), 0, ',', '.')]) ?></button>
                    <?php endif; ?>
                <?php elseif ($stadium->maintenance_unpaid_weeks > 0): ?>
                <div style="background:rgba(245,158,11,.08);border:1px solid var(--gold);border-radius:.6rem;padding:.7rem;font-size:.76rem;color:var(--gold)">
                    <i class="bi bi-exclamation-circle me-1"></i><?= Yii::t('app', 'Maintenance unpaid: condition is dropping.') ?>
                </div>
                <?php endif; ?>
            </div>

            <?php if ($damageIncidents): ?>
            <!-- SIP-0289 DEP-10: post-match seat damage -->
            <div class="gm-card" id="stadium-damage">
                <h3 class="h5 fw-bold text-white mb-3"><i class="bi bi-cone-striped text-gold me-2"></i><?= Yii::t('app', 'Seat damage') ?></h3>

                <?php foreach ($damageIncidents as $incident): ?>
                <div class="mb-3 pb-3" style="border-bottom:1px solid var(--border)">
                    <div style="background:rgba(239,68,68,.08);border:1px solid var(--accent-red);border-radius:.6rem;padding:.8rem;margin-bottom:.8rem;font-size:.78rem;color:var(--accent-red);font-weight:700">
                        <i class="bi bi-exclamation-triangle me-1"></i>
                        <?= Yii::t('app', '{seats} seats damaged after a home defeat.', ['seats' => number_format($incident->seats_damaged, 0, ',', '.')]) ?>
                    </div>

                    <?php if ($incident->status === StadiumDamageIncident::STATUS_REPAIRING): ?>
                    <div style="font-size:.76rem;color:var(--text-secondary)">
                        <i class="bi bi-wrench-adjustable me-1"></i>
                        <?= Yii::t('app', 'Repair in progress ({mode}) — back in service {date}.', [
                            'mode' => StadiumDamageIncident::getRepairModeLabel((string) $incident->repair_mode),
                            'date' => Yii::$app->formatter->asDate($incident->repair_ends_at, 'dd MMM yyyy'),
                        ]) ?>
                    </div>
                    <?php else: ?>
                        <?= Html::beginForm(['stadium/start-damage-repair'], 'post', ['id' => 'frmStadiumDamageRepair' . $incident->id]) ?>
                        <?= Html::hiddenInput('incident_id', (string) $incident->id) ?>
                        <?= Html::hiddenInput('mode', '', ['id' => 'stadium-damage-mode-' . $incident->id]) ?>
                        <?= Html::endForm() ?>
                    <div class="d-flex flex-column gap-2">
                        <?php foreach (StadiumDamageIncident::REPAIR_MODES as $mode):
                            $quote = StadiumDamageService::quoteRepair($incident, $mode); ?>
                        <button type="submit" form="frmStadiumDamageRepair<?= (int) $incident->id ?>" class="btn <?= $team->budget >= $quote['cost'] ? 'btn-gold' : 'btn-outline-secondary' ?> w-100 fw-bold py-2"
                                <?= $team->budget >= $quote['cost'] ? '' : 'disabled' ?>
                                data-repair-mode-input="stadium-damage-mode-<?= (int) $incident->id ?>"
                                data-repair-mode="<?= Html::encode($mode) ?>"
                                data-gm-confirm="<?= Html::encode(Yii::t('app', 'Repair for €{amount}, back in {days} days?', ['amount' => number_format($quote['cost'], 0, ',', '.'), 'days' => $quote['days']])) ?>">
                            <?= StadiumDamageIncident::getRepairModeLabel($mode) ?>
                            — €<?= number_format($quote['cost'], 0, ',', '.') ?>
                            (<?= Yii::t('app', '{days} days', ['days' => $quote['days']]) ?>)
                        </button>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <?php $buildingIncidents = array_values(array_filter($infrastructure, fn($b) => isset($buildingIncidentsByBuilding[$b->id]))); ?>
            <?php if ($buildingIncidents): ?>
            <!-- SIP-0289 DEP-11.B: extraordinary building incidents (weather/equipment/water) -->
            <div class="gm-card" id="stadium-building-incidents">
                <h3 class="h5 fw-bold text-white mb-3"><i class="bi bi-tools text-gold me-2"></i><?= Yii::t('app', 'Building incidents') ?></h3>

                <?php foreach ($buildingIncidents as $building):
                    $incident = $buildingIncidentsByBuilding[$building->id]; ?>
                <div class="mb-3 pb-3" style="border-bottom:1px solid var(--border)">
                    <div style="background:rgba(239,68,68,.08);border:1px solid var(--accent-red);border-radius:.6rem;padding:.8rem;margin-bottom:.8rem;font-size:.78rem;color:var(--accent-red);font-weight:700">
                        <i class="bi bi-exclamation-triangle me-1"></i>
                        <?= Yii::t('app', '{name} — {category}.', [
                            'name' => $building->typeLabel(),
                            'category' => ClubInfrastructureIncident::getCategoryLabel((string) $incident->category),
                        ]) ?>
                    </div>

                    <?php if ($incident->status === ClubInfrastructureIncident::STATUS_REPAIRING): ?>
                    <div style="font-size:.76rem;color:var(--text-secondary)">
                        <i class="bi bi-wrench-adjustable me-1"></i>
                        <?= Yii::t('app', 'Repair in progress ({mode}) — back in service {date}.', [
                            'mode' => ClubInfrastructureIncident::getRepairModeLabel((string) $incident->repair_mode),
                            'date' => Yii::$app->formatter->asDate($incident->repair_ends_at, 'dd MMM yyyy'),
                        ]) ?>
                    </div>
                    <?php else: ?>
                        <?= Html::beginForm(['stadium/start-building-repair'], 'post', ['id' => 'frmBuildingRepair' . $incident->id]) ?>
                        <?= Html::hiddenInput('incident_id', (string) $incident->id) ?>
                        <?= Html::hiddenInput('mode', '', ['id' => 'building-repair-mode-' . $incident->id]) ?>
                        <?= Html::endForm() ?>
                    <div class="d-flex flex-column gap-2">
                        <?php foreach (ClubInfrastructureIncident::REPAIR_MODES as $mode):
                            $quote = ClubInfrastructureIncidentService::quoteRepair($incident, $mode); ?>
                        <button type="submit" form="frmBuildingRepair<?= (int) $incident->id ?>" class="btn <?= $team->budget >= $quote['cost'] ? 'btn-gold' : 'btn-outline-secondary' ?> w-100 fw-bold py-2"
                                <?= $team->budget >= $quote['cost'] ? '' : 'disabled' ?>
                                data-repair-mode-input="building-repair-mode-<?= (int) $incident->id ?>"
                                data-repair-mode="<?= Html::encode($mode) ?>"
                                data-gm-confirm="<?= Html::encode(Yii::t('app', 'Repair for €{amount}, back in {days} days?', ['amount' => number_format($quote['cost'], 0, ',', '.'), 'days' => $quote['days']])) ?>">
                            <?= ClubInfrastructureIncident::getRepairModeLabel($mode) ?>
                            — €<?= number_format($quote['cost'], 0, ',', '.') ?>
                            (<?= Yii::t('app', '{days} days', ['days' => $quote['days']]) ?>)
                        </button>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>

    </div>

    <!-- SIP-0279: Ampliamenti stadio (parcheggio, museo, centro commerciale, ingressi, copertura, campo riscaldato, monitor) -->
    <div class="row g-4 mt-1">
        <div class="col-12">
            <div class="d-flex align-items-center justify-content-between mb-3 flex-wrap gap-2">
                <h2 class="h5 fw-bold text-white mb-0"><i class="bi bi-p-square text-gold me-2"></i><?= Yii::t('app', 'Stadium amenities') ?></h2>
                <span class="badge" style="font-size:.72rem;background:rgba(255,255,255,.05);border:1px solid var(--border);color:var(--text-secondary)">
                    <i class="bi bi-arrow-up-circle me-1"></i><?= Yii::t('app', 'Amenity upgrades') ?>:
                    <span class="fw-bold" style="color:<?= $amenityUpgradesLeft > 0 ? 'var(--accent-green)' : 'var(--accent-red)' ?>"><?= $amenityUpgradesLeft ?></span> / <?= Team::MAX_STADIUM_AMENITY_UPGRADES ?>
                    <?= Yii::t('app', 'this season') ?>
                </span>
            </div>
            <div class="row g-4">
                <?php foreach ($amenities as $amenity): ?>
                    <?= $this->render('/club-infrastructure/_building_card', [
                        'building' => $amenity,
                        'team' => $team,
                        'season' => $season,
                    ]) ?>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
    <?= $this->render('/club-infrastructure/_facilities', ['team' => $team, 'buildings' => $infrastructure]) ?>
</div>
