<?php

declare(strict_types=1);

use yii\db\Migration;

final class m260820_140000_sip0244_scouting_market_rework extends Migration
{
    public function safeUp(): void
    {
        $need = $this->db->getTableSchema('{{%scouting_need}}', true);
        if ($need !== null && !isset($need->columns['min_ovr'])) {
            $this->addColumn('{{%scouting_need}}', 'min_ovr', $this->smallInteger()->unsigned()->notNull()->defaultValue(0)->after('position'));
        }

        if ($this->db->getTableSchema('{{%scouting_recommendation}}', true) !== null) {
            $this->update(
                '{{%scouting_recommendation}}',
                ['status' => 'archived'],
                ['status' => ['dismissed', 'expired', 'scouted']]
            );
            $this->update(
                '{{%scouting_recommendation}}',
                ['status' => 'archived'],
                ['and', ['status' => 'active'], ['<=', 'expires_at', time()]]
            );
        }
    }

    public function safeDown(): void
    {
        if ($this->db->getTableSchema('{{%scouting_recommendation}}', true) !== null) {
            $this->update('{{%scouting_recommendation}}', ['status' => 'dismissed'], ['status' => 'archived']);
        }

        $need = $this->db->getTableSchema('{{%scouting_need}}', true);
        if ($need !== null && isset($need->columns['min_ovr'])) {
            $this->dropColumn('{{%scouting_need}}', 'min_ovr');
        }
    }
}
