<?php

declare(strict_types=1);

namespace app\components;

use app\models\Fixture;
use Yii;
use yii\db\Query;
use yii\helpers\Url;

/** Compact public scoreboard. IDs must come from the controller's authorized calendar scope. */
final class FixtureMatchdayService
{
    public static function snapshot(array $ids): array
    {
        $rows = (new Query())->from(['f' => Fixture::tableName()])
            ->leftJoin('{{%match_state}} s', 's.fixture_id = f.id')
            ->select(['f.id', 'f.status', 'f.match_date', 'f.home_score', 'f.away_score',
                'f.home_penalties', 'f.away_penalties', 's.phase', 's.current_minute', 's.added_minute',
                'live_home' => 's.home_score', 'live_away' => 's.away_score'])
            ->where(['f.id' => $ids])->orderBy(['f.id' => SORT_ASC])->all();
        // Observation version is not a gameplay tick sequence. Requests are serialized in the client.
        return ['version' => (int) floor(microtime(true) * 1000000), 'server_time' => time(),
            'fixtures' => array_map([self::class, 'publicRow'], $rows)];
    }

    public static function publicRow(array $row): array
    {
        $status = (int) $row['status'];
        $fixture = new Fixture(['id' => (int) $row['id'], 'status' => $status, 'match_date' => (int) $row['match_date']]);
        $live = $status === Fixture::STATUS_PLAYING;
        $phase = strtoupper((string) ($row['phase'] ?? 'NOT_STARTED'));
        $minute = (int) ($row['current_minute'] ?? 0);
        $added = (int) ($row['added_minute'] ?? 0);
        $clock = $minute . ($added > 0 ? '+' . $added : '') . "'";
        if ($phase === 'NOT_STARTED') {
            $clock = '';
        } elseif (in_array($phase, ['HALF_TIME', 'EXTRA_TIME_HALF_TIME', 'EXTRA_TIME_BREAK'], true)) {
            $clock = Yii::t('app', 'HALF TIME');
        } elseif (in_array($phase, ['SHOOTOUT', 'SHOOTOUT_WAIT'], true)) {
            $clock = Yii::t('app', 'Penalties');
        }
        $penalties = $row['home_penalties'] !== null && $row['away_penalties'] !== null
            ? Yii::t('app', 'Penalties {home}-{away}', ['home' => (int) $row['home_penalties'], 'away' => (int) $row['away_penalties']])
            : '';
        return [
            'id' => (int) $row['id'], 'status' => $status, 'match_date' => (int) $row['match_date'],
            'home_score' => $live ? (int) ($row['live_home'] ?? $row['home_score'] ?? 0) : (int) ($row['home_score'] ?? 0),
            'away_score' => $live ? (int) ($row['live_away'] ?? $row['away_score'] ?? 0) : (int) ($row['away_score'] ?? 0),
            'clock' => $live ? $clock : '', 'penalties' => $penalties,
            'open_live' => FixtureViewHelper::shouldOpenLive($fixture),
            'url' => Url::to(FixtureViewHelper::primaryMatchRoute($fixture)),
            'replay_url' => Url::to(['/fixture/replay', 'id' => (int) $row['id']]),
        ];
    }
}
