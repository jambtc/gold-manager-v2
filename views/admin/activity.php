<?php

/** @var yii\web\View $this */
/** @var array{items:array<int,array<string,mixed>>,cursor:?int,has_more:bool} $feed */
/** @var array<string,mixed> $filters */
/** @var array<int,array{id:int,name:string}> $teams */

use app\assets\AdminActivityAsset;
use app\components\AdminActivityFeedService;
use yii\helpers\Html;
use yii\helpers\Url;

AdminActivityAsset::register($this);
$this->title = Yii::t('app', 'Activity monitor');

$categoryLabels = [
    'economy' => Yii::t('app', 'Economy'),
    'market' => Yii::t('app', 'Market'),
    'staff' => Yii::t('app', 'Staff'),
    'league' => Yii::t('app', 'League'),
    'friendly' => Yii::t('app', 'Friendly'),
    'youth' => Yii::t('app', 'Youth'),
    'training' => Yii::t('app', 'Training'),
    'formation' => Yii::t('app', 'Formation'),
    'infrastructure' => Yii::t('app', 'Infrastructure'),
    'system' => Yii::t('app', 'System'),
];

// SIP-0307 lot 13: severity is a readable label, not a coloured dot without text.
$severityLabels = [
    'info' => Yii::t('app', 'Info'),
    'success' => Yii::t('app', 'Success'),
    'warning' => Yii::t('app', 'Warning'),
    'error' => Yii::t('app', 'Error'),
];

