<?php

declare(strict_types=1);

use yii\db\Migration;

final class m260725_120000_fix_dynamic_commentary_team_tokens extends Migration
{
    public function safeUp(): void
    {
        $this->execute(
            "UPDATE {{%commentary_template}}
             SET text = REPLACE(text, '{home_team}', '{attacking_team}')
             WHERE event_type IN ('midfield_duel', 'attack_attempt')
               AND text LIKE '%{home_team}%'"
        );
    }

    public function safeDown(): void
    {
        $this->execute(
            "UPDATE {{%commentary_template}}
             SET text = REPLACE(text, '{attacking_team}', '{home_team}')
             WHERE event_type IN ('midfield_duel', 'attack_attempt')
               AND text LIKE '%{attacking_team}%'"
        );
    }
}
