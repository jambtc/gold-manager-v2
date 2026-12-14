<?php

use yii\db\Migration;

class m260627_120000_recalculate_assists extends Migration
{
    public function safeUp()
    {
        $this->execute('UPDATE {{%player_stat}} SET assists = 0');

        $goals = $this->db->createCommand(
            'SELECT fixture_id, player_id, detail FROM {{%match_event}} WHERE type = \'goal\' AND detail IS NOT NULL'
        )->queryAll();

        $assistMap = [];
        foreach ($goals as $g) {
            $d = json_decode($g['detail'], true);
            $assistId = (int) ($d['assister_id'] ?? 0);
            $scorerId = (int) $g['player_id'];
            if ($assistId <= 0 || $assistId === $scorerId) {
                continue;
            }
            $fid = (int) $g['fixture_id'];
            $assistMap[$fid][$assistId] = ($assistMap[$fid][$assistId] ?? 0) + 1;
        }

        $updated = 0;
        foreach ($assistMap as $fid => $players) {
            foreach ($players as $pid => $count) {
                $this->db->createCommand(
                    'UPDATE {{%player_stat}} SET assists = :a WHERE fixture_id = :f AND player_id = :p',
                    [':a' => $count, ':f' => $fid, ':p' => $pid]
                )->execute();
                $updated++;
            }
        }

        echo "    > Recalculated assists for {$updated} player-fixture rows.\n";
    }

    public function safeDown()
    {
        return true;
    }
}
