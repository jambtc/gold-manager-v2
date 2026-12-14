<?php

declare(strict_types=1);

namespace app\models;

use Yii;
use yii\behaviors\TimestampBehavior;
use yii\db\ActiveRecord;

/**
 * SIP-0150: Board mandate for a team's season objective.
 *
 * @property int    $id
 * @property int    $team_id
 * @property int    $competition_id
 * @property int    $season
 * @property string $objective      top3|top5|avoid_relegation|champion
 * @property int    $budget_bonus
 * @property int    $penalty_pct
 * @property string $status         active|met|failed
 * @property int    $created_at
 * @property int    $updated_at
 */
class BoardMandate extends ActiveRecord
{
    public const OBJ_CHAMPION         = 'champion';
    public const OBJ_TOP3             = 'top3';
    public const OBJ_TOP5             = 'top5';
    public const OBJ_AVOID_RELEGATION = 'avoid_relegation';

    public const STATUS_ACTIVE = 'active';
    public const STATUS_MET    = 'met';
    public const STATUS_FAILED = 'failed';

    public static function tableName(): string
    {
        return '{{%board_mandate}}';
    }

    public function behaviors(): array
    {
        return [
            TimestampBehavior::class,
        ];
    }

    public function rules(): array
    {
        return [
            [['team_id', 'competition_id', 'season', 'objective', 'created_at', 'updated_at'], 'required'],
            [['team_id', 'competition_id', 'season', 'budget_bonus', 'created_at', 'updated_at'], 'integer'],
            [['penalty_pct'], 'integer', 'min' => 0, 'max' => 100],
            [['objective'], 'in', 'range' => [self::OBJ_CHAMPION, self::OBJ_TOP3, self::OBJ_TOP5, self::OBJ_AVOID_RELEGATION]],
            [['status'], 'in', 'range' => [self::STATUS_ACTIVE, self::STATUS_MET, self::STATUS_FAILED]],
        ];
    }

    public function objectiveLabel(): string
    {
        return match ($this->objective) {
            self::OBJ_CHAMPION         => Yii::t('app', 'Win the championship'),
            self::OBJ_TOP3             => Yii::t('app', 'Finish in the top 3'),
            self::OBJ_TOP5             => Yii::t('app', 'Finish in the top 5'),
            self::OBJ_AVOID_RELEGATION => Yii::t('app', 'Avoid relegation'),
            default                    => $this->objective,
        };
    }

    /** Minimum position that satisfies this objective (given $totalTeams for relegation). */
    public function isAchieved(int $finalPosition, int $totalTeams = 16): bool
    {
        return match ($this->objective) {
            self::OBJ_CHAMPION         => $finalPosition === 1,
            self::OBJ_TOP3             => $finalPosition <= 3,
            self::OBJ_TOP5             => $finalPosition <= 5,
            self::OBJ_AVOID_RELEGATION => $finalPosition <= ($totalTeams - 3),
            default                    => false,
        };
    }
}