$rootOptions = [
    'id' => 'admin-activity',
    'class' => 'admin-activity',
    'data-feed-url' => Url::to(['/admin/activity-feed']),
    'data-cursor' => (string) ($feed['cursor'] ?? 0),
    'data-has-more' => $feed['has_more'] ? '1' : '0',
    'data-label-empty' => Yii::t('app', 'No activity matches current filters.'),
    'data-label-error' => Yii::t('app', 'Activity feed unavailable. Retrying...'),
    'data-label-live' => Yii::t('app', 'Live'),
    'data-label-paused' => Yii::t('app', 'Paused'),
    'data-label-pause' => Yii::t('app', 'Pause'),
    'data-label-resume' => Yii::t('app', 'Resume'),
    'data-label-open' => Yii::t('app', 'Open'),
    'data-category-labels' => json_encode($categoryLabels, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    'data-severity-labels' => json_encode($severityLabels, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
];
?>

<?= Html::beginTag('div', $rootOptions) ?>
    <header class="activity-head">
        <div>
            <h1><i class="bi bi-activity"></i> <?= Yii::t('app', 'Activity monitor') ?></h1>
            <p><?= Yii::t('app', 'Realtime operational feed across matches, market, training and club management.') ?></p>
        </div>
        <div class="activity-head-actions">
            <span id="activity-status" class="activity-status is-live">
                <span class="activity-status-dot"></span>
                <span id="activity-status-label"><?= Yii::t('app', 'Live') ?></span>
            </span>
            <button type="button" id="activity-pause" class="btn btn-outline-gold btn-sm" title="<?= Yii::t('app', 'Pause live updates') ?>">
                <i class="bi bi-pause-fill"></i>
                <span><?= Yii::t('app', 'Pause') ?></span>
            </button>
        </div>
    </header>

    <section class="activity-filters" aria-label="<?= Yii::t('app', 'Activity filters') ?>">
        <label>
            <span><?= Yii::t('app', 'Category') ?></span>
            <select id="activity-category" class="form-select form-select-sm">
                <option value=""><?= Yii::t('app', 'All categories') ?></option>
                <?php foreach (AdminActivityFeedService::CATEGORIES as $category): ?>
                    <option value="<?= Html::encode($category) ?>" <?= $filters['category'] === $category ? 'selected' : '' ?>>
                        <?= Html::encode($categoryLabels[$category] ?? $category) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>
            <span><?= Yii::t('app', 'Severity') ?></span>
            <select id="activity-severity" class="form-select form-select-sm">
                <option value=""><?= Yii::t('app', 'All severities') ?></option>
                <?php foreach (['info', 'success', 'warning', 'error'] as $severity): ?>
                    <option value="<?= $severity ?>" <?= $filters['severity'] === $severity ? 'selected' : '' ?>>
                        <?= Html::encode($severityLabels[$severity]) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>
            <span><?= Yii::t('app', 'Team') ?></span>
            <select id="activity-team" class="form-select form-select-sm">
                <option value="0"><?= Yii::t('app', 'All teams') ?></option>
                <?php foreach ($teams as $team): ?>
                    <option value="<?= (int) $team['id'] ?>" <?= (int) $filters['team_id'] === (int) $team['id'] ? 'selected' : '' ?>>
                        <?= Html::encode($team['name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </label>
        <label class="activity-search">
            <span><?= Yii::t('app', 'Search') ?></span>
            <span class="activity-search-field">
                <i class="bi bi-search"></i>
                <input id="activity-search" class="form-control form-control-sm" type="search"
                       value="<?= Html::encode((string) $filters['search']) ?>"
                       placeholder="<?= Yii::t('app', 'Team, event or detail') ?>">
            </span>
        </label>
    </section>

    <div class="activity-meta">
        <span><strong id="activity-count"><?= count($feed['items']) ?></strong> <?= Yii::t('app', 'events') ?></span>
        <span id="activity-last-update"><?= Yii::t('app', 'Updated now') ?></span>
    </div>

    <section class="activity-table-wrap">
        <table class="activity-table">
            <thead>
                <tr>
                    <th><?= Yii::t('app', 'Time') ?></th>
                    <th><?= Yii::t('app', 'Type') ?></th>
                    <th><?= Yii::t('app', 'Activity') ?></th>
                    <th><?= Yii::t('app', 'Team') ?></th>
                    <th><?= Yii::t('app', 'Source') ?></th>
                    <th><span class="visually-hidden"><?= Yii::t('app', 'Action') ?></span></th>
                </tr>
            </thead>
            <tbody id="activity-rows">
                <?php foreach ($feed['items'] as $item): ?>
                    <tr data-key="<?= Html::encode((string) $item['key']) ?>" data-created-at="<?= (int) $item['created_at'] ?>">
                        <td class="activity-time">
                            <time datetime="<?= date(DATE_ATOM, (int) $item['created_at']) ?>">
                                <?= Yii::$app->formatter->asDatetime((int) $item['created_at'], 'php:d/m H:i:s') ?>
                            </time>
                        </td>
                        <td>
                            <span class="activity-type type-<?= Html::encode((string) $item['category']) ?>">
                                <?= Html::encode((string) $item['icon']) ?>
                                <?= Html::encode($categoryLabels[$item['category']] ?? (string) $item['category']) ?>
                            </span>
                            <span class="activity-severity severity-<?= Html::encode((string) $item['severity']) ?>"><?= Html::encode($severityLabels[$item['severity']] ?? (string) $item['severity']) ?></span>
                        </td>
                        <td class="activity-copy">
                            <strong><?= Html::encode((string) $item['title']) ?></strong>
                            <?php if (!empty($item['details'])): ?>
                                <small><?= Html::encode((string) $item['details']) ?></small>
                            <?php endif; ?>
                        </td>
                        <td><?= Html::encode((string) ($item['team_name'] ?? '—')) ?></td>
                        <td><code><?= Html::encode((string) $item['source']) ?></code></td>
                        <td class="activity-link">
                            <?php if (!empty($item['link_url'])): ?>
                                <a href="<?= Html::encode((string) $item['link_url']) ?>" title="<?= Yii::t('app', 'Open') ?>">
                                    <i class="bi bi-arrow-up-right"></i>
                                </a>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <div id="activity-empty" class="activity-empty <?= $feed['items'] === [] ? '' : 'd-none' ?>">
            <i class="bi bi-inbox"></i>
            <span><?= Yii::t('app', 'No activity matches current filters.') ?></span>
        </div>
    </section>

    <div class="activity-load">
        <button type="button" id="activity-load-older"
                class="btn btn-outline-secondary btn-sm <?= $feed['has_more'] ? '' : 'd-none' ?>">
            <i class="bi bi-clock-history"></i> <?= Yii::t('app', 'Load older') ?>
        </button>
    </div>
<?= Html::endTag('div') ?>
