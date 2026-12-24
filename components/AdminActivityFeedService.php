<?php

declare(strict_types=1);

namespace app\components;

use app\models\NewsItem;
use app\models\TeamTransaction;
use Throwable;
use Yii;
use yii\db\Expression;
use yii\db\Query;

/**
 * Read model that merges canonical activity sources for the admin monitor.
 */
final class AdminActivityFeedService
{
    public const CATEGORIES = [
        'economy', 'market', 'staff', 'league', 'friendly', 'youth',
        'training', 'formation', 'infrastructure', 'system',
    ];

    private const SIGNIFICANT_MATCH_EVENTS = [
        'kickoff', 'goal', 'yellow_card', 'red_card', 'injury', 'substitution',
        'tactic_change', 'effort_change', 'half_time', 'second_half_start', 'full_time',
    ];

    /** @var array{category:string,team_id:int,search:string} */
    private array $sourceFilters = ['category' => '', 'team_id' => 0, 'search' => ''];

    /**
     * @param array<string,mixed> $filters
     * @return array{items:array<int,array<string,mixed>>,cursor:?int,has_more:bool}
     */
    public function fetch(array $filters = []): array
    {
        $limit = max(20, min(200, (int) ($filters['limit'] ?? 100)));
        $sourceLimit = min(500, $limit * 3);
        $after = max(0, (int) ($filters['after'] ?? 0));
        $before = max(0, (int) ($filters['before'] ?? 0));
        $this->sourceFilters = [
            'category' => (string) ($filters['category'] ?? ''),
            'team_id' => max(0, (int) ($filters['team_id'] ?? 0)),
            'search' => trim((string) ($filters['search'] ?? '')),
        ];

        $items = [];
        foreach ([
            fn(): array => $this->auditRows($sourceLimit, $after, $before),
            fn(): array => $this->transactionRows($sourceLimit, $after, $before),
            fn(): array => $this->newsRows($sourceLimit, $after, $before),
            fn(): array => $this->matchRows($sourceLimit, $after, $before),
            fn(): array => $this->trainingRows($sourceLimit, $after, $before),
            fn(): array => $this->formationRows($sourceLimit, $after, $before),
            fn(): array => $this->orchestratorRows($sourceLimit, $after, $before),
        ] as $reader) {
            try {
                array_push($items, ...$reader());
            } catch (Throwable $e) {
                Yii::warning('Admin activity source skipped: ' . $e->getMessage(), __METHOD__);
            }
        }

        $category = (string) ($filters['category'] ?? '');
        $severity = (string) ($filters['severity'] ?? '');
        $teamId = max(0, (int) ($filters['team_id'] ?? 0));
        $search = mb_strtolower(trim((string) ($filters['search'] ?? '')));

        $items = array_values(array_filter($items, static function (array $item) use ($category, $severity, $teamId, $search): bool {
            if ($category !== '' && ($item['category'] ?? '') !== $category) {
                return false;
            }
            if ($severity !== '' && ($item['severity'] ?? '') !== $severity) {
                return false;
            }
            if ($teamId > 0 && (int) ($item['team_id'] ?? 0) !== $teamId) {
                return false;
            }
            if ($search !== '') {
                $haystack = mb_strtolower(implode(' ', [
                    (string) ($item['title'] ?? ''),
                    (string) ($item['details'] ?? ''),
                    (string) ($item['team_name'] ?? ''),
                    (string) ($item['event_type'] ?? ''),
                ]));
                if (!str_contains($haystack, $search)) {
                    return false;
                }
            }
            return true;
        }));

        usort($items, static fn(array $a, array $b): int =>
            [(int) $b['created_at'], (string) $b['key']] <=> [(int) $a['created_at'], (string) $a['key']]
        );

        $hasMore = count($items) > $limit;
        $items = array_slice($items, 0, $limit);
        $cursor = $items === [] ? null : max(array_column($items, 'created_at'));

        return ['items' => $items, 'cursor' => $cursor, 'has_more' => $hasMore];
    }

