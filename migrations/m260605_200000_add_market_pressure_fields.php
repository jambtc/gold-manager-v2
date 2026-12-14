<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * SIP-0104: market pressure fields.
 *
 * transfer.interested_clubs  — number of rival AI clubs watching the player (display only)
 * transfer.rival_bid_amount  — current highest rival (AI) counter-bid
 * player_pool.is_flash       — marks short-window flash opportunities
 */
class m260605_200000_add_market_pressure_fields extends Migration
{
    public function safeUp(): void
    {
        $schema = $this->db->getTableSchema('{{%transfer}}');
        if ($schema && !isset($schema->columns['interested_clubs'])) {
            $this->addColumn('{{%transfer}}', 'interested_clubs', $this->tinyInteger()->unsigned()->notNull()->defaultValue(0)->after('asking_fee'));
        }
        if ($schema && !isset($schema->columns['rival_bid_amount'])) {
            $this->addColumn('{{%transfer}}', 'rival_bid_amount', $this->bigInteger()->unsigned()->null()->defaultValue(null)->after('interested_clubs'));
        }

        $poolSchema = $this->db->getTableSchema('{{%player_pool}}');
        if ($poolSchema && !isset($poolSchema->columns['is_flash'])) {
            $this->addColumn('{{%player_pool}}', 'is_flash', $this->tinyInteger(1)->notNull()->defaultValue(0)->after('expires_at'));
            $this->createIndex('idx_player_pool_flash', '{{%player_pool}}', ['is_flash', 'expires_at']);
        }
    }

    public function safeDown(): void
    {
        $this->dropColumn('{{%transfer}}', 'interested_clubs');
        $this->dropColumn('{{%transfer}}', 'rival_bid_amount');
        $this->dropIndex('idx_player_pool_flash', '{{%player_pool}}');
        $this->dropColumn('{{%player_pool}}', 'is_flash');
    }
}
