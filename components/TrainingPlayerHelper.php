<?php

declare(strict_types=1);

namespace app\components;

use app\models\Player;
use Yii;

final class TrainingPlayerHelper
{
    public const CAP = 100;
    public const GYM_CAP = 100;

    private const GYM_SCALE = 19.0 / 3.0;

    public static function gymTrainingDelta(int $allocation, float $staff, float $scale): float
    {
        $net = $allocation - 5;
        return $net >= 0
            ? ($net / 95.0) * $staff * $scale * self::GYM_SCALE
            : ($net / 5.0) * 3.0 * $scale;
    }

    public static function dailyFormDelta(int $form, int $allocation, float $staff, float $scale): float
    {
        $delta = self::gymTrainingDelta($allocation, $staff, $scale);
        return $form < 60 ? max($delta, 0.5 * $scale * self::GYM_SCALE) : $delta;
    }

    /** Growth only: decay remains independent from age. */
    public static function ageGrowthModifier(int $age): float
    {
        if ($age <= 21) {
            return 1.25;
        }
        if ($age <= 28) {
            return 1.0;
        }
        return 0.75;
    }

    /** @var string[] */
    public const GYM_FIELDS = [
        'alloc_forma',
        'alloc_cond',
    ];

    /** @var string[] */
    public const TECH_FIELDS = [
        'alloc_po',
        'alloc_df',
        'alloc_cn',
        'alloc_pa',
        'alloc_rg',
        'alloc_cr',
        'alloc_tc',
        'alloc_tr',
    ];

