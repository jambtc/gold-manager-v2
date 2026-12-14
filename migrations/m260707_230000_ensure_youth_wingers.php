<?php

use yii\db\Migration;

final class m260707_230000_ensure_youth_wingers extends Migration
{
    public function safeUp(): void
    {
        $teamIds = $this->db->createCommand(
            "SELECT team_id
             FROM {{%player}}
             WHERE is_youth = 1 AND team_id IS NOT NULL
             GROUP BY team_id
             HAVING COUNT(*) >= 8 AND SUM(position = 'WG') = 0"
        )->queryColumn();

        foreach ($teamIds as $teamId) {
            $playerId = $this->db->createCommand(
                "SELECT id
                 FROM {{%player}}
                 WHERE team_id = :teamId
                   AND is_youth = 1
                   AND position IN ('MF', 'FW')
                 ORDER BY (skill_cr + skill_tc + skill_tr + skill_pa) DESC, general_skill DESC, id ASC
                 LIMIT 1",
                [':teamId' => (int) $teamId]
            )->queryScalar();

            if ($playerId) {
                $this->update('{{%player}}', ['position' => 'WG'], ['id' => (int) $playerId]);
            }
        }
    }

    public function safeDown(): void
    {
        echo "m260707_230000_ensure_youth_wingers cannot be reverted safely.\n";
    }
}
