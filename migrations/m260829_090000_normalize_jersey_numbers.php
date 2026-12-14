<?php

declare(strict_types=1);

use yii\db\Migration;

final class m260829_090000_normalize_jersey_numbers extends Migration
{
    public function safeUp(): void
    {
        $this->update('{{%player}}', ['number' => null], ['team_id' => null]);

        $teamIds = $this->db->createCommand(
            'SELECT DISTINCT team_id FROM {{%player}} WHERE team_id IS NOT NULL ORDER BY team_id'
        )->queryColumn();

        foreach ($teamIds as $teamIdRaw) {
            $teamId = (int) $teamIdRaw;
            $players = $this->db->createCommand(
                'SELECT id, number FROM {{%player}} WHERE team_id=:team ORDER BY is_youth ASC, id ASC',
                [':team' => $teamId]
            )->queryAll();
            if (count($players) > 99) {
                throw new RuntimeException("Team {$teamId} has more than 99 players; jersey numbers cannot be normalized.");
            }

            $used = [];
            $reassign = [];
            foreach ($players as $player) {
                $number = (int) ($player['number'] ?? 0);
                if ($number >= 1 && $number <= 99 && !isset($used[$number])) {
                    $used[$number] = true;
                } else {
                    $reassign[] = (int) $player['id'];
                }
            }

            foreach ($reassign as $playerId) {
                for ($number = 1; $number <= 99; $number++) {
                    if (!isset($used[$number])) {
                        $this->update('{{%player}}', ['number' => $number], ['id' => $playerId]);
                        $used[$number] = true;
                        break;
                    }
                }
            }
        }

        $indexes = $this->db->schema->getTableIndexes('{{%player}}', true);
        if (!isset($indexes['uq-player-team-number'])) {
            $this->createIndex('uq-player-team-number', '{{%player}}', ['team_id', 'number'], true);
        }

        $this->execute(
            'ALTER TABLE {{%player}} ADD CONSTRAINT chk_player_jersey_number '
            . 'CHECK (number IS NULL OR number BETWEEN 1 AND 99)'
        );
    }

    public function safeDown(): void
    {
        $this->execute('ALTER TABLE {{%player}} DROP CONSTRAINT chk_player_jersey_number');
        $this->dropIndex('uq-player-team-number', '{{%player}}');
    }
}