    public static function transactionCategory(string $category): string
    {
        return match ($category) {
            TeamTransaction::CAT_TRANSFER_FEE,
            TeamTransaction::CAT_MARKET_PLAYER,
            TeamTransaction::CAT_CONTRACT_TERMINATION => 'market',
            TeamTransaction::CAT_MARKET_STAFF,
            TeamTransaction::CAT_STAFF_TERMINATION,
            TeamTransaction::CAT_STAFF_WAGES => 'staff',
            TeamTransaction::CAT_STADIUM_UPGRADE,
            TeamTransaction::CAT_STADIUM_RENAME,
            TeamTransaction::CAT_INFRASTRUCTURE,
            TeamTransaction::CAT_MAINTENANCE => 'infrastructure',
            default => 'economy',
        };
    }

    public static function matchCategory(string $competitionType): string
    {
        return match (strtolower($competitionType)) {
            'friendly', 'admin_test' => 'friendly',
            'youth' => 'youth',
            default => 'league',
        };
    }

    public static function isSignificantMatchEvent(string $type): bool
    {
        return in_array($type, self::SIGNIFICANT_MATCH_EVENTS, true);
    }

    public static function orchestratorSeverity(string $status): string
    {
        return match ($status) {
            'ok', 'completed', 'done' => 'success',
            'failed', 'error' => 'error',
            'running', 'pending' => 'info',
            default => 'warning',
        };
    }

    public static function newsCategory(string $category): string
    {
        return match ($category) {
            NewsItem::CAT_TRANSFER => 'market',
            NewsItem::CAT_STAFF => 'staff',
            NewsItem::CAT_FRIENDLY => 'friendly',
            NewsItem::CAT_FINANCE => 'economy',
            default => 'system',
        };
    }

    public static function canExposeNews(string $category): bool
    {
        return $category !== NewsItem::CAT_MESSAGE;
    }

    /** @return array<int,array<string,mixed>> */
    private function auditRows(int $limit, int $after, int $before): array
    {
        if (!$this->hasTable('{{%admin_activity_log}}')) {
            return [];
        }
        $query = (new Query())
            ->select(['a.*', 'team_name' => 't.name'])
            ->from(['a' => '{{%admin_activity_log}}'])
            ->leftJoin(['t' => '{{%team}}'], 't.id = a.team_id')
            ->orderBy(['a.created_at' => SORT_DESC, 'a.id' => SORT_DESC])
            ->limit($limit);
        if ($this->sourceFilters['category'] !== '') {
            $query->andWhere(['a.category' => $this->sourceFilters['category']]);
        }
        if ($this->sourceFilters['team_id'] > 0) {
            $query->andWhere(['a.team_id' => $this->sourceFilters['team_id']]);
        }
        if ($this->sourceFilters['search'] !== '') {
            $query->andWhere(['or',
                ['like', 'a.title', $this->sourceFilters['search']],
                ['like', 'a.details', $this->sourceFilters['search']],
                ['like', 't.name', $this->sourceFilters['search']],
            ]);
        }
        $this->applyTime($query, 'a.created_at', $after, $before);

        return array_map(fn(array $row): array => $this->item([
            'key' => 'audit:' . $row['id'],
            'created_at' => $row['created_at'],
            'category' => $row['category'],
            'event_type' => $row['event_type'],
            'severity' => $row['severity'],
            'source' => $row['source'],
            'title' => $row['title'],
            'details' => $row['details'],
            'team_id' => $row['team_id'],
            'team_name' => $row['team_name'],
            'fixture_id' => $row['fixture_id'],
            'link_url' => $this->contextLink($row['fixture_id'], $row['team_id']),
            'icon' => $this->categoryIcon((string) $row['category']),
        ]), $query->all());
    }