    /** @var string[] SIP-0313: each talent has its own independent allocation budget, not pooled with TECH_FIELDS or with each other. */
    public const TALENT_FIELDS = [
        'alloc_calci_piazzati',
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

    /** @var string[] */
    public const FIELDS = [
        'alloc_forma',
        'alloc_cond',
        'alloc_po',
        'alloc_df',
        'alloc_cn',
        'alloc_pa',
        'alloc_rg',
        'alloc_cr',
        'alloc_tc',
        'alloc_tr',
        'alloc_calci_piazzati',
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

    /** @var array<string,array<string,int>> Talent defaults (SIP-0313): each role's primary talents (TALENT_ROLE_CATALOG weight 3) default to 50, the rest to 10 — enough to grow passively, not enough to compete with a deliberate choice. Talents a role cannot own are 0 (issue #87); set pieces stays because it also trains skill_cp. */
    private const ROLE_PRESETS = [
        'GK' => [
            'alloc_forma' => 50, 'alloc_cond' => 50, 'alloc_po' => 40, 'alloc_df' => 15, 'alloc_cn' => 10,
            'alloc_pa' => 5, 'alloc_rg' => 5, 'alloc_cr' => 0, 'alloc_tc' => 15, 'alloc_tr' => 5,
            'alloc_calci_piazzati' => 10, 'alloc_creativita' => 0, 'alloc_dribbling' => 0, 'alloc_velocita' => 0,
            'alloc_visione' => 0, 'alloc_marcatura' => 0, 'alloc_riflessi' => 50, 'alloc_finalizzazione' => 0,
            'alloc_freddezza' => 0, 'alloc_colpo_di_testa' => 0,
        ],
        'DF' => [
            'alloc_forma' => 50, 'alloc_cond' => 50, 'alloc_po' => 5, 'alloc_df' => 30, 'alloc_cn' => 25,
            'alloc_pa' => 15, 'alloc_rg' => 5, 'alloc_cr' => 5, 'alloc_tc' => 5, 'alloc_tr' => 0,
            'alloc_calci_piazzati' => 10, 'alloc_creativita' => 10, 'alloc_dribbling' => 10, 'alloc_velocita' => 10,
            'alloc_visione' => 10, 'alloc_marcatura' => 50, 'alloc_riflessi' => 0, 'alloc_finalizzazione' => 10,
            'alloc_freddezza' => 10, 'alloc_colpo_di_testa' => 50,
        ],
        'MF' => [
            'alloc_forma' => 50, 'alloc_cond' => 50, 'alloc_po' => 0, 'alloc_df' => 10, 'alloc_cn' => 15,
            'alloc_pa' => 25, 'alloc_rg' => 20, 'alloc_cr' => 10, 'alloc_tc' => 10, 'alloc_tr' => 5,
            'alloc_calci_piazzati' => 10, 'alloc_creativita' => 50, 'alloc_dribbling' => 10, 'alloc_velocita' => 10,
            'alloc_visione' => 50, 'alloc_marcatura' => 10, 'alloc_riflessi' => 0, 'alloc_finalizzazione' => 10,
            'alloc_freddezza' => 10, 'alloc_colpo_di_testa' => 10,
        ],
        'WG' => [
            'alloc_forma' => 50, 'alloc_cond' => 50, 'alloc_po' => 0, 'alloc_df' => 5, 'alloc_cn' => 10,
            'alloc_pa' => 15, 'alloc_rg' => 10, 'alloc_cr' => 30, 'alloc_tc' => 20, 'alloc_tr' => 5,
            'alloc_calci_piazzati' => 10, 'alloc_creativita' => 10, 'alloc_dribbling' => 50, 'alloc_velocita' => 50,
            'alloc_visione' => 10, 'alloc_marcatura' => 10, 'alloc_riflessi' => 0, 'alloc_finalizzazione' => 10,
            'alloc_freddezza' => 10, 'alloc_colpo_di_testa' => 10,
        ],
        'FW' => [
            'alloc_forma' => 50, 'alloc_cond' => 50, 'alloc_po' => 0, 'alloc_df' => 0, 'alloc_cn' => 10,
            'alloc_pa' => 10, 'alloc_rg' => 5, 'alloc_cr' => 10, 'alloc_tc' => 10, 'alloc_tr' => 40,
            'alloc_calci_piazzati' => 10, 'alloc_creativita' => 10, 'alloc_dribbling' => 10, 'alloc_velocita' => 10,
            'alloc_visione' => 10, 'alloc_marcatura' => 10, 'alloc_riflessi' => 0, 'alloc_finalizzazione' => 50,
            'alloc_freddezza' => 50, 'alloc_colpo_di_testa' => 10,
        ],
    ];

    public static function hasTable(): bool
    {
        try {
            $schema = Yii::$app->db->schema->getTableSchema('{{%training_player}}', true);
            return $schema !== null;
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return string[] */
    public static function fields(): array
    {
        return self::FIELDS;
    }

    /** @return array<string,int> Current values used by the training forecast UI. */
    public static function currentValues(Player $player): array
    {
        return [
            'alloc_forma' => (int) $player->form,
            'alloc_cond' => (int) $player->condition,
            'alloc_po' => (int) $player->skill_po,
            'alloc_df' => (int) $player->skill_df,
            'alloc_cn' => (int) $player->skill_cn,
            'alloc_pa' => (int) $player->skill_pa,
            'alloc_rg' => (int) $player->skill_rg,
            'alloc_cr' => (int) $player->skill_cr,
            'alloc_tc' => (int) $player->skill_tc,
            'alloc_tr' => (int) $player->skill_tr,
            'alloc_calci_piazzati' => (int) $player->skill_cp,
        ];
        // Other talents (creativita, dribbling, ...) have no backing skill_* column: their
        // "current value" in the UI is the talent's own level/progress, not a 0-100 rating here.
    }

    /** @return string[] */
    public static function gymFields(): array
    {
        return self::GYM_FIELDS;
    }

    /** @return string[] */
    public static function techFields(): array
    {
        return self::TECH_FIELDS;
    }

    /** @return array<string,int> */
    public static function defaultLegacyRow(): array
    {
        return [
            'alloc_forma' => 50,
            'alloc_cond' => 50,
            'alloc_po' => 10,
            'alloc_df' => 10,
            'alloc_cn' => 10,
            'alloc_pa' => 10,
            'alloc_rg' => 10,
            'alloc_cr' => 10,
            'alloc_tc' => 10,
            'alloc_tr' => 10,
            'alloc_calci_piazzati' => 10,
            'alloc_creativita' => 10,
            'alloc_dribbling' => 10,
            'alloc_velocita' => 10,
            'alloc_visione' => 10,
            'alloc_marcatura' => 10,
            'alloc_riflessi' => 10,
            'alloc_finalizzazione' => 10,
            'alloc_freddezza' => 10,
            'alloc_colpo_di_testa' => 10,
        ];
    }

    /**
     * Balanced preset for per-player training UI.
     *
     * @return array<string,int>
     */
    public static function balancedPreset(): array
    {
        $row = [];
        foreach (self::GYM_FIELDS as $field) {
            $row[$field] = 50;
        }
        foreach (self::TECH_FIELDS as $field) {
            $row[$field] = 10;
        }
        foreach (self::TALENT_FIELDS as $field) {
            $row[$field] = 10;
        }
        return self::normalizeRow($row);
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,int>
     */
    public static function normalizeRow(array $row): array
    {
        $out = [];
        foreach (self::FIELDS as $field) {
            $out[$field] = self::normalizeValue((int) ($row[$field] ?? 0));
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $legacyRow
     * @return array<string,int>
     */
    public static function seedFromLegacy(array $legacyRow): array
    {
        $base = self::defaultLegacyRow();
        foreach (self::FIELDS as $field) {
            if (array_key_exists($field, $legacyRow)) {
                $base[$field] = self::normalizeValue((int) $legacyRow[$field]);
            }
        }
        return $base;
    }

    /** @var string[] Talent fields that also train a skill (alloc_calci_piazzati grows skill_cp): never zeroed by role. */
    public const SKILL_BACKED_TALENT_FIELDS = ['alloc_calci_piazzati'];

    /**
     * Talent fields a role cannot train (issue #87): goalkeeper-only talents for outfield
     * players, outfield talents for goalkeepers.
     *
     * @return string[]
     */
    public static function roleBlockedFields(string $position): array
    {
        $blocked = [];
        foreach (self::TALENT_FIELDS as $field) {
            if (in_array($field, self::SKILL_BACKED_TALENT_FIELDS, true)) {
                continue;
            }
            if (!PlayerAttributeHelper::talentFitsPosition(substr($field, strlen('alloc_')), $position)) {
                $blocked[] = $field;
            }
        }

        return $blocked;
    }

    /**
     * Issue #87: a player trains only the talents its role can own.
     *
     * @param array<string,int> $row
     * @return array<string,int>
     */
    public static function applyRoleLimits(array $row, string $position): array
    {
        foreach (self::roleBlockedFields($position) as $field) {
            $row[$field] = 0;
        }

        return $row;
    }

    /**
     * @return array<string,int>
     */
    public static function rolePreset(string $position): array
    {
        $preset = self::ROLE_PRESETS[strtoupper($position)] ?? self::ROLE_PRESETS['MF'];
        return self::normalizeRow($preset);
    }

    /**
     * Automatically managed players reduce gym load while tired, then resume standard training.
     *
     * @return array<string,int>
     */
    public static function automaticRolePreset(string $position, int $freshness): array
    {
        $preset = self::rolePreset($position);
        $gymAllocation = match (true) {
            $freshness < 60 => 0,
            $freshness < 75 => 15,
            $freshness < 90 => 30,
            default => 50,
        };
        $preset['alloc_forma'] = $gymAllocation;
        $preset['alloc_cond'] = $gymAllocation;

        return self::normalizeRow($preset);
    }

    /**
     * @return array<string,int>
     */
    public static function loadEffectiveRow(int $teamId, int $season, int $playerId): array
    {
        $player = Player::find()
            ->select(['position', 'is_youth'])
            ->where(['id' => $playerId, 'team_id' => $teamId])
            ->one();
        if ($player && (int) $player->is_youth === 1) {
            return self::rolePreset((string) $player->position);
        }

        $rows = self::loadTeamRows($teamId, $season);
        if (isset($rows[$playerId])) {
            return $rows[$playerId];
        }

        $legacy = Yii::$app->db->createCommand(
            'SELECT * FROM {{%training_skill}} WHERE team_id=:t AND season=:s',
            [':t' => $teamId, ':s' => $season]
        )->queryOne();

        return self::seedFromLegacy(is_array($legacy) ? $legacy : []);
    }

    /**
     * @return array<int,array<string,int>>
     */
    public static function loadTeamRows(int $teamId, int $season): array
    {
        if (!self::hasTable()) {
            return [];
        }

        $rows = Yii::$app->db->createCommand(
            'SELECT * FROM {{%training_player}} WHERE team_id=:t AND season=:s',
            [':t' => $teamId, ':s' => $season]
        )->queryAll();

        $out = [];
        foreach ($rows as $row) {
            $pid = (int) ($row['player_id'] ?? 0);
            if ($pid <= 0) {
                continue;
            }
            $out[$pid] = self::normalizeRow($row);
        }
        return $out;
    }

    /**
     * @param Player[]|null $players
     */
    public static function ensureTeamRows(int $teamId, int $season, ?array $players = null): int
    {
        if (!self::hasTable()) {
            return 0;
        }

        if ($players === null) {
            $players = Player::find()
                ->select(['id', 'position', 'team_id'])
                ->where(['team_id' => $teamId])
                ->all();
        }
        if (empty($players)) {
            return 0;
        }

        $legacy = Yii::$app->db->createCommand(
            'SELECT * FROM {{%training_skill}} WHERE team_id=:t AND season=:s',
            [':t' => $teamId, ':s' => $season]
        )->queryOne();
        $seed = self::seedFromLegacy(is_array($legacy) ? $legacy : []);
        $now = time();
        $updated = 0;

        $existingIds = Yii::$app->db->createCommand(
            'SELECT player_id FROM {{%training_player}} WHERE team_id=:t AND season=:s',
            [':t' => $teamId, ':s' => $season]
        )->queryColumn();
        $existingSet = array_flip($existingIds);

        foreach ($players as $player) {
            $pid = (int) ($player->id ?? 0);
            if ($pid <= 0 || (int) ($player->is_youth ?? 0) === 1) {
                continue;
            }
            if (isset($existingSet[$pid])) {
                continue;
            }
            $position = (string) ($player->position ?? 'MF');
            $row = array_merge([
                'team_id' => $teamId,
                'season' => $season,
                'player_id' => $pid,
                'created_at' => $now,
                'updated_at' => $now,
            ], $seed);
            if (strtoupper($position) !== 'GK') {
                $row['alloc_po'] = min($row['alloc_po'], 5);
            }
            $row = self::applyRoleLimits($row, $position);
            Yii::$app->db->createCommand()->insert('{{%training_player}}', $row)->execute();
            $updated++;
        }

        return $updated;
    }

    /**
     * @param array<string,int> $allocs
     */
    public static function saveRow(int $teamId, int $season, int $playerId, array $allocs): void
    {
        if (!self::hasTable()) {
            return;
        }
        $now = time();
        $row = [
            'team_id' => $teamId,
            'season' => $season,
            'player_id' => $playerId,
            'created_at' => $now,
            'updated_at' => $now,
        ];
        foreach (self::FIELDS as $field) {
            $row[$field] = self::normalizeValue((int) ($allocs[$field] ?? 0));
        }
        $update = $row;
        unset($update['team_id'], $update['player_id'], $update['season'], $update['created_at']);
        Yii::$app->db->createCommand()->upsert('{{%training_player}}', $row, $update)->execute();
    }

    /**
     * @param array<string,int> $allocs
     * @return int
     */
    public static function copyToSameRole(int $teamId, int $season, string $position, array $allocs): int
    {
        if (!self::hasTable()) {
            return 0;
        }
        $players = Player::find()
            ->select(['id'])
            ->where(['team_id' => $teamId, 'position' => strtoupper($position)])
            ->all();
        $count = 0;
        foreach ($players as $player) {
            self::saveRow($teamId, $season, (int) $player->id, $allocs);
            $count++;
        }
        return $count;
    }

    /**
     * @param array<string,int> $values
     * @return array<string,int>
     */
    public static function normalizeToCap(array $values, int $cap = self::CAP): array
    {
        $out = [];
        $sum = 0;
        foreach (self::FIELDS as $field) {
            $out[$field] = self::normalizeValue((int) ($values[$field] ?? 0));
            $sum += $out[$field];
        }
        if ($sum <= $cap) {
            return $out;
        }
        $ratio = $cap / max(1, $sum);
        $sum = 0;
        foreach (self::FIELDS as $field) {
            $out[$field] = self::normalizeValue((int) round($out[$field] * $ratio));
            $sum += $out[$field];
        }
        while ($sum > $cap) {
            foreach (self::FIELDS as $field) {
                if ($sum <= $cap) {
                    break;
                }
                if ($out[$field] >= 5) {
                    $out[$field] -= 5;
                    $sum -= 5;
                }
            }
        }
        return $out;
    }

    private static function normalizeValue(int $value): int
    {
        return max(0, min(100, (int) round($value / 5) * 5));
    }
}
