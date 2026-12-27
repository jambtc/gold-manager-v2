<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Team $team */
/** @var app\models\Contract[] $contracts */
/** @var int $season */
/** @var array<int, array{market:int, min:int, reason:string, cap:?int, suggested:int}> $terms */

use app\assets\ContractIndexAsset;
use app\components\SeasonHelper;
use app\components\UiIconHelper;
use yii\helpers\Html;

$this->title = Yii::t('app', 'Contracts');
$this->params['breadcrumbs'][] = ['label' => Yii::t('app', 'Squad'), 'url' => ['/team/view']];
$this->params['breadcrumbs'][] = $this->title;
ContractIndexAsset::register($this);

$urgencyColor = static function (int $seasonEnd, int $current): string {
    $rem = $seasonEnd - $current;
    if ($rem <= 0) return 'var(--accent-red)';
    if ($rem === 1) return '#f97316';
    return 'var(--text-secondary)';
};

// SIP-0210 #3: position, OVR desc, then form/freshness/condition (SIP-0217 §6).
// Contract wraps the Player, so the extractor unwraps it.
$contracts = \app\components\PlayerAttributeHelper::sortByPositionAndOvr($contracts, static fn($c) => $c->player);

$seasonSalaryTotal = 0;
foreach ($contracts as $contract) {
    $seasonSalaryTotal += (int) $contract->salary;
}
$contractCount = count($contracts);
$averageSeasonSalary = $contractCount > 0 ? (int) round($seasonSalaryTotal / $contractCount) : 0;
$weeklyTotal = SeasonHelper::periodicWage($seasonSalaryTotal);
$averageWeekly = $contractCount > 0 ? SeasonHelper::periodicWage($averageSeasonSalary) : 0;
$capNote = Yii::t('app', 'Raise capped: at most {factor}× the current salary per renewal.', ['factor' => \app\models\Contract::maxRaiseFactorLabel()]);
?>

