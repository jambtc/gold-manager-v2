<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var array<string,array{label:string}> $talents */
/** @var array<string,array{label:string,match:string,training:string}> $characters */

use yii\helpers\Html;

$this->title = Yii::t('app', 'Game manual');

// ── Skills (8 technical attributes) ──────────────────────────────────────────
$skills = [
    ['PO', Yii::t('app', 'Saves'),     Yii::t('app', 'Goalkeeper shot-stopping and reach.')],
    ['DF', Yii::t('app', 'Defence'),   Yii::t('app', 'Positioning, aerial and defensive duels.')],
    ['CN', Yii::t('app', 'Tackles'),   Yii::t('app', 'Tackling, ball-winning and aggression.')],
    ['PA', Yii::t('app', 'Passes'),    Yii::t('app', 'Passing accuracy and distribution.')],
    ['RG', Yii::t('app', 'Playmaker'), Yii::t('app', 'Vision, build-up and game direction.')],
    ['CR', Yii::t('app', 'Cross'),     Yii::t('app', 'Crossing and wide delivery quality.')],
    ['TC', Yii::t('app', 'Technique'), Yii::t('app', 'Ball control, dribbling and first touch.')],
    ['TR', Yii::t('app', 'Shot'),      Yii::t('app', 'Shooting power and finishing precision.')],
];

// ── Player states ────────────────────────────────────────────────────────────
$states = [
    [Yii::t('app', 'Form'),       Yii::t('app', 'Current performance level. Grown in the gym; drops with heavy match weeks.')],
    [Yii::t('app', 'Freshness'),  Yii::t('app', 'Physical energy. Recovers by resting (low gym load), drops with heavy gym training.')],
    [Yii::t('app', 'Condition'),  Yii::t('app', 'Athletic conditioning. Trained in the gym alongside form.')],
    [Yii::t('app', 'Build'),      Yii::t('app', 'Height/weight vs the role optimum. Biases which skills and talents grow faster (tall → heading/defence, agile → technique).')],
];

// ── Talent effects (in-match, SIP-0208) ──────────────────────────────────────
$talentEffects = [
    'colpo_di_testa' => Yii::t('app', 'Better aerial goals and defensive headers. Grows faster for tall players.'),
    'riflessi'       => Yii::t('app', 'Goalkeeper: more saves, especially on penalties.'),
    'finalizzazione' => Yii::t('app', 'Higher shot-to-goal conversion.'),
    'marcatura'      => Yii::t('app', 'Stronger in defensive duels and man-marking.'),
    'dribbling'      => Yii::t('app', 'Beats defenders more often. Grows faster for agile players.'),
    'velocita'       => Yii::t('app', 'More effective on counter-attacks and transitions.'),
    'creativita'     => Yii::t('app', 'Creates more dangerous chances from midfield.'),
    'visione'        => Yii::t('app', 'Better key passes and assists.'),
    'freddezza'      => Yii::t('app', 'Composure in one-on-ones and penalties.'),
    'calci_piazzati' => Yii::t('app', 'More precise free kicks and penalties.'),
];

