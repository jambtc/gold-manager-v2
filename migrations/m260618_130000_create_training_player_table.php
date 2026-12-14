<?php

declare(strict_types=1);

use yii\db\Migration;

final class m260618_130000_create_training_player_table extends Migration
{
    public function safeUp(): void
    {
        $this->createTable('{{%training_player}}', [
            'id' => $this->primaryKey(),
            'team_id' => $this->integer()->notNull(),
            'player_id' => $this->integer()->notNull(),
            'season' => $this->integer()->notNull(),
            'alloc_forma' => $this->tinyInteger()->notNull()->defaultValue(10),
            'alloc_cond' => $this->tinyInteger()->notNull()->defaultValue(10),
            'alloc_po' => $this->tinyInteger()->notNull()->defaultValue(5),
            'alloc_df' => $this->tinyInteger()->notNull()->defaultValue(10),
            'alloc_cn' => $this->tinyInteger()->notNull()->defaultValue(10),
            'alloc_pa' => $this->tinyInteger()->notNull()->defaultValue(10),
            'alloc_rg' => $this->tinyInteger()->notNull()->defaultValue(10),
            'alloc_cr' => $this->tinyInteger()->notNull()->defaultValue(10),
            'alloc_tc' => $this->tinyInteger()->notNull()->defaultValue(10),
            'alloc_tr' => $this->tinyInteger()->notNull()->defaultValue(5),
            'alloc_calci_piazzati' => $this->tinyInteger()->notNull()->defaultValue(10),
            'created_at' => $this->integer()->notNull()->defaultValue(0),
            'updated_at' => $this->integer()->notNull()->defaultValue(0),
        ]);

        $this->createIndex(
            'uidx_training_player_team_player_season',
            '{{%training_player}}',
            ['team_id', 'player_id', 'season'],
            true
        );
        $this->createIndex('idx_training_player_team_season', '{{%training_player}}', ['team_id', 'season']);
        $this->createIndex('idx_training_player_player', '{{%training_player}}', ['player_id']);
        $this->addForeignKey(
            'fk_training_player_team',
            '{{%training_player}}',
            'team_id',
            '{{%team}}',
            'id',
            'CASCADE',
            'CASCADE'
        );
        $this->addForeignKey(
            'fk_training_player_player',
            '{{%training_player}}',
            'player_id',
            '{{%player}}',
            'id',
            'CASCADE',
            'CASCADE'
        );

        $season = (int) $this->db->createCommand('SELECT MIN(season) FROM {{%competition}}')->queryScalar() ?: 1;
        $now = time();
        $teamRows = $this->db->createCommand('SELECT * FROM {{%training_skill}} WHERE season = :s', [':s' => $season])->queryAll();
        $players = $this->db->createCommand('SELECT id, team_id, position FROM {{%player}} WHERE team_id IS NOT NULL')->queryAll();
        $playerByTeam = [];
        foreach ($players as $player) {
            $teamId = (int) ($player['team_id'] ?? 0);
            if ($teamId <= 0) {
                continue;
            }
            $playerByTeam[$teamId][] = $player;
        }

        foreach ($playerByTeam as $teamId => $rows) {
            $legacy = null;
            foreach ($teamRows as $teamRow) {
                if ((int) ($teamRow['team_id'] ?? 0) === $teamId) {
                    $legacy = $teamRow;
                    break;
                }
            }
            $seed = [
                'alloc_forma' => (int) ($legacy['alloc_forma'] ?? 10),
                'alloc_cond' => (int) ($legacy['alloc_cond'] ?? 10),
                'alloc_po' => (int) ($legacy['alloc_po'] ?? 5),
                'alloc_df' => (int) ($legacy['alloc_df'] ?? 10),
                'alloc_cn' => (int) ($legacy['alloc_cn'] ?? 10),
                'alloc_pa' => (int) ($legacy['alloc_pa'] ?? 10),
                'alloc_rg' => (int) ($legacy['alloc_rg'] ?? 10),
                'alloc_cr' => (int) ($legacy['alloc_cr'] ?? 10),
                'alloc_tc' => (int) ($legacy['alloc_tc'] ?? 10),
                'alloc_tr' => (int) ($legacy['alloc_tr'] ?? 5),
                'alloc_calci_piazzati' => (int) ($legacy['alloc_calci_piazzati'] ?? 10),
            ];

            foreach ($rows as $row) {
                $playerId = (int) ($row['id'] ?? 0);
                if ($playerId <= 0) {
                    continue;
                }
                $this->upsert('{{%training_player}}', [
                    'team_id' => $teamId,
                    'player_id' => $playerId,
                    'season' => $season,
                    'created_at' => $now,
                    'updated_at' => $now,
                ] + $seed, [
                    'team_id' => $teamId,
                    'player_id' => $playerId,
                    'season' => $season,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function safeDown(): void
    {
        $this->dropForeignKey('fk_training_player_player', '{{%training_player}}');
        $this->dropForeignKey('fk_training_player_team', '{{%training_player}}');
        $this->dropTable('{{%training_player}}');
    }
}