<div class="py-2 contract-view">

    <div class="d-flex align-items-center justify-content-between mb-4 flex-wrap gap-2">
        <h1 class="h3 fw-black mb-0"><i class="bi bi-file-earmark-text text-gold me-2"></i><?= Yii::t('app', 'Contracts') ?></h1>
        <?= Html::a('<i class="bi bi-arrow-left me-1"></i>' . Yii::t('app', 'Squad'), ['/team/view'], ['class' => 'btn btn-outline-secondary btn-sm', 'encode' => false]) ?>
    </div>

    <div class="gm-card mb-4 contract-payroll">
        <div>
            <div class="contract-payroll-lbl"><?= Yii::t('app', 'Payroll summary') ?></div>
            <div class="contract-payroll-title"><?= Yii::t('app', 'Active player contracts') ?></div>
            <div class="contract-payroll-note">
                <?= Yii::t('app', 'Salaries are set per season and paid every Monday in 12 equal weekly installments (salary ÷ 12).') ?>
            </div>
        </div>
        <div class="contract-payroll-stats">
            <div class="contract-payroll-stat">
                <div class="contract-payroll-lbl"><?= Yii::t('app', 'Contracts') ?></div>
                <div class="contract-payroll-v"><?= number_format($contractCount, 0, ',', '.') ?></div>
            </div>
            <div class="contract-payroll-stat">
                <div class="contract-payroll-lbl"><?= Yii::t('app', 'Total / season') ?></div>
                <div class="contract-payroll-v text-gold">€<?= number_format($seasonSalaryTotal, 0, ',', '.') ?></div>
                <div class="contract-payroll-vs"><?= Yii::t('app', 'Avg. €{amount}/season', ['amount' => number_format($averageSeasonSalary, 0, ',', '.')]) ?></div>
            </div>
            <div class="contract-payroll-stat">
                <div class="contract-payroll-lbl"><?= Yii::t('app', 'Total / week (players)') ?></div>
                <div class="contract-payroll-v">€<?= number_format($weeklyTotal, 0, ',', '.') ?></div>
                <div class="contract-payroll-vs"><?= Yii::t('app', 'Avg. €{amount}/week', ['amount' => number_format($averageWeekly, 0, ',', '.')]) ?></div>
            </div>
        </div>
    </div>

    <?php if (empty($contracts)): ?>
        <div class="gm-card text-center py-5 text-muted-gm"><?= Yii::t('app', 'No active contracts.') ?></div>
    <?php else: ?>

        <div class="gm-card p-0 overflow-hidden">
            <div class="table-responsive">
                <table class="table-gm contract-table w-100 mb-0">
                    <thead>
                        <tr class="contract-group-row">
                            <th class="name-cell" colspan="2"></th>
                            <th colspan="2"><?= Yii::t('app', 'Identity') ?></th>
                            <th colspan="2"><?= Yii::t('app', 'Salary') ?></th>
                            <th colspan="4"><?= Yii::t('app', 'Expiry') ?></th>
                            <th colspan="2"><?= Yii::t('app', 'Renewal') ?></th>
                        </tr>
                        <tr class="contract-field-row">
                            <th class="name-cell" style="width:44px"><?= Yii::t('app', 'Pos') ?></th>
                            <th class="name-cell"><?= Yii::t('app', 'Player') ?></th>
                            <th class="text-center" style="width:36px" title="<?= Yii::t('app', 'Age') ?>"><?= Yii::t('app', 'Age') ?></th>
                            <th class="text-center" style="width:40px" title="<?= Yii::t('app', 'Overall') ?>"><?= Yii::t('app', 'Ovr') ?></th>
                            <th class="text-center" style="width:80px" title="<?= Yii::t('app', 'Monthly salary') ?>"><?= Yii::t('app', 'Sal.') ?>/<small><?= Yii::t('app', 'mo') ?></small></th>
                            <th class="text-center" style="width:90px" title="<?= Yii::t('app', 'Yearly salary (season total)') ?>"><?= Yii::t('app', 'Sal.') ?>/<small><?= Yii::t('app', 'yr') ?></small></th>
                            <th class="text-center" style="width:56px" title="<?= Yii::t('app', 'Seasons remaining') ?>"><?= Yii::t('app', 'Rem.') ?></th>
                            <th class="text-center" style="width:52px" title="<?= Yii::t('app', 'Contract expiry season') ?>"><?= Yii::t('app', 'Exp.') ?></th>
                            <th class="text-center" style="width:88px" title="<?= Yii::t('app', 'Minimum renewal salary') ?>"><?= Yii::t('app', 'Min. sal.') ?></th>
                            <th class="text-center" style="width:88px" title="<?= Yii::t('app', 'Termination fee') ?>"><?= Yii::t('app', 'Term. fee') ?></th>
                            <th style="width:280px"><?= Yii::t('app', 'Renew') ?></th>
                            <th style="width:36px"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($contracts as $contract):
                            $player       = $contract->player;
                            // Issue #78: same terms the renewal enforces, computed by the controller.
                            $rowTerms     = $terms[(int) $player->id];
                            $salaryInput  = \app\models\Contract::salaryInput($rowTerms);
                            $isCapped     = $rowTerms['reason'] === 'raise_cap';
                            $rem          = $contract->season_end - $season;
                            $expColor     = $urgencyColor($contract->season_end, $season);
                            $formId       = 'frm-renew-' . $player->id;
                            $termId       = 'frm-term-' . $player->id;
                            $termFee      = $contract->season_end <= $season ? 0 : $contract->currentTerminationFee($season);
                            // SIP-0307 lotto 2: same thresholds as $urgencyColor, extended to a row tint.
                            $rowClass     = $rem <= 0 ? 'contract-urgent-row' : ($rem === 1 ? 'contract-soon-row' : '');
                        ?>
                            <tr<?= $rowClass !== '' ? ' class="' . $rowClass . '"' : '' ?>>
                                <!-- Pos badge -->
                                <td class="name-cell contract-grp-identity">
                                    <?= UiIconHelper::renderPositionBadge((string) $player->position, true, 10, 'font-size:.62rem;padding:.14rem .34rem') ?>
                                </td>

                                <!-- Name -->
                                <td class="name-cell contract-grp-identity">
                                    <?= Html::a(Html::encode($player->name), ['/contract/view', 'player_id' => $player->id], ['class' => 'text-white text-decoration-none fw-semibold']) ?>
                                </td>

                                <!-- Age -->
                                <td class="text-center text-muted-gm contract-grp-identity"><?= $player->age ?></td>

                                <!-- OVR -->
                                <td class="text-center contract-grp-identity contract-ovr"><?= $player->getNaturalOverall() ?></td>

                                <!-- Salary -->
                                <td class="text-center contract-grp-salary">
                                    €<?= number_format(SeasonHelper::periodicWage((int) $contract->salary), 0, ',', '.') ?><span class="text-muted-gm contract-unit">/<?= Yii::t('app', 'mo') ?></span>
                                </td>
                                <td class="text-center contract-grp-salary">
                                    €<?= number_format((int) $contract->salary, 0, ',', '.') ?><span class="text-muted-gm contract-unit">/<?= Yii::t('app', 'yr') ?></span>
                                </td>

                                <!-- Seasons remaining -->
                                <td class="text-center contract-grp-expiry" style="color:<?= $expColor ?>;font-weight:<?= $rem <= 1 ? '700' : '400' ?>">
                                    <?= $rem > 0 ? $rem : '<span style="color:var(--accent-red)">—</span>' ?>
                                </td>

                                <!-- Expiry season -->
                                <td class="text-center contract-grp-expiry" style="color:<?= $expColor ?>;font-weight:700">
                                    <?= Yii::t('app', 'S') ?><?= $contract->season_end ?>
                                </td>

                                <!-- Min renewal salary -->
                                <td class="text-center contract-grp-expiry text-gold"<?= $isCapped ? ' title="' . Html::encode($capNote) . '"' : '' ?>>
                                    €<?= number_format($rowTerms['min'], 0, ',', '.') ?>
                                    <?php if ($isCapped): ?>
                                        <i class="bi bi-info-circle contract-cap-icon" aria-hidden="true"></i>
                                        <span class="visually-hidden"><?= Html::encode($capNote) ?></span>
                                    <?php endif; ?>
                                </td>

                                <!-- Termination fee -->
                                <td class="text-center contract-grp-expiry" style="color:<?= $termFee > 0 ? 'var(--accent-red)' : 'var(--text-secondary)' ?>">
                                    <?= $termFee > 0 ? '€' . number_format($termFee, 0, ',', '.') : '—' ?>
                                </td>

                                <!-- Renew form (inline compact) -->
                                <td class="contract-grp-renewal">
                                    <?= Html::beginForm(['contract/renew'], 'post', [
                                        'id'    => $formId,
                                        'class' => 'contract-mini-form',
                                    ]) ?>
                                    <input type="hidden" name="player_id" value="<?= $player->id ?>">
                                    <label class="visually-hidden" for="<?= $formId ?>-seasons"><?= Html::encode(Yii::t('app', 'Duration') . ' — ' . $player->name) ?></label>
                                    <select name="seasons" id="<?= $formId ?>-seasons" class="form-select form-select-sm bg-dark text-white border-secondary contract-mini-select">
                                        <?php foreach ([1, 2, 3, 4, 5] as $s): ?>
                                            <option value="<?= $s ?>" <?= $s === 2 ? 'selected' : '' ?>><?= Html::encode(Yii::t('app', '{n, plural, =1{# season} other{# seasons}}', ['n' => $s])) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <label class="visually-hidden" for="<?= $formId ?>-salary"><?= Html::encode(Yii::t('app', 'Salary (€/season)') . ' — ' . $player->name) ?></label>
                                    <input type="number" name="new_salary" id="<?= $formId ?>-salary"
                                        value="<?= $salaryInput['value'] ?>" min="<?= $salaryInput['min'] ?>" step="<?= $salaryInput['step'] ?>"
                                        class="form-control form-control-sm bg-dark text-white border-secondary contract-mini-input">
                                    <button type="submit" formnovalidate class="btn btn-gold btn-sm px-2 contract-mini-btn"
                                        data-gm-confirm="<?= Html::encode(Yii::t('app', 'Renew contract for') . ' ' . $player->name . '?') ?>">
                                        <?= Yii::t('app', 'Renew') ?>
                                    </button>
                                    <?= Html::endForm() ?>
                                </td>

                                <!-- Terminate button (icon only) -->
                                <td class="text-center">
                                    <?= Html::beginForm(['/contract/terminate', 'player_id' => $player->id], 'post', ['id' => $termId]) ?>
                                    <button type="submit"
                                        class="btn btn-sm btn-outline-danger px-1 py-0 contract-term-btn"
                                        title="<?= Html::encode(Yii::t('app', 'Terminate') . ($termFee > 0 ? ' · €' . number_format($termFee, 0, ',', '.') : '')) ?>"
                                        data-gm-confirm="<?= Html::encode(Yii::t('app', 'Terminate contract for {name}? Termination fee: €{amount}.', [
                                            'name'   => $player->name,
                                            'amount' => number_format($termFee, 0, ',', '.'),
                                        ])) ?>">
                                        <i class="bi bi-x-lg"></i>
                                    </button>
                                    <?= Html::endForm() ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="contract-legend">
            <span><i class="dot contract-dot-urgent"></i> <?= Yii::t('app', 'Expires this season') ?></span>
            <span><i class="dot contract-dot-soon"></i> <?= Yii::t('app', 'Expires next season') ?></span>
        </div>

        <p class="text-muted-gm small mt-3">
            <i class="bi bi-info-circle me-1"></i>
            <?= Yii::t('app', 'Market salary = skill × 500 + exp × 100. Acceptance depends on morale: ≥80% (happy), ≥85% (unhappy), ≥90% (very unhappy). Renewal grants +10 morale.') ?>
        </p>

    <?php endif; ?>
</div>