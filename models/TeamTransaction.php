<?php

declare(strict_types=1);

namespace app\models;

use yii\db\ActiveRecord;

/**
 * Bugfix E2: a single budget/academy_budget movement (income or expense), with a real timestamp.
 *
 * @property int    $id
 * @property int    $team_id
 * @property string $wallet
 * @property string $category
 * @property int    $amount       positive = income, negative = expense
 * @property string $description
 * @property int    $created_at
 *
 * @property Team|null $team
 */
class TeamTransaction extends ActiveRecord
{
    public const WALLET_BUDGET  = 'budget';
    public const WALLET_ACADEMY = 'academy_budget';

    public const CAT_WAGES                = 'wages'; // legacy/aggregate, no longer written (see CAT_PLAYER_WAGES / CAT_STAFF_WAGES)
    public const CAT_PLAYER_WAGES         = 'player_wages';
    public const CAT_STAFF_WAGES          = 'staff_wages';
    public const CAT_MATCH_REVENUE        = 'match_revenue';
    public const CAT_SPONSOR_INSTALLMENT  = 'sponsor_installment';
    public const CAT_TV_RIGHTS           = 'tv_rights';
    public const CAT_SPONSOR_BONUS        = 'sponsor_bonus';
    public const CAT_SPONSOR_PENALTY      = 'sponsor_penalty';
    public const CAT_TRANSFER_FEE         = 'transfer_fee';
    public const CAT_MARKET_PLAYER        = 'market_player';
    public const CAT_MARKET_STAFF         = 'market_staff';
    public const CAT_CONTRACT_TERMINATION = 'contract_termination';
    public const CAT_STAFF_TERMINATION    = 'staff_termination';
    public const CAT_STADIUM_UPGRADE      = 'stadium_upgrade';
    public const CAT_STADIUM_RENAME       = 'stadium_rename';
    public const CAT_INFRASTRUCTURE       = 'infrastructure';
    public const CAT_MAINTENANCE          = 'maintenance';
    public const CAT_LOAN_DISBURSEMENT    = 'loan_disbursement';
    public const CAT_LOAN_INSTALLMENT     = 'loan_installment';
    public const CAT_ACADEMY_FUNDING      = 'academy_funding';
    public const CAT_ACADEMY_SCOUTING     = 'academy_scouting';
    public const CAT_ACADEMY_SIGNING      = 'academy_signing';
    public const CAT_SEASON_GRANT         = 'season_grant';
    public const CAT_DAILY_MISSION        = 'daily_mission';
    public const CAT_WEEKLY_MISSION       = 'weekly_mission';
    public const CAT_STREAK_REWARD        = 'streak_reward';
    public const CAT_SEASON_PRIZE         = 'season_prize';       // SIP-0224: league position prize
    public const CAT_ACHIEVEMENT_REWARD   = 'achievement_reward'; // SIP-0224: achievement money reward
    public const CAT_CUP_PRIZE            = 'cup_prize';
    public const CAT_STADIUM_AMENITY_REVENUE = 'stadium_amenity_revenue'; // SIP-0279
    public const CAT_FORECLOSURE_SALE     = 'foreclosure_sale';   // SIP-0318
    public const CAT_BOARD_MANDATE        = 'board_mandate';      // issue #39: board bonus/penalty

    public static function tableName(): string
    {
        return '{{%team_transaction}}';
    }

    public function rules(): array
    {
        return [
            [['team_id', 'category', 'amount', 'created_at'], 'required'],
            [['team_id', 'amount', 'created_at'], 'integer'],
            [['wallet', 'category'], 'string', 'max' => 40],
            [['description'], 'string', 'max' => 255],
        ];
    }

    public function getTeam()
    {
        return $this->hasOne(Team::class, ['id' => 'team_id']);
    }

    /**
     * Records a budget/academy_budget movement with a real timestamp.
     * No-op for zero-amount movements.
     * @throws \RuntimeException if a persistence hook rejects the movement.
     */
    public static function log(
        int $teamId,
        string $category,
        int $amount,
        string $description = '',
        string $wallet = self::WALLET_BUDGET,
        ?int $createdAt = null
    ): void {
        if ($amount === 0) {
            return;
        }

        $tx = new self();
        $tx->team_id     = $teamId;
        $tx->wallet      = $wallet;
        $tx->category    = $category;
        $tx->amount      = $amount;
        $tx->description = $description;
        $tx->created_at  = $createdAt ?? time();
        if (!$tx->save(false)) {
            throw new \RuntimeException('Unable to persist financial transaction.');
        }
    }

