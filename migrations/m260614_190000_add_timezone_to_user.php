<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * SIP-0173 #4: per-user IANA timezone preference, used to render match
 * kickoff times and all other dates in the user's local time.
 */
class m260614_190000_add_timezone_to_user extends Migration
{
    public function safeUp(): void
    {
        if ($this->db->getTableSchema('{{%user}}', true)?->getColumn('timezone') === null) {
            $this->addColumn(
                '{{%user}}',
                'timezone',
                $this->string(40)->notNull()->defaultValue('Europe/Rome')->after('country_code')
            );
        }
    }

    public function safeDown(): void
    {
        if ($this->db->getTableSchema('{{%user}}', true)?->getColumn('timezone') !== null) {
            $this->dropColumn('{{%user}}', 'timezone');
        }
    }
}
