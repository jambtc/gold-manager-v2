<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * SIP-0289 DEP-11.B: random extraordinary-event catalog for the 12 ClubInfrastructure
 * types other than the stadium (seat damage is DEP-10's stadium_damage_incident, a
 * separate table — this is the building-side equivalent). One row per rolled event;
 * idempotency is "only one unresolved incident per building at a time", enforced via
 * ClubInfrastructure::failure_active (reused, not a second mutex) rather than a unique
 * index here, since incidents are not tied to a single external event like a fixture_id.
 */
final class m261219_200000_create_club_infrastructure_incident_table extends Migration
{
    public function safeUp(): void
    {
        $this->createTable('{{%club_infrastructure_incident}}', [
            'id'                     => $this->primaryKey(),
            'club_infrastructure_id' => $this->integer()->notNull(),
            'team_id'                => $this->integer()->notNull(),
            'category'               => $this->string(20)->notNull(),
            'status'                 => $this->string(20)->notNull()->defaultValue('active'),
            // Snapshot of the severity roll at incident time (economy-mode cost/days,
            // before any repair_mode multiplier) — NOT re-derived from the building's
            // live maintenanceCost() later, so a level change while the incident is
            // still open can never change an already-quoted or already-paid repair.
            'base_cost'              => $this->integer()->notNull(),
            'base_days'              => $this->integer()->notNull(),
            'repair_mode'            => $this->string(20)->null(),
            'repair_cost'            => $this->integer()->null(),
            'repair_started_at'      => $this->integer()->null(),
            'repair_ends_at'         => $this->integer()->null(),
            'created_at'             => $this->integer()->notNull(),
            'updated_at'             => $this->integer()->notNull(),
        ]);

        $this->createIndex('idx_infra_incident_team', '{{%club_infrastructure_incident}}', 'team_id');
        $this->createIndex('idx_infra_incident_building', '{{%club_infrastructure_incident}}', 'club_infrastructure_id');
        $this->addForeignKey('fk_infra_incident_team', '{{%club_infrastructure_incident}}', 'team_id', '{{%team}}', 'id', 'CASCADE');
        $this->addForeignKey('fk_infra_incident_building', '{{%club_infrastructure_incident}}', 'club_infrastructure_id', '{{%club_infrastructure}}', 'id', 'CASCADE');
    }

    public function safeDown(): void
    {
        $this->dropForeignKey('fk_infra_incident_building', '{{%club_infrastructure_incident}}');
        $this->dropForeignKey('fk_infra_incident_team', '{{%club_infrastructure_incident}}');
        $this->dropTable('{{%club_infrastructure_incident}}');
    }
}
