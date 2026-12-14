<?php

declare(strict_types=1);

namespace app\components;

use app\models\Staff;

final class StaffMatchProfile
{
    private const DEPARTMENTS = ['GK', 'DF', 'MF', 'FW'];

    /**
     * @return array{
     *   technical_percent:array{GK:float,DF:float,MF:float,FW:float},
     *   coach_style:string,
     *   coach_efficiency:float,
     *   gate:array{GK:float,DF:float,MF:float,FW:float}
     * }
     */
    public static function forTeamId(int $teamId): array
    {
        if ($teamId <= 0) {
            return self::fromRows([]);
        }

        return self::fromRows(Staff::find()
            ->where(['team_id' => $teamId])
            ->all());
    }

    /**
     * @param iterable<array<string,mixed>|object> $rows
     * @return array{
     *   technical_percent:array{GK:float,DF:float,MF:float,FW:float},
     *   coach_style:string,
     *   coach_efficiency:float,
     *   gate:array{GK:float,DF:float,MF:float,FW:float}
     * }
     */
    public static function fromRows(iterable $rows): array
    {
        $config = StrengthProfileV2::config()['staff'];
        $technical = array_fill_keys(self::DEPARTMENTS, 0.0);
        $coachStyle = Staff::STYLE_BALANCED;
        $coachEfficiency = 0.0;

        foreach ($rows as $row) {
            $role = (string) self::value($row, 'role', '');
            $efficiency = max(0.0, min(100.0, (float) self::value($row, 'efficiency', 0)));
            foreach (($config['technical_percent_per_efficiency'][$role] ?? []) as $department => $coefficient) {
                if (array_key_exists($department, $technical)) {
                    $technical[$department] += $efficiency * (float) $coefficient;
                }
            }

            if ($role !== Staff::ROLE_HEAD_COACH || $efficiency <= $coachEfficiency) {
                continue;
            }
            $style = (string) self::value($row, 'playing_style', Staff::STYLE_BALANCED);
            $coachStyle = array_key_exists($style, $config['coach_style_gate_at_efficiency_100'])
                ? $style
                : Staff::STYLE_BALANCED;
            $coachEfficiency = $efficiency;
        }

        $cap = (float) $config['technical_percent_cap'];
        foreach ($technical as $department => $value) {
            $technical[$department] = round(min($cap, max(0.0, $value)), 6);
        }

        $gate = [];
        $targets = $config['coach_style_gate_at_efficiency_100'][$coachStyle]
            ?? $config['coach_style_gate_at_efficiency_100'][Staff::STYLE_BALANCED];
        $efficiencyRatio = $coachEfficiency / 100.0;
        foreach (self::DEPARTMENTS as $department) {
            $target = (float) ($targets[$department] ?? 1.0);
            $gate[$department] = round(1.0 + (($target - 1.0) * $efficiencyRatio), 6);
        }

        return [
            'technical_percent' => $technical,
            'coach_style' => $coachStyle,
            'coach_efficiency' => round($coachEfficiency, 6),
            'gate' => $gate,
        ];
    }

    private static function value(array|object $row, string $key, mixed $default): mixed
    {
        if (is_array($row)) {
            return $row[$key] ?? $default;
        }
        return $row->$key ?? $default;
    }
}
