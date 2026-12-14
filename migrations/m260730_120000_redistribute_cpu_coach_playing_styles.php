<?php

use yii\db\Migration;

class m260730_120000_redistribute_cpu_coach_playing_styles extends Migration
{
    public function safeUp()
    {
        $this->execute("
            UPDATE {{%staff}} s
            INNER JOIN {{%team}} t ON t.id = s.team_id
            SET s.playing_style = CASE
                WHEN MOD((s.id * 37) + (s.team_id * 17), 100) < 18 THEN 'defensive'
                WHEN MOD((s.id * 37) + (s.team_id * 17), 100) < 34 THEN 'balanced'
                WHEN MOD((s.id * 37) + (s.team_id * 17), 100) < 52 THEN 'offensive'
                WHEN MOD((s.id * 37) + (s.team_id * 17), 100) < 66 THEN 'wing_play'
                WHEN MOD((s.id * 37) + (s.team_id * 17), 100) < 80 THEN 'tactical'
                WHEN MOD((s.id * 37) + (s.team_id * 17), 100) < 90 THEN 'counter_attack'
                ELSE 'pressing_master'
            END
            WHERE t.is_cpu = 1
              AND s.role = 'head_coach'
        ");
    }

    public function safeDown()
    {
        echo "CPU coach playing styles cannot be restored deterministically.\n";
        return false;
    }
}