    /** @return array<int,array<string,mixed>> */
    private function transactionRows(int $limit, int $after, int $before): array
    {
        $categories = $this->transactionCategoriesFor($this->sourceFilters['category']);
        if ($categories === []) {
            return [];
        }
        $query = (new Query())
            ->select(['tt.*', 'team_name' => 't.name'])
            ->from(['tt' => '{{%team_transaction}}'])
            ->leftJoin(['t' => '{{%team}}'], 't.id = tt.team_id')
            ->orderBy(['tt.created_at' => SORT_DESC, 'tt.id' => SORT_DESC])
            ->limit($limit);
        if ($categories !== null) {
            $query->andWhere(['tt.category' => $categories]);
        }
        if ($this->sourceFilters['team_id'] > 0) {
            $query->andWhere(['tt.team_id' => $this->sourceFilters['team_id']]);
        }
        if ($this->sourceFilters['search'] !== '') {
            $query->andWhere(['or',
                ['like', 'tt.description', $this->sourceFilters['search']],
                ['like', 'tt.category', $this->sourceFilters['search']],
                ['like', 't.name', $this->sourceFilters['search']],
            ]);
        }
        $this->applyTime($query, 'tt.created_at', $after, $before);

        return array_map(function (array $row): array {
            $category = self::transactionCategory((string) $row['category']);
            $amount = (int) $row['amount'];
            $meta = TeamTransaction::meta((string) $row['category']);
            return $this->item([
                'key' => 'transaction:' . $row['id'],
                'created_at' => $row['created_at'],
                'category' => $category,
                'event_type' => $row['category'],
                'severity' => $amount >= 0 ? 'success' : 'info',
                'source' => 'team_transaction',
                'title' => Yii::t('app', '{label}: {amount}', [
                    'label' => Yii::t('app', (string) $meta['label']),
                    'amount' => Yii::$app->formatter->asCurrency($amount, 'EUR'),
                ]),
                'details' => $row['description'],
                'team_id' => $row['team_id'],
                'team_name' => $row['team_name'],
                'link_url' => '/economy/index',
                'icon' => (string) $meta['icon'],
            ]);
        }, $query->all());
    }

    /** @return array<int,array<string,mixed>> */
    private function newsRows(int $limit, int $after, int $before): array
    {
        $newsCategories = $this->newsCategoriesFor($this->sourceFilters['category']);
        if ($newsCategories === []) {
            return [];
        }
        $query = (new Query())
            ->select(['n.*', 'team_id' => 't.id', 'team_name' => 't.name'])
            ->from(['n' => '{{%news_item}}'])
            ->leftJoin(['t' => '{{%team}}'], 't.user_id = n.user_id')
            ->where(['<>', 'n.category', NewsItem::CAT_MESSAGE])
            ->orderBy(['n.created_at' => SORT_DESC, 'n.id' => SORT_DESC])
            ->limit($limit);
        if ($newsCategories !== null) {
            $query->andWhere(['n.category' => $newsCategories]);
        }
        if ($this->sourceFilters['team_id'] > 0) {
            $query->andWhere(['t.id' => $this->sourceFilters['team_id']]);
        }
        if ($this->sourceFilters['search'] !== '') {
            $query->andWhere(['or',
                ['like', 'n.title', $this->sourceFilters['search']],
                ['like', 'n.body', $this->sourceFilters['search']],
                ['like', 't.name', $this->sourceFilters['search']],
            ]);
        }
        $this->applyTime($query, 'n.created_at', $after, $before);

        return array_map(function (array $row): array {
            $category = self::newsCategory((string) $row['category']);
            return $this->item([
                'key' => 'news:' . $row['id'],
                'created_at' => $row['created_at'],
                'category' => $category,
                'event_type' => $row['category'],
                'severity' => (int) $row['priority'] >= 2 ? 'warning' : 'info',
                'source' => 'news_item',
                'title' => $row['title'],
                'details' => $row['body'],
                'team_id' => $row['team_id'],
                'team_name' => $row['team_name'],
                'link_url' => $this->safeLocalLink((string) ($row['link_url'] ?? '')),
                'icon' => $row['icon'] ?: $this->categoryIcon($category),
            ]);
        }, $query->all());
    }

