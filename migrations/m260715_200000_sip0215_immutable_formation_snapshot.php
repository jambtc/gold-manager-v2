<?php

use yii\db\Migration;

/**
 * SIP-0215: immutable formation snapshot per fixture.
 *
 * match_state.{home,away}_formation_id used to point at the team's LIVE formation
 * row. autoAssign() deletes and recreates the slots of that same row, so a CPU
 * formation refresh running while a match was live rewrote the XI mid-match
 * (observed on fixture 5283: away formation rewritten 95s after kickoff).
 *
 * At kickoff the engine now copies the formation (row + slots) into a snapshot
 * row flagged `is_snapshot = 1`, and match_state points at that copy. The copy is
 * never touched by autoAssign, so the live XI is stable; it also keeps the match
 * report/replay showing the lineup that actually played.
 *
 * Snapshots are is_active = 0 (so `is_active = 1` lookups skip them) and carry
 * snapshot_fixture_id for traceability/cleanup.
 */
class m260715_200000_sip0215_immutable_formation_snapshot extends Migration
{
    public function safeUp(): void
    {
        $this->addColumn('{{%formation}}', 'is_snapshot', $this->tinyInteger(1)->notNull()->defaultValue(0)->after('is_youth'));
        $this->addColumn('{{%formation}}', 'snapshot_fixture_id', $this->integer()->null()->after('is_snapshot'));
        $this->createIndex('idx_formation_snapshot', '{{%formation}}', ['snapshot_fixture_id', 'is_snapshot']);
        $this->createIndex('idx_formation_team_snapshot', '{{%formation}}', ['team_id', 'is_snapshot']);
    }

    public function safeDown(): void
    {
        $this->dropIndex('idx_formation_team_snapshot', '{{%formation}}');
        $this->dropIndex('idx_formation_snapshot', '{{%formation}}');
        $this->dropColumn('{{%formation}}', 'snapshot_fixture_id');
        $this->dropColumn('{{%formation}}', 'is_snapshot');
    }
}
