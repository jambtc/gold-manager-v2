<?php

declare(strict_types=1);

/**
 * "Eventi" card: goals, substitutions and cards, server-rendered.
 *
 * @var array       $eventsSheet  ['home' => [...], 'away' => [...]] from ScorerSheetService::buildEventsFromEvents
 * @var string|null $userSide
 * @var bool|null   $bare  true = no card shell (inside a panel that is already a card)
 */

use yii\helpers\Html;

$userSide = $userSide ?? null;
$bare = !empty($bare);
$home = $eventsSheet['home'] ?? [];
$away = $eventsSheet['away'] ?? [];

$icons = [
    'goal' => '<i class="bi bi-record-circle-fill gm-ev-icon gm-ev-goal" aria-hidden="true"></i>',
    'substitution' => '<i class="bi bi-arrow-left-right gm-ev-icon gm-ev-sub" aria-hidden="true"></i>',
    'yellow_card' => '<span class="gm-ev-card gm-ev-card-yellow" aria-hidden="true"></span>',
    'red_card' => '<span class="gm-ev-card gm-ev-card-red" aria-hidden="true"></span>',
];

$renderEvent = static function (array $e) use ($icons): string {
    $icon = $icons[$e['type']] ?? '<i class="bi bi-dot gm-ev-icon" aria-hidden="true"></i>';
    switch ($e['type']) {
        case 'goal':
            $text = Html::encode($e['player_name']);
            if (!empty($e['is_penalty'])) {
                $text .= ' <span style="font-size:.62rem;opacity:.7">(R)</span>';
            }
            break;
        case 'substitution':
            $text = Html::encode($e['out_name']) . ' ↔ ' . Html::encode($e['in_name']);
            break;
        case 'yellow_card':
        case 'red_card':
            $text = Html::encode($e['player_name']);
            break;
        default:
            $text = '';
    }
    return '<div style="font-size:.78rem;padding:.1rem 0">' . $icon . ' ' . $text
        . ' <span style="color:var(--text-secondary)">' . \app\components\MatchClock::format((int) $e['minute'], (int) ($e['added_minute'] ?? 0)) . "'" . '</span></div>';
};

$homeColor = $userSide === 'home' ? 'var(--gold)' : '#94a3b8';
$awayColor = $userSide === 'away' ? 'var(--gold)' : '#94a3b8';
?>
<div class="<?= $bare ? 'gm-match-events' : 'gm-card flex-shrink-0' ?>" id="match-events-card">
    <h6 class="text-white fw-bold mb-2" style="font-size:.8rem">
        <i class="bi bi-list-ol text-gold me-1"></i><?= Yii::t('app', 'Events') ?>
    </h6>
    <div id="match-events-sheet" class="gm-scorer-sheet">
        <?php if (empty($home) && empty($away)): ?>
            <div class="text-muted-gm text-center py-2" style="font-size:.78rem"><?= Yii::t('app', 'No events') ?></div>
        <?php else: ?>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:.5rem">
                <div style="text-align:left;color:<?= $homeColor ?>">
                    <?php foreach ($home as $e): ?><?= $renderEvent($e) ?><?php endforeach; ?>
                </div>
                <div style="text-align:right;color:<?= $awayColor ?>">
                    <?php foreach ($away as $e): ?><?= $renderEvent($e) ?><?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>
    </div>
</div>