    /** @return array<int,array<string,mixed>> */
    private function matchRows(int $limit, int $after, int $before): array
    {
        if (!in_array($this->sourceFilters['category'], ['', 'league', 'friendly', 'youth'], true)) {
            return [];
        }
        if (!$this->hasColumn('{{%match_event}}', 'created_at')) {
            return [];
        }
        $query = (new Query())
            ->select([
                'me.*', 'competition_type' => 'c.type', 'fixture_status' => 'f.status',
                'home_team_id' => 'f.home_team_id', 'away_team_id' => 'f.away_team_id',
                'home_name' => 'ht.name', 'away_name' => 'at.name',
            ])
            ->from(['me' => '{{%match_event}}'])
            ->innerJoin(['f' => '{{%fixture}}'], 'f.id = me.fixture_id')
            ->innerJoin(['c' => '{{%competition}}'], 'c.id = f.competition_id')
            ->leftJoin(['ht' => '{{%team}}'], 'ht.id = f.home_team_id')
            ->leftJoin(['at' => '{{%team}}'], 'at.id = f.away_team_id')
            ->where(['me.type' => self::SIGNIFICANT_MATCH_EVENTS])
            ->orderBy(['me.created_at' => SORT_DESC, 'me.id' => SORT_DESC])
            ->limit($limit);
        if ($this->sourceFilters['team_id'] === 0) {
            // Without a team filter the optimizer starts from competition and sorts every event
            // of the season; reading match_event newest-first stops after $limit rows.
            $query->selectOption = 'STRAIGHT_JOIN';
        }
        if ($this->sourceFilters['category'] === 'friendly') {
            $query->andWhere(['c.type' => ['friendly', 'admin_test']]);
        } elseif ($this->sourceFilters['category'] === 'youth') {
            $query->andWhere(['c.type' => 'youth']);
        } elseif ($this->sourceFilters['category'] === 'league') {
            $query->andWhere(['c.type' => 'league']);
        }
        if ($this->sourceFilters['team_id'] > 0) {
            $teamId = $this->sourceFilters['team_id'];
            $query->andWhere(['or', ['f.home_team_id' => $teamId], ['f.away_team_id' => $teamId]]);
        }
        if ($this->sourceFilters['search'] !== '') {
            $query->andWhere(['or',
                ['like', 'ht.name', $this->sourceFilters['search']],
                ['like', 'at.name', $this->sourceFilters['search']],
                ['like', 'me.type', $this->sourceFilters['search']],
                ['like', 'me.detail', $this->sourceFilters['search']],
            ]);
        }
        $this->applyTime($query, 'me.created_at', $after, $before);

        return array_map(function (array $row): array {
            $category = self::matchCategory((string) $row['competition_type']);
            $side = (string) $row['team_side'];
            $teamId = $side === 'away' ? (int) $row['away_team_id'] : (int) $row['home_team_id'];
            $teamName = $side === 'away' ? (string) $row['away_name'] : (string) $row['home_name'];
            if ($this->sourceFilters['team_id'] > 0) {
                $teamId = $this->sourceFilters['team_id'];
                $teamName = $teamId === (int) $row['away_team_id']
                    ? (string) $row['away_name']
                    : (string) $row['home_name'];
            }
            $detail = $this->matchDetail((string) ($row['detail'] ?? ''));
            return $this->item([
                'key' => 'match:' . $row['id'],
                'created_at' => $row['created_at'],
                'category' => $category,
                'event_type' => $row['type'],
                'severity' => in_array($row['type'], ['goal', 'full_time'], true) ? 'success'
                    : (in_array($row['type'], ['red_card', 'injury'], true) ? 'warning' : 'info'),
                'source' => 'match_event',
                'title' => Yii::t('app', '{home} vs {away} · {event} · {minute}\'', [
                    'home' => $row['home_name'],
                    'away' => $row['away_name'],
                    'event' => Yii::t('app', $this->matchEventLabel((string) $row['type'])),
                    'minute' => (int) $row['minute'],
                ]),
                'details' => $detail,
                'team_id' => $teamId,
                'team_name' => $teamName,
                'fixture_id' => $row['fixture_id'],
                'link_url' => (int) $row['fixture_status'] === 1
                    ? '/fixture/live?id=' . (int) $row['fixture_id']
                    : '/fixture/view?id=' . (int) $row['fixture_id'],
                'icon' => $this->matchIcon((string) $row['type']),
            ]);
        }, $query->all());
    }

