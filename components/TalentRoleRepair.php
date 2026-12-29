<?php

declare(strict_types=1);

namespace app\components;

use Yii;

/**
 * Issue #87: outfield players drew the goalkeeper-only "Reflexes" talent, which the engine
 * never reads for them. Each one becomes a primary talent of the player's role that the
 * player does not own yet, at the same level and progress (Sergio's decision, option 2).
 *
 * The choice among the role's primary talents depends on the player id, so the converted
 * players spread over them instead of all getting the first one.
 */
final class TalentRoleRepair
{
    /**
     * Talent that replaces a goalkeeper-only one, or null when the role has none left.
     *
     * @param string[] $ownedCodes talents the player already has
     */
    public static function replacementCode(string $position, int $playerId, array $ownedCodes): ?string
    {
        $catalog = PlayerAttributeHelper::talentRoleCatalog()[strtoupper(trim($position))] ?? [];
        for ($affinity = 3; $affinity >= 1; $affinity--) {
            $candidates = [];
            foreach ($catalog as $code => $codeAffinity) {
                if ((int) $codeAffinity === $affinity
                    && !in_array($code, $ownedCodes, true)
                    && PlayerAttributeHelper::talentFitsPosition($code, $position)
                ) {
                    $candidates[] = $code;
                }
            }
            if ($candidates !== []) {
                return $candidates[abs($playerId) % count($candidates)];
            }
        }

        return null;
    }

    /**
     * The talent rows to change, with the full original row and its new code (null = delete).
     *
     * @param int[]|null $onlyPlayerIds restricts the plan to these players (tests)
     * @return array<int,array<string,mixed>>
     */
    public static function plan(?array $onlyPlayerIds = null): array
    {
        $codes = PlayerAttributeHelper::GOALKEEPER_ONLY_TALENTS;
        $query = (new \yii\db\Query())
            ->select(['pt.id', 'pt.player_id', 'pt.code', 'pt.level', 'pt.progress_weeks', 'pt.progress_xp',
                'pt.created_at', 'pt.updated_at', 'p.position'])
            ->from(['pt' => '{{%player_talent}}'])
            ->innerJoin(['p' => '{{%player}}'], 'p.id = pt.player_id')
            ->where(['pt.code' => $codes])
            ->andWhere(['<>', 'p.position', 'GK'])
            ->andFilterWhere(['pt.player_id' => $onlyPlayerIds])
            ->orderBy(['pt.id' => SORT_ASC]);
        $rows = $query->all();
        if ($rows === []) {
            return [];
        }

        $owned = [];
        $ownedRows = (new \yii\db\Query())
            ->select(['player_id', 'code'])
            ->from('{{%player_talent}}')
            ->where(['player_id' => array_values(array_unique(array_map(
                static fn(array $r): int => (int) $r['player_id'],
                $rows
            )))])
            ->all();
        foreach ($ownedRows as $r) {
            $owned[(int) $r['player_id']][] = (string) $r['code'];
        }

        $plan = [];
        foreach ($rows as $row) {
            $playerId = (int) $row['player_id'];
            $newCode = self::replacementCode((string) $row['position'], $playerId, $owned[$playerId] ?? []);
            if ($newCode !== null) {
                $owned[$playerId][] = $newCode;
            }
            unset($row['position']);
            $row['new_code'] = $newCode;
            $plan[] = $row;
        }

        return $plan;
    }

    /**
     * Applies a plan. With $backupTable every original row is copied there first.
     *
     * @param array<int,array<string,mixed>> $plan
     * @return array{converted:int,removed:int}
     */
    public static function apply(array $plan, ?string $backupTable = null): array
    {
        $db = Yii::$app->db;
        $converted = 0;
        $removed = 0;
        $now = time();
        foreach ($plan as $row) {
            if ($backupTable !== null) {
                $db->createCommand()->insert($backupTable, [
                    'player_talent_id' => (int) $row['id'],
                    'player_id' => (int) $row['player_id'],
                    'code' => (string) $row['code'],
                    'level' => (int) $row['level'],
                    'progress_weeks' => (int) $row['progress_weeks'],
                    'progress_xp' => (float) $row['progress_xp'],
                    'created_at' => (int) $row['created_at'],
                    'updated_at' => (int) $row['updated_at'],
                    'new_code' => $row['new_code'],
                ])->execute();
            }
            if ($row['new_code'] === null) {
                $removed += $db->createCommand()->delete('{{%player_talent}}', ['id' => (int) $row['id']])->execute();
                continue;
            }
            $converted += $db->createCommand()->update(
                '{{%player_talent}}',
                ['code' => (string) $row['new_code'], 'updated_at' => $now],
                ['id' => (int) $row['id']]
            )->execute();
        }

        return ['converted' => $converted, 'removed' => $removed];
    }
}
