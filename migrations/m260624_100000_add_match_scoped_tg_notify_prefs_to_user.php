<?php

declare(strict_types=1);

use yii\db\Migration;
use yii\db\Query;

class m260624_100000_add_match_scoped_tg_notify_prefs_to_user extends Migration
{
    private const MATCH_COLUMNS = [
        'tg_notify_match_league_start',
        'tg_notify_match_league_goals',
        'tg_notify_match_league_injuries',
        'tg_notify_match_league_suspensions',
        'tg_notify_match_league_results',
        'tg_notify_match_friendly_start',
        'tg_notify_match_friendly_goals',
        'tg_notify_match_friendly_injuries',
        'tg_notify_match_friendly_suspensions',
        'tg_notify_match_friendly_results',
        'tg_notify_match_youth_start',
        'tg_notify_match_youth_goals',
        'tg_notify_match_youth_injuries',
        'tg_notify_match_youth_suspensions',
        'tg_notify_match_youth_results',
    ];

    public function safeUp(): void
    {
        foreach (self::MATCH_COLUMNS as $column) {
            $this->addColumn('{{%user}}', $column, $this->tinyInteger(1)->notNull()->defaultValue(1)->after('tg_notify_match'));
        }

        $rows = (new Query())
            ->from('{{%user}}')
            ->select(['id', 'tg_notify_match'])
            ->all();

        foreach ($rows as $row) {
            $enabled = (int) ($row['tg_notify_match'] ?? 1) ? 1 : 0;
            $this->update(
                '{{%user}}',
                [
                    'tg_notify_match_league_start'      => $enabled,
                    'tg_notify_match_league_goals'      => $enabled,
                    'tg_notify_match_league_injuries'   => $enabled,
                    'tg_notify_match_league_suspensions'=> $enabled,
                    'tg_notify_match_league_results'    => $enabled,
                    'tg_notify_match_friendly_start'    => $enabled,
                    'tg_notify_match_friendly_goals'    => $enabled,
                    'tg_notify_match_friendly_injuries' => $enabled,
                    'tg_notify_match_friendly_suspensions' => $enabled,
                    'tg_notify_match_friendly_results'  => $enabled,
                    'tg_notify_match_youth_start'       => $enabled,
                    'tg_notify_match_youth_goals'       => $enabled,
                    'tg_notify_match_youth_injuries'    => $enabled,
                    'tg_notify_match_youth_suspensions' => $enabled,
                    'tg_notify_match_youth_results'     => $enabled,
                ],
                ['id' => (int) $row['id']]
            );
        }
    }

    public function safeDown(): void
    {
        foreach (array_reverse(self::MATCH_COLUMNS) as $column) {
            $this->dropColumn('{{%user}}', $column);
        }
    }
}