    /** @return array<int,array<string,mixed>> */
    private function trainingRows(int $limit, int $after, int $before): array
    {
        if (!in_array($this->sourceFilters['category'], ['', 'training'], true)) {
            return [];
        }
        $groups = $this->latestTrainingGroups($limit, $after, $before);
        if ($groups === []) {
            return [];
        }
        $query = (new Query())
            ->select([
                'source_id' => 'MAX(ts.id)', 'created_at' => 'MAX(ts.created_at)',
                'team_id' => 'ts.team_id', 'team_name' => 't.name',
                'snapshot_date' => 'ts.snapshot_date', 'players' => 'COUNT(DISTINCT ts.player_id)',
            ])
            ->from(['ts' => '{{%training_snapshot}}'])
            ->leftJoin(['t' => '{{%team}}'], 't.id = ts.team_id')
            ->where(['in', ['ts.team_id', 'ts.snapshot_date'], $groups])
            ->groupBy(['ts.team_id', 'ts.snapshot_date', 't.name'])
            ->orderBy(['created_at' => SORT_DESC, 'source_id' => SORT_DESC])
            ->limit($limit);
        if ($this->sourceFilters['team_id'] > 0) {
            $query->andWhere(['ts.team_id' => $this->sourceFilters['team_id']]);
        }
        if ($this->sourceFilters['search'] !== '') {
            $query->andWhere(['like', 't.name', $this->sourceFilters['search']]);
        }
        // HAVING must compare the group's newest row: a bare ts.created_at is not in scope there.
        $this->applyTime($query, 'MAX(ts.created_at)', $after, $before, true);

        return array_map(fn(array $row): array => $this->item([
            'key' => 'training:' . $row['team_id'] . ':' . $row['snapshot_date'],
            'created_at' => $row['created_at'],
            'category' => 'training',
            'event_type' => 'daily_training_completed',
            'severity' => 'success',
            'source' => 'training_snapshot',
            'title' => Yii::t('app', 'Daily training completed for {team}', ['team' => $row['team_name']]),
            'details' => Yii::t('app', '{count} player snapshots recorded.', ['count' => (int) $row['players']]),
            'team_id' => $row['team_id'],
            'team_name' => $row['team_name'],
            'link_url' => '/training/index',
            'icon' => '🏋',
        ]), $query->all());
    }

