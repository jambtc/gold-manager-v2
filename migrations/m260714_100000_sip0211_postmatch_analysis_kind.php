<?php

use yii\db\Migration;

/**
 * SIP-0211 Part A: reuse fixture_opponent_analysis for the assistant-coach
 * post-match analysis by discriminating rows with `kind`. Existing rows are the
 * pre-match opponent analysis ('opponent'); post-match rows use 'post_match'.
 */
class m260714_100000_sip0211_postmatch_analysis_kind extends Migration
{
    public function safeUp(): void
    {
        $this->addColumn('{{%fixture_opponent_analysis}}', 'kind', $this->string(16)->notNull()->defaultValue('opponent')->after('side'));
        $this->createIndex('idx_foa_fixture_kind_side', '{{%fixture_opponent_analysis}}', ['fixture_id', 'kind', 'side']);
    }

    public function safeDown(): void
    {
        $this->dropIndex('idx_foa_fixture_kind_side', '{{%fixture_opponent_analysis}}');
        $this->dropColumn('{{%fixture_opponent_analysis}}', 'kind');
    }
}
