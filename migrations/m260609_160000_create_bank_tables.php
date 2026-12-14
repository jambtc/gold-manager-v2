<?php

declare(strict_types=1);

use yii\db\Migration;

class m260609_160000_create_bank_tables extends Migration
{
    public function up(): void
    {
        // ── bank catalog ────────────────────────────────────────────────
        $this->createTable('{{%bank}}', [
            'id'                          => $this->primaryKey(),
            'name'                        => $this->string(100)->notNull(),
            'type'                        => $this->string(40)->notNull(),
            'base_rate'                   => $this->decimal(5, 4)->notNull(),
            'risk_spread_min'             => $this->decimal(5, 4)->notNull()->defaultValue(0),
            'risk_spread_max'             => $this->decimal(5, 4)->notNull()->defaultValue(0),
            'max_ltv'                     => $this->decimal(4, 3)->notNull(),
            'collateral_haircut_stadium'  => $this->decimal(4, 3)->notNull()->defaultValue(0.70),
            'collateral_haircut_infra'    => $this->decimal(4, 3)->notNull()->defaultValue(0.50),
            'min_dscr'                    => $this->decimal(5, 2)->notNull()->defaultValue(1.0),
            'max_term_weeks'              => $this->integer()->notNull()->defaultValue(104),
            'origination_fee_pct'         => $this->decimal(5, 4)->notNull()->defaultValue(0.015),
            'max_loan_amount'             => $this->bigInteger()->notNull()->defaultValue(5000000),
            'is_active'                   => $this->tinyInteger()->notNull()->defaultValue(1),
            'created_at'                  => $this->integer()->notNull(),
            'updated_at'                  => $this->integer()->notNull(),
        ]);

        // ── bank_loan ───────────────────────────────────────────────────
        $this->createTable('{{%bank_loan}}', [
            'id'                    => $this->primaryKey(),
            'team_id'               => $this->integer()->notNull(),
            'bank_id'               => $this->integer()->notNull(),
            'offer_id'              => $this->integer()->null(),
            'principal'             => $this->bigInteger()->notNull(),
            'remaining_principal'   => $this->bigInteger()->notNull(),
            'nominal_annual_rate'   => $this->decimal(6, 4)->notNull(),
            'effective_annual_rate' => $this->decimal(6, 4)->notNull(),
            'origination_fee'       => $this->bigInteger()->notNull()->defaultValue(0),
            'term_weeks'            => $this->integer()->notNull(),
            'weekly_payment'        => $this->bigInteger()->notNull(),
            'installments_paid'     => $this->integer()->notNull()->defaultValue(0),
            'missed_installments'   => $this->integer()->notNull()->defaultValue(0),
            'purpose'               => $this->string(40)->null(),
            'status'                => $this->string(20)->notNull()->defaultValue('active'),
            'accepted_at'           => $this->integer()->null(),
            'closed_at'             => $this->integer()->null(),
            'defaulted_at'          => $this->integer()->null(),
            'created_at'            => $this->integer()->notNull(),
            'updated_at'            => $this->integer()->notNull(),
        ]);
        $this->createIndex('idx_bank_loan_team', '{{%bank_loan}}', ['team_id', 'status']);
        $this->createIndex('idx_bank_loan_bank', '{{%bank_loan}}', 'bank_id');

        // ── bank_loan_offer ─────────────────────────────────────────────
        $this->createTable('{{%bank_loan_offer}}', [
            'id'                    => $this->primaryKey(),
            'team_id'               => $this->integer()->notNull(),
            'bank_id'               => $this->integer()->notNull(),
            'requested_amount'      => $this->bigInteger()->notNull(),
            'approved_amount'       => $this->bigInteger()->notNull(),
            'nominal_annual_rate'   => $this->decimal(6, 4)->notNull(),
            'effective_annual_rate' => $this->decimal(6, 4)->notNull(),
            'origination_fee'       => $this->bigInteger()->notNull()->defaultValue(0),
            'term_weeks'            => $this->integer()->notNull(),
            'weekly_payment'        => $this->bigInteger()->notNull(),
            'collateral_asset_type' => $this->string(40)->null(),
            'collateral_asset_id'   => $this->integer()->null(),
            'collateral_label'      => $this->string(100)->null(),
            'collateral_value'      => $this->bigInteger()->null(),
            'ltv'                   => $this->decimal(5, 3)->null(),
            'risk_score'            => $this->integer()->notNull()->defaultValue(50),
            'purpose'               => $this->string(40)->null(),
            'status'                => $this->string(20)->notNull()->defaultValue('offered'),
            'expires_at'            => $this->integer()->null(),
            'created_at'            => $this->integer()->notNull(),
            'updated_at'            => $this->integer()->notNull(),
        ]);
        $this->createIndex('idx_bank_loan_offer_team', '{{%bank_loan_offer}}', ['team_id', 'status']);

        // ── bank_loan_collateral ────────────────────────────────────────
        $this->createTable('{{%bank_loan_collateral}}', [
            'id'                  => $this->primaryKey(),
            'loan_id'             => $this->integer()->notNull(),
            'team_id'             => $this->integer()->notNull(),
            'asset_type'          => $this->string(40)->notNull(),
            'asset_id'            => $this->integer()->notNull(),
            'asset_label'         => $this->string(100)->notNull(),
            'asset_market_value'  => $this->bigInteger()->notNull(),
            'collateral_value'    => $this->bigInteger()->notNull(),
            'ltv'                 => $this->decimal(5, 3)->notNull(),
            'status'              => $this->string(20)->notNull()->defaultValue('active'),
            'released_at'         => $this->integer()->null(),
            'created_at'          => $this->integer()->notNull(),
            'updated_at'          => $this->integer()->notNull(),
        ]);
        $this->createIndex('idx_bank_loan_collateral_loan', '{{%bank_loan_collateral}}', 'loan_id');
        $this->createIndex('idx_bank_loan_collateral_asset', '{{%bank_loan_collateral}}', ['team_id', 'asset_type', 'asset_id']);

        // ── bank_loan_installment ───────────────────────────────────────
        $this->createTable('{{%bank_loan_installment}}', [
            'id'                          => $this->primaryKey(),
            'loan_id'                     => $this->integer()->notNull(),
            'installment_number'          => $this->integer()->notNull(),
            'payment_amount'              => $this->bigInteger()->notNull(),
            'principal_amount'            => $this->bigInteger()->notNull(),
            'interest_amount'             => $this->bigInteger()->notNull(),
            'remaining_principal_after'   => $this->bigInteger()->notNull(),
            'status'                      => $this->string(20)->notNull()->defaultValue('scheduled'),
            'paid_at'                     => $this->integer()->null(),
            'created_at'                  => $this->integer()->notNull(),
            'updated_at'                  => $this->integer()->notNull(),
        ]);
        $this->createIndex('idx_bank_loan_installment_loan', '{{%bank_loan_installment}}', ['loan_id', 'installment_number']);
        $this->createIndex('idx_bank_loan_installment_status', '{{%bank_loan_installment}}', ['loan_id', 'status']);

        // ── seed 4 banks ────────────────────────────────────────────────
        $now = time();
        $banks = [
            [
                'name' => 'Banca Conservativa', 'type' => 'conservative',
                'base_rate' => 0.06, 'risk_spread_min' => 0.005, 'risk_spread_max' => 0.02,
                'max_ltv' => 0.40, 'collateral_haircut_stadium' => 0.70, 'collateral_haircut_infra' => 0.50,
                'min_dscr' => 1.5, 'max_term_weeks' => 104, 'origination_fee_pct' => 0.010,
                'max_loan_amount' => 3000000,
            ],
            [
                'name' => 'Banca Commerciale', 'type' => 'commercial',
                'base_rate' => 0.09, 'risk_spread_min' => 0.01, 'risk_spread_max' => 0.04,
                'max_ltv' => 0.60, 'collateral_haircut_stadium' => 0.70, 'collateral_haircut_infra' => 0.50,
                'min_dscr' => 1.2, 'max_term_weeks' => 156, 'origination_fee_pct' => 0.015,
                'max_loan_amount' => 5000000,
            ],
            [
                'name' => 'Finanziaria Aggressiva', 'type' => 'aggressive',
                'base_rate' => 0.15, 'risk_spread_min' => 0.02, 'risk_spread_max' => 0.08,
                'max_ltv' => 0.75, 'collateral_haircut_stadium' => 0.65, 'collateral_haircut_infra' => 0.45,
                'min_dscr' => 0.8, 'max_term_weeks' => 208, 'origination_fee_pct' => 0.025,
                'max_loan_amount' => 8000000,
            ],
            [
                'name' => 'Banca Locale', 'type' => 'local',
                'base_rate' => 0.08, 'risk_spread_min' => 0.005, 'risk_spread_max' => 0.03,
                'max_ltv' => 0.50, 'collateral_haircut_stadium' => 0.70, 'collateral_haircut_infra' => 0.50,
                'min_dscr' => 1.0, 'max_term_weeks' => 104, 'origination_fee_pct' => 0.012,
                'max_loan_amount' => 2000000,
            ],
        ];
        foreach ($banks as $b) {
            $this->insert('{{%bank}}', array_merge($b, ['is_active' => 1, 'created_at' => $now, 'updated_at' => $now]));
        }
    }

    public function down(): void
    {
        $this->dropTable('{{%bank_loan_installment}}');
        $this->dropTable('{{%bank_loan_collateral}}');
        $this->dropTable('{{%bank_loan_offer}}');
        $this->dropTable('{{%bank_loan}}');
        $this->dropTable('{{%bank}}');
    }
}