    /**
     * Newest (team, day) training groups, read newest-first through the created_at index
     * instead of grouping the whole snapshot table. A group's newest row is its MAX(created_at),
     * so the first $limit distinct groups met are the newest ones.
     *
     * @return array<int,array{'ts.team_id':int,'ts.snapshot_date':string}>
     */
    private function latestTrainingGroups(int $limit, int $after, int $before): array
    {
        $teamIds = null;
        if ($this->sourceFilters['team_id'] > 0) {
            $teamIds = [$this->sourceFilters['team_id']];
        }
        if ($this->sourceFilters['search'] !== '') {
            // Training rows match a search only by team name: resolve the teams once.
            $named = array_map('intval', (new Query())
                ->select('id')
                ->from('{{%team}}')
                ->where(['like', 'name', $this->sourceFilters['search']])
                ->column());
            $teamIds = $teamIds === null ? $named : array_values(array_intersect($teamIds, $named));
        }
        if ($teamIds === []) {
            return [];
        }
        // A few teams are read faster through the (team_id, snapshot_date) index.
        $narrow = $teamIds !== null && count($teamIds) <= 20;

        $batch = 5000;
        $groups = [];
        $cursor = null;
        while (count($groups) < $limit) {
            $query = (new Query())
                ->select(['ts.id', 'ts.team_id', 'ts.snapshot_date', 'ts.created_at'])
                ->from($narrow
                    ? ['ts' => '{{%training_snapshot}}']
                    : $this->tableWithIndex('{{%training_snapshot}}', 'ts', 'idx-training_snapshot-created_at-id'))
                ->orderBy(['ts.created_at' => SORT_DESC, 'ts.id' => SORT_DESC])
                ->limit($batch);
            if ($teamIds !== null) {
                $query->andWhere(['ts.team_id' => $teamIds]);
            }
            $this->applyTime($query, 'ts.created_at', $after, $before);
            if ($cursor !== null) {
                $query->andWhere(['or',
                    ['<', 'ts.created_at', $cursor[0]],
                    ['and', ['ts.created_at' => $cursor[0]], ['<', 'ts.id', $cursor[1]]],
                ]);
            }
            $rows = $query->all();
            foreach ($rows as $row) {
                $key = $row['team_id'] . '|' . $row['snapshot_date'];
                if (!isset($groups[$key]) && count($groups) < $limit) {
                    $groups[$key] = ['ts.team_id' => (int) $row['team_id'], 'ts.snapshot_date' => (string) $row['snapshot_date']];
                }
            }
            if (count($rows) < $batch) {
                break;
            }
            $last = end($rows);
            $cursor = [(int) $last['created_at'], (int) $last['id']];
        }

        return array_values($groups);
    }

    /** @return array<int,array<string,mixed>> */
    private function formationRows(int $limit, int $after, int $before): array
    {
        if (!in_array($this->sourceFilters['category'], ['', 'formation'], true)) {
            return [];
        }
        $query = (new Query())
            ->select(['f.*', 'team_name' => 't.name'])
            ->from($this->tableWithIndex('{{%formation}}', 'f', 'idx-formation-updated_at-id'))
            ->leftJoin(['t' => '{{%team}}'], 't.id = f.team_id')
            ->orderBy(['f.updated_at' => SORT_DESC, 'f.id' => SORT_DESC])
            ->limit($limit);
        if ($this->hasTable('{{%admin_activity_log}}')) {
            $query->andWhere(new Expression(
                'NOT EXISTS (
                    SELECT 1 FROM {{%admin_activity_log}} aal
                    WHERE aal.source_id = f.id
                      AND aal.category = \'formation\'
                      AND ABS(aal.created_at - f.updated_at) <= 2
                )'
            ));
        }
        if ($this->sourceFilters['team_id'] > 0) {
            $query->andWhere(['f.team_id' => $this->sourceFilters['team_id']]);
        }
        if ($this->sourceFilters['search'] !== '') {
            $query->andWhere(['or',
                ['like', 'f.name', $this->sourceFilters['search']],
                ['like', 't.name', $this->sourceFilters['search']],
            ]);
        }
        $this->applyTime($query, 'f.updated_at', $after, $before);

