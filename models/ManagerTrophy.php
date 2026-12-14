<?php

declare(strict_types=1);

namespace app\models;

use yii\db\ActiveRecord;

/**
 * SIP-0128: a trophy earned by a manager.
 *
 * @property int         $id
 * @property int         $user_id
 * @property string      $type
 * @property int         $season
 * @property int|null    $competition_id
 * @property int|null    $team_id
 * @property string      $description
 * @property int         $earned_at
 */
class ManagerTrophy extends ActiveRecord
{
    public const TYPE_CHAMPION             = 'champion';
    public const TYPE_PROMOTION            = 'promotion';
    public const TYPE_CROSS_SERIES_CHAMPION = 'cross_series_champion';
    public const TYPE_CROSS_SERIES_RUNNER  = 'cross_series_runner_up';
    public const TYPE_UNBEATEN_RUN         = 'unbeaten_run';
    public const TYPE_MILESTONE_WINS       = 'milestone_wins';
    public const TYPE_REPUTATION_TIER      = 'reputation_tier';
    public const TYPE_NATIONAL_CUP         = 'national_cup';
    public const TYPE_NATIONAL_CUP_RUNNER  = 'national_cup_runner_up';
    public const TYPE_CHAMPIONS_CUP        = 'champions_cup';
    public const TYPE_CHAMPIONS_CUP_RUNNER = 'champions_cup_runner_up';

    public static function tableName(): string
    {
        return '{{%manager_trophy}}';
    }

    public function rules(): array
    {
        return [
            [['user_id', 'type', 'earned_at'], 'required'],
            [['user_id', 'season', 'competition_id', 'team_id', 'earned_at'], 'integer'],
            [['type', 'description'], 'string', 'max' => 255],
        ];
    }

    /** @return array{icon:string, label:string} */
    public static function meta(string $type): array
    {
        return match ($type) {
            self::TYPE_CHAMPION              => ['icon' => '🏆', 'label' => 'League Champion'],
            self::TYPE_PROMOTION             => ['icon' => '📈', 'label' => 'Promotion'],
            self::TYPE_CROSS_SERIES_CHAMPION => ['icon' => '🥇', 'label' => 'Champions Playoff Winner'],
            self::TYPE_CROSS_SERIES_RUNNER   => ['icon' => '🥈', 'label' => 'Champions Playoff Runner-Up'],
            self::TYPE_UNBEATEN_RUN          => ['icon' => '🔥', 'label' => 'Unbeaten Run'],
            self::TYPE_MILESTONE_WINS        => ['icon' => '⭐', 'label' => 'Wins Milestone'],
            self::TYPE_REPUTATION_TIER       => ['icon' => '🌟', 'label' => 'Reputation Milestone'],
            self::TYPE_NATIONAL_CUP          => ['icon' => '🏆', 'label' => 'National Cup Winner'],
            self::TYPE_NATIONAL_CUP_RUNNER   => ['icon' => '🥈', 'label' => 'National Cup Runner-Up'],
            self::TYPE_CHAMPIONS_CUP         => ['icon' => '🏆', 'label' => 'Champions Cup Winner'],
            self::TYPE_CHAMPIONS_CUP_RUNNER  => ['icon' => '🥈', 'label' => 'Champions Cup Runner-Up'],
            default                          => ['icon' => '🏅', 'label' => $type],
        };
    }
}