// ── How the game works (gameplay sections) ───────────────────────────────────
// Each section: [icon, title, [[topic, explanation], ...]].
$sections = [
    [
        'bi-people-fill', Yii::t('app', 'Squad & players'), [
            [Yii::t('app', 'Role & position'), Yii::t('app', 'Each player has a natural role (GK, defence, midfield, attack). Playing out of role lowers effectiveness.')],
            [Yii::t('app', 'Overall (OVR)'), Yii::t('app', 'A summary of the eight technical skills weighted for the role. Used for quick comparison, not the whole story — talents and character matter too.')],
            [Yii::t('app', 'Age & growth'), Yii::t('app', 'Young players grow faster; peak in the mid-career; decline late. Growth also depends on training load and build.')],
            [Yii::t('app', 'Value & contract'), Yii::t('app', 'Market value follows skills, age and form. Every player has a wage and a contract length that you renew before it expires.')],
            [Yii::t('app', 'Morale'), Yii::t('app', 'Rises with wins and playing time, falls with losses and bench time. Affects match performance and renewal willingness.')],
        ],
    ],
    [
        'bi-lightning-charge-fill', Yii::t('app', 'Training'), [
            [Yii::t('app', 'Gym allocation'), Yii::t('app', 'You split each player between skill work and rest. Heavy training grows skills but burns freshness; rest recovers it.')],
            [Yii::t('app', 'Freshness'), Yii::t('app', 'A pure function of gym load: no training recovers up to +10/day, maxed-out training costs down to −10/day. Nothing else changes it.')],
            [Yii::t('app', 'Build (Corporatura)'), Yii::t('app', 'Height and weight bias which skills and talents grow faster — tall players improve heading and defence, agile players improve technique and dribbling.')],
            [Yii::t('app', 'Coach'), Yii::t('app', 'A better head coach raises the whole squad’s training yield. Assistants add focus to specific areas.')],
            [Yii::t('app', 'Injury risk'), Yii::t('app', 'Heavy gym work (above half load) can injure players; the risk grows toward maximum load and is reduced by the physio room.')],
        ],
    ],
    [
        'bi-diagram-3-fill', Yii::t('app', 'Tactics & formation'), [
            [Yii::t('app', 'Formation'), Yii::t('app', 'Pick a module (e.g. 3-5-2, 4-4-2) and place players in zones. Auto-assign fills the best XI for the module.')],
            [Yii::t('app', 'Active trained tactic'), Yii::t('app', 'Only the single tactic you select in the formation affects the match, at its trained level. Other trained tactics give no in-match bonus.')],
            [Yii::t('app', 'Style & marking'), Yii::t('app', 'Playing style (defensive ↔ offensive) and marking (zone vs man) shift the balance of the three match phases.')],
            [Yii::t('app', 'Offside trap'), Yii::t('app', 'An aggressive line can catch attackers offside but is riskier against pace and long balls.')],
        ],
    ],
    [
        'bi-clipboard2-pulse', Yii::t('app', 'What each tactic does in a match'), [
            [Yii::t('app', 'Pressing'), Yii::t('app', 'Hunts the ball high up the pitch to win more midfield battles.')],
            [Yii::t('app', 'Ball possession'), Yii::t('app', 'Controls the midfield and keeps the ball, tilting the game your way.')],
            [Yii::t('app', 'Long ball'), Yii::t('app', 'Skips the midfield to launch direct attacks — effective but less controlled.')],
            [Yii::t('app', 'Catenaccio'), Yii::t('app', 'Strongly reinforces the defence, trading attacking edge for solidity.')],
            [Yii::t('app', 'Wing play'), Yii::t('app', 'Builds attacks down the flanks, helping the attack and the midfield.')],
            [Yii::t('app', 'Central attack'), Yii::t('app', 'Concentrates attacks through the middle for a stronger central threat.')],
            [Yii::t('app', 'Man marking'), Yii::t('app', 'Assign a defender to shadow a dangerous opponent: your marker defends better and the marked player is less threatening. Zonal marking instead keeps team shape and covers space.')],
            [Yii::t('app', 'Marking cancelled'), Yii::t('app', 'If the assigned marker is substituted or sent off, the man-marking on that opponent is cancelled.')],
            [Yii::t('app', 'Trained level & coach'), Yii::t('app', 'The higher a tactic’s trained level, the stronger its effect; your coach’s style adds further nuances.')],
        ],
    ],
    [
        'bi-controller', Yii::t('app', 'Matches'), [
            [Yii::t('app', 'League fixtures'), Yii::t('app', 'Scheduled competitive games that award points and move the standings. These drive promotion, prizes and pressure.')],
            [Yii::t('app', 'Friendlies'), Yii::t('app', 'Optional matches to test tactics and give minutes to fringe or youth players, with no points at stake.')],
            [Yii::t('app', 'How a goal is decided'), Yii::t('app', 'Each attack resolves in three duels: midfield battle → attack vs defence → shot vs goalkeeper. Talents and freshness can tip any of the three.')],
            [Yii::t('app', 'Freshness in play'), Yii::t('app', 'Tired players contribute less in every phase, so rotation across a heavy week matters.')],
        ],
    ],
    [
        'bi-mortarboard-fill', Yii::t('app', 'Youth academy'), [
            [Yii::t('app', 'Youth sector'), Yii::t('app', 'Produces new prospects over time; a higher academy level yields more and better young players.')],
            [Yii::t('app', 'Promotion'), Yii::t('app', 'Promote a prospect to the senior squad once its overall and age are high enough. Too-young or too-weak players cannot be promoted yet.')],
            [Yii::t('app', 'Scouting the young'), Yii::t('app', 'Scouts estimate a prospect’s potential so you know who is worth developing.')],
        ],
    ],
    [
        'bi-building', Yii::t('app', 'Club, staff & scouts'), [
            [Yii::t('app', 'Board & objectives'), Yii::t('app', 'The board sets season goals; meeting them keeps confidence and budget healthy.')],
            [Yii::t('app', 'Staff'), Yii::t('app', 'Coaches improve training, medical staff reduce injuries, scouts widen your view of the market.')],
            [Yii::t('app', 'Scouting'), Yii::t('app', 'Assign scouts to find transfer targets; reports reveal skills, potential and asking price.')],
        ],
    ],
    [
        'bi-cash-coin', Yii::t('app', 'Economy, sponsors & bank'), [
            [Yii::t('app', 'Income & costs'), Yii::t('app', 'Money comes from prizes, tickets, sponsors and sales; it goes to wages, transfers, staff and upgrades.')],
            [Yii::t('app', 'Wages'), Yii::t('app', 'Paid every cycle. Keep a reserve — running out of cash for wages hurts morale and the board.')],
            [Yii::t('app', 'Sponsors'), Yii::t('app', 'Deals provide recurring income tied to your league level and performance.')],
            [Yii::t('app', 'Bank'), Yii::t('app', 'You can borrow for big investments, but loans carry interest and repayments that weigh on the budget.')],
        ],
    ],
    [
        'bi-bricks', Yii::t('app', 'Infrastructure'), [
            [Yii::t('app', 'Stadium'), Yii::t('app', 'A larger stadium raises matchday income; upgrades cost money and take time.')],
            [Yii::t('app', 'Training centre'), Yii::t('app', 'Higher levels increase how fast skills and talents develop.')],
            [Yii::t('app', 'Youth facilities'), Yii::t('app', 'Better facilities improve the quantity and quality of academy prospects.')],
        ],
    ],
    [
        'bi-arrow-left-right', Yii::t('app', 'Transfer market'), [
            [Yii::t('app', 'Buying'), Yii::t('app', 'Make an offer for a listed or scouted player; the selling club accepts, rejects or counters based on value and need.')],
            [Yii::t('app', 'Selling'), Yii::t('app', 'List players you don’t need to raise funds and free up wages.')],
            [Yii::t('app', 'Expiring contracts'), Yii::t('app', 'Renew key players early — a player near contract end loses value and may leave for free.')],
        ],
    ],
];
?>