        return array_map(fn(array $row): array => $this->item([
            'key' => 'formation-state:' . $row['id'] . ':' . $row['updated_at'],
            'created_at' => $row['updated_at'],
            'category' => 'formation',
            'event_type' => 'formation_state_updated',
            'severity' => 'info',
            'source' => 'formation',
            'title' => Yii::t('app', 'Lineup updated for {team}', ['team' => $row['team_name']]),
            'details' => (string) $row['name'],
            'team_id' => $row['team_id'],
            'team_name' => $row['team_name'],
            'link_url' => '/formation/view',
            'icon' => '📋',
        ]), $query->all());
    }

    /** @return array<int,array<string,mixed>> */
    private function orchestratorRows(int $limit, int $after, int $before): array
    {
        if (!in_array($this->sourceFilters['category'], ['', 'system'], true)) {
            return [];
        }
        // Latest run of each job, read through the (job_name, id) index: a handful of ids,
        // so the main query can walk started_at newest-first instead of sorting every run.
        $latestIds = array_map('intval', (new Query())
            ->select(['latest_id' => 'MAX(id)'])
            ->from('{{%orchestrator_run}}')
            ->groupBy('job_name')
            ->column());
        $keep = ['not in', 'r.status', ['ok', 'completed', 'done']];
        $query = (new Query())
            // A text search filters most runs out: walking started_at would read the whole table.
            ->from($this->sourceFilters['search'] !== ''
                ? ['r' => '{{%orchestrator_run}}']
                : $this->tableWithIndex('{{%orchestrator_run}}', 'r', 'idx-orchestrator_run-started_at-id'))
            // Successful minute-level jobs would otherwise hide every gameplay event.
            // Keep every failure plus the latest successful state for each job.
            ->where($latestIds === [] ? $keep : ['or', $keep, ['r.id' => $latestIds]])
            ->orderBy(['r.started_at' => SORT_DESC, 'r.id' => SORT_DESC])
            ->limit($limit);
        if ($this->sourceFilters['search'] !== '') {
            $query->andWhere(['or',
                ['like', 'r.job_name', $this->sourceFilters['search']],
                ['like', 'r.error_text', $this->sourceFilters['search']],
            ]);
        }
        $this->applyTime($query, 'r.started_at', $after, $before);

        return array_map(fn(array $row): array => $this->item([
            'key' => 'orchestrator:' . $row['id'],
            'created_at' => $row['finished_at'] ?: $row['started_at'],
            'category' => 'system',
            'event_type' => $row['job_name'],
            'severity' => self::orchestratorSeverity((string) $row['status']),
            'source' => 'orchestrator_run',
            'title' => Yii::t('app', 'Orchestrator job {job}: {status}', [
                'job' => $row['job_name'],
                'status' => $row['status'],
            ]),
            'details' => $row['error_text'],
            'link_url' => '/admin/orchestrator',
            'icon' => '⚙',
        ]), $query->all());
    }

    /**
     * The optimizer prefers a full scan plus filesort on these large tables even with LIMIT;
     * the hinted (sort column, id) index lets it read newest-first and stop early.
     */
    private function tableWithIndex(string $table, string $alias, string $index): Expression
    {
        return new Expression($table . ' ' . $alias . ' FORCE INDEX ([[' . $index . ']])');
    }

    private function applyTime(Query $query, string $column, int $after, int $before, bool $having = false): void
    {
        $method = $having ? 'andHaving' : 'andWhere';
        if ($after > 0) {
            $query->$method(['>=', $column, $after]);
        }
        if ($before > 0) {
            $query->$method(['<', $column, $before]);
        }
    }

    /** @param array<string,mixed> $item @return array<string,mixed> */
    private function item(array $item): array
    {
        return array_merge([
            'key' => '',
            'created_at' => time(),
            'category' => 'system',
            'event_type' => '',
            'severity' => 'info',
            'source' => '',
            'title' => '',
            'details' => null,
            'team_id' => null,
            'team_name' => null,
            'fixture_id' => null,
            'link_url' => null,
            'icon' => '•',
        ], $item);
    }

    private function hasTable(string $table): bool
    {
        return Yii::$app->db->schema->getTableSchema($table, true) !== null;
    }

    private function hasColumn(string $table, string $column): bool
    {
        $schema = Yii::$app->db->schema->getTableSchema($table, true);
        return $schema !== null && isset($schema->columns[$column]);
    }

    private function safeLocalLink(string $link): ?string
    {
        return str_starts_with($link, '/') && !str_starts_with($link, '//') ? mb_substr($link, 0, 500) : null;
    }

    /** @param mixed $fixtureId @param mixed $teamId */
    private function contextLink($fixtureId, $teamId): ?string
    {
        if ((int) $fixtureId > 0) {
            return '/fixture/view?id=' . (int) $fixtureId;
        }
        return (int) $teamId > 0 ? '/club/' . (int) $teamId : null;
    }

    private function matchDetail(string $detail): ?string
    {
        if ($detail === '') {
            return null;
        }
        $decoded = json_decode($detail, true);
        if (!is_array($decoded)) {
            return mb_substr(strip_tags($detail), 0, 1000);
        }
        foreach (['description', 'commentary', 'message'] as $key) {
            if (isset($decoded[$key]) && is_string($decoded[$key])) {
                return mb_substr(strip_tags($decoded[$key]), 0, 1000);
            }
        }
        return null;
    }

    private function matchEventLabel(string $type): string
    {
        return match ($type) {
            'kickoff' => 'Kick-off',
            'goal' => 'Goal',
            'yellow_card' => 'Yellow card',
            'red_card' => 'Red card',
            'injury' => 'Injury',
            'substitution' => 'Substitution',
            'tactic_change' => 'Tactical change',
            'effort_change' => 'Effort change',
            'half_time' => 'Half time',
            'second_half_start' => 'Second half',
            'full_time' => 'Full time',
            default => $type,
        };
    }

    private function matchIcon(string $type): string
    {
        return match ($type) {
            'goal' => '⚽',
            'yellow_card' => '🟨',
            'red_card' => '🟥',
            'injury' => '✚',
            'substitution' => '↔',
            'full_time' => '🏁',
            default => '◉',
        };
    }

    private function categoryIcon(string $category): string
    {
        return match ($category) {
            'economy' => '€',
            'market' => '↔',
            'staff' => '♟',
            'league' => '🏆',
            'friendly' => '🤝',
            'youth' => '🎓',
            'training' => '🏋',
            'formation' => '📋',
            'infrastructure' => '🏗',
            default => '⚙',
        };
    }

    /** @return string[]|null null means all categories */
    private function transactionCategoriesFor(string $category): ?array
    {
        if ($category === '') {
            return null;
        }
        $all = [
            TeamTransaction::CAT_WAGES, TeamTransaction::CAT_PLAYER_WAGES,
            TeamTransaction::CAT_STAFF_WAGES, TeamTransaction::CAT_MATCH_REVENUE,
            TeamTransaction::CAT_SPONSOR_INSTALLMENT, TeamTransaction::CAT_TV_RIGHTS,
            TeamTransaction::CAT_SPONSOR_BONUS, TeamTransaction::CAT_SPONSOR_PENALTY,
            TeamTransaction::CAT_TRANSFER_FEE, TeamTransaction::CAT_MARKET_PLAYER,
            TeamTransaction::CAT_MARKET_STAFF, TeamTransaction::CAT_CONTRACT_TERMINATION,
            TeamTransaction::CAT_STAFF_TERMINATION, TeamTransaction::CAT_STADIUM_UPGRADE,
            TeamTransaction::CAT_STADIUM_RENAME, TeamTransaction::CAT_INFRASTRUCTURE,
            TeamTransaction::CAT_MAINTENANCE, TeamTransaction::CAT_LOAN_DISBURSEMENT,
            TeamTransaction::CAT_LOAN_INSTALLMENT, TeamTransaction::CAT_ACADEMY_FUNDING,
            TeamTransaction::CAT_ACADEMY_SCOUTING, TeamTransaction::CAT_ACADEMY_SIGNING,
            TeamTransaction::CAT_SEASON_GRANT, TeamTransaction::CAT_DAILY_MISSION,
            TeamTransaction::CAT_WEEKLY_MISSION, TeamTransaction::CAT_STREAK_REWARD,
        ];
        return array_values(array_filter($all, static fn(string $item): bool =>
            self::transactionCategory($item) === $category
        ));
    }

    /** @return string[]|null null means all categories */
    private function newsCategoriesFor(string $category): ?array
    {
        if ($category === '') {
            return null;
        }
        $all = [
            NewsItem::CAT_TRANSFER, NewsItem::CAT_MATCH, NewsItem::CAT_STAFF,
            NewsItem::CAT_INJURY, NewsItem::CAT_DISCIPLINE, NewsItem::CAT_FINANCE,
            NewsItem::CAT_FRIENDLY, NewsItem::CAT_SYSTEM,
        ];
        return array_values(array_filter($all, static fn(string $item): bool =>
            self::newsCategory($item) === $category
        ));
    }
}
