<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * Rivalry news used to link to /calendar/index, a route that never existed (404).
 * The generator now points to /fixture/index; this repoints the items already stored.
 */
final class m261223_130000_fix_rivalry_news_calendar_link extends Migration
{
    public function safeUp(): void
    {
        $this->update('{{%news_item}}', ['link_url' => '/fixture/index'], ['link_url' => '/calendar/index']);
    }

    public function safeDown(): void
    {
        // Irreversible on purpose: the old link was a 404, nothing worth restoring.
    }
}