<div class="container py-4" style="max-width:900px">
    <h1 class="h3 fw-black mb-1"><?= Html::encode($this->title) ?></h1>
    <p class="text-muted-gm mb-4"><?= Yii::t('app', 'What every value means: skills, player states, talents and characters.') ?></p>

    <!-- Skills -->
    <div class="gm-card mb-4">
        <h2 class="h5 fw-bold text-white mb-3"><i class="bi bi-bar-chart-steps text-gold me-2"></i><?= Yii::t('app', 'Technical skills') ?></h2>
        <div class="row g-2">
            <?php foreach ($skills as [$code, $label, $desc]): ?>
            <div class="col-md-6">
                <div class="d-flex align-items-start gap-2">
                    <span class="badge bg-dark text-gold" style="font-weight:800;min-width:2.4rem"><?= Html::encode($code) ?></span>
                    <div>
                        <div class="fw-bold text-white small"><?= Html::encode($label) ?></div>
                        <div class="text-muted-gm" style="font-size:.8rem"><?= Html::encode($desc) ?></div>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- Player states -->
    <div class="gm-card mb-4">
        <h2 class="h5 fw-bold text-white mb-3"><i class="bi bi-heart-pulse text-gold me-2"></i><?= Yii::t('app', 'Player condition') ?></h2>
        <?php foreach ($states as [$label, $desc]): ?>
        <div class="mb-2">
            <span class="fw-bold text-white small"><?= Html::encode($label) ?>:</span>
            <span class="text-muted-gm" style="font-size:.8rem"><?= Html::encode($desc) ?></span>
        </div>
        <?php endforeach; ?>
    </div>

    <!-- Talents -->
    <div class="gm-card mb-4">
        <h2 class="h5 fw-bold text-white mb-3"><i class="bi bi-stars text-gold me-2"></i><?= Yii::t('app', 'Talents') ?></h2>
        <p class="text-muted-gm mb-3" style="font-size:.8rem"><?= Yii::t('app', 'Special abilities (max 2 per player, level 1–3). They influence match actions and appear in the commentary when decisive.') ?></p>
        <div class="row g-2">
            <?php foreach ($talents as $code => $info): ?>
            <div class="col-md-6">
                <div class="d-flex align-items-start gap-2">
                    <i class="bi bi-star-fill text-gold" style="font-size:.7rem;margin-top:.25rem"></i>
                    <div>
                        <div class="fw-bold text-white small"><?= Html::encode(Yii::t('app', $info['label'])) ?></div>
                        <div class="text-muted-gm" style="font-size:.8rem"><?= Html::encode($talentEffects[$code] ?? '') ?></div>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- Characters -->
    <div class="gm-card mb-4">
        <h2 class="h5 fw-bold text-white mb-3"><i class="bi bi-person-badge text-gold me-2"></i><?= Yii::t('app', 'Characters') ?></h2>
        <p class="text-muted-gm mb-3" style="font-size:.8rem"><?= Yii::t('app', 'Each player has one personality trait affecting matches and training.') ?></p>
        <div class="row g-2">
            <?php foreach ($characters as $def): ?>
            <div class="col-md-6">
                <div style="border:1px solid rgba(255,255,255,.08);border-radius:.5rem;padding:.6rem .75rem;height:100%">
                    <div class="fw-bold text-white small mb-1"><?= Html::encode(Yii::t('app', $def['label'])) ?></div>
                    <div class="text-muted-gm" style="font-size:.78rem;line-height:1.4">
                        <span class="text-gold"><?= Yii::t('app', 'Match') ?>:</span> <?= Html::encode(Yii::t('app', $def['match'] ?? '')) ?><br>
                        <span style="color:var(--accent-green)"><?= Yii::t('app', 'Training') ?>:</span> <?= Html::encode(Yii::t('app', $def['training'] ?? '')) ?>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- How the game works -->
    <h2 class="h4 fw-black text-white mt-5 mb-3"><i class="bi bi-book-half text-gold me-2"></i><?= Yii::t('app', 'How the game works') ?></h2>
    <?php foreach ($sections as [$icon, $title, $topics]): ?>
    <div class="gm-card mb-4">
        <h3 class="h5 fw-bold text-white mb-3"><i class="bi <?= Html::encode($icon) ?> text-gold me-2"></i><?= Html::encode($title) ?></h3>
        <?php foreach ($topics as [$topic, $desc]): ?>
        <div class="mb-2">
            <span class="fw-bold text-white small"><?= Html::encode($topic) ?>:</span>
            <span class="text-muted-gm" style="font-size:.8rem"><?= Html::encode($desc) ?></span>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endforeach; ?>

    <div class="text-center">
        <?= Html::a('← ' . Yii::t('app', 'Back to home'), ['/site/index'], ['class' => 'btn btn-outline-gold btn-sm']) ?>
    </div>
</div>
