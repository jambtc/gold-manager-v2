<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * SIP-0313: each talent trains from its own dedicated, individually-capped
 * allocation field instead of sharing a pool with base skills or other talents.
 */
final class m261223_120000_add_talent_training_fields_to_training_player extends Migration
{
    private const FIELDS = [
        'alloc_creativita',
        'alloc_dribbling',
        'alloc_velocita',
        'alloc_visione',
        'alloc_marcatura',
        'alloc_riflessi',
        'alloc_finalizzazione',
        'alloc_freddezza',
        'alloc_colpo_di_testa',
    ];

    public function safeUp(): void
    {
        $after = 'alloc_calci_piazzati';
        foreach (self::FIELDS as $field) {
            $this->addColumn(
                '{{%training_player}}',
                $field,
                $this->tinyInteger()->notNull()->defaultValue(10)->after($after)
            );
            $after = $field;
        }
    }

    public function safeDown(): void
    {
        foreach (array_reverse(self::FIELDS) as $field) {
            $this->dropColumn('{{%training_player}}', $field);
        }
    }
}