    /** Issue #83: signed euro amount, sign before the symbol ("+€1.200", "−€20.064"). */
    public static function formatAmount(int $amount): string
    {
        return ($amount < 0 ? '−' : '+') . '€' . number_format(abs($amount), 0, ',', '.');
    }

    /** @return array{icon:string, label:string} */
    public static function meta(string $category): array
    {
        return match ($category) {
            self::CAT_WAGES                => ['icon' => '💼', 'label' => 'Wages'],
            self::CAT_PLAYER_WAGES          => ['icon' => '💼', 'label' => 'Player wages'],
            self::CAT_STAFF_WAGES           => ['icon' => '🧑‍💼', 'label' => 'Staff wages'],
            self::CAT_MATCH_REVENUE         => ['icon' => '🎟️', 'label' => 'Match revenue'],
            self::CAT_SPONSOR_INSTALLMENT   => ['icon' => '🤝', 'label' => 'Sponsor installment'],
            self::CAT_TV_RIGHTS            => ['icon' => '📺', 'label' => 'TV Rights'],
            self::CAT_SPONSOR_BONUS         => ['icon' => '🤝', 'label' => 'Sponsor bonus'],
            self::CAT_SPONSOR_PENALTY       => ['icon' => '⚠️', 'label' => 'Sponsor penalty'],
            self::CAT_TRANSFER_FEE          => ['icon' => '🔁', 'label' => 'Transfer'],
            self::CAT_MARKET_PLAYER         => ['icon' => '🛒', 'label' => 'Player market'],
            self::CAT_MARKET_STAFF          => ['icon' => '🛒', 'label' => 'Staff market'],
            self::CAT_CONTRACT_TERMINATION  => ['icon' => '📄', 'label' => 'Contract termination'],
            self::CAT_STAFF_TERMINATION     => ['icon' => '📄', 'label' => 'Staff termination'],
            self::CAT_STADIUM_UPGRADE       => ['icon' => '🏟️', 'label' => 'Stadium upgrade'],
            self::CAT_STADIUM_RENAME        => ['icon' => '🏷️', 'label' => 'Stadium rename'],
            self::CAT_INFRASTRUCTURE        => ['icon' => '🏗️', 'label' => 'Infrastructure'],
            self::CAT_MAINTENANCE           => ['icon' => '🔧', 'label' => 'Maintenance'],
            self::CAT_LOAN_DISBURSEMENT     => ['icon' => '🏦', 'label' => 'Loan disbursement'],
            self::CAT_LOAN_INSTALLMENT      => ['icon' => '🏦', 'label' => 'Loan installment'],
            self::CAT_FORECLOSURE_SALE      => ['icon' => '🔨', 'label' => 'Foreclosed asset sale'],
            self::CAT_BOARD_MANDATE         => ['icon' => '🏛️', 'label' => 'Board objective'],
            self::CAT_ACADEMY_FUNDING       => ['icon' => '🎓', 'label' => 'Academy funding'],
            self::CAT_ACADEMY_SCOUTING      => ['icon' => '🔭', 'label' => 'Academy scouting'],
            self::CAT_ACADEMY_SIGNING       => ['icon' => '🎓', 'label' => 'Academy signing'],
            self::CAT_SEASON_GRANT          => ['icon' => '🏆', 'label' => 'Season grant'],
            self::CAT_DAILY_MISSION         => ['icon' => '🎯', 'label' => 'Daily mission'],
            self::CAT_WEEKLY_MISSION        => ['icon' => '🎯', 'label' => 'Weekly mission'],
            self::CAT_STREAK_REWARD         => ['icon' => '🔥', 'label' => 'Mission streak'],
            self::CAT_SEASON_PRIZE          => ['icon' => '🏆', 'label' => 'League prize'],
            self::CAT_ACHIEVEMENT_REWARD    => ['icon' => '🏅', 'label' => 'Achievement reward'],
            self::CAT_CUP_PRIZE              => ['icon' => '🏆', 'label' => 'Cup prize'],
            self::CAT_STADIUM_AMENITY_REVENUE => ['icon' => '🅿️', 'label' => 'Stadium amenity revenue'],
            default                          => ['icon' => '💶', 'label' => $category],
        };
    }
}
