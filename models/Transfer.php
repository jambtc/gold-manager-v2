<?php

declare(strict_types=1);

namespace app\models;

use yii\behaviors\TimestampBehavior;
use yii\db\ActiveRecord;
use app\components\TransferNotificationService;
use app\models\TeamTransaction;

/**
 * @property int      $id
 * @property int      $player_id
 * @property int|null $from_team_id
 * @property int|null $to_team_id
 * @property int|null $offered_by_team
 * @property int      $fee
 * @property int|null $asking_fee
 * @property int      $interested_clubs   SIP-0104: AI rival interest count (0-5)
 * @property int|null $rival_bid_amount   SIP-0104: highest rival AI counter-bid
 * @property int      $proposed_salary
 * @property string   $status          listed|bid_made|accepted|rejected|completed|cancelled
 * @property string   $transfer_type   sale|loan|free
 * @property int|null $loan_return_season
 * @property int|null $loan_ends_at       Unix ts when loan expires (SIP-0078)
 * @property int      $listed_at
 * @property int|null $expires_at         Unix ts when listing auto-expires (SIP-0152)
 * @property int|null $resolved_at
 *
 * @property Player|null   $player
 * @property Team|null $fromTeam
 * @property Team|null $toTeam
 * @property TransferOffer[] $offers
 */
class Transfer extends ActiveRecord
{
    public const DEFAULT_LISTING_DAYS = 3;

    public const TYPE_SALE = 'sale';
    public const TYPE_LOAN = 'loan';
    public const TYPE_FREE = 'free';

    public const STATUS_LISTED    = 'listed';
    public const STATUS_BID_MADE  = 'bid_made';
    public const STATUS_ACCEPTED  = 'accepted';
    public const STATUS_REJECTED  = 'rejected';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_EXPIRED   = 'expired';

    public static function tableName(): string
    {
        return '{{%transfer}}';
    }

    public static function listingDays(): int
    {
        $configured = getenv('GM_LISTING_DAYS');

        return min(self::DEFAULT_LISTING_DAYS, max(1, (int) ($configured !== false && $configured !== ''
            ? $configured
            : self::DEFAULT_LISTING_DAYS)));
    }

    public function behaviors(): array
    {
        return [TimestampBehavior::class];
    }

    public function rules(): array
    {
        return [
            [['player_id', 'listed_at'], 'required'],
            [['player_id', 'from_team_id', 'to_team_id', 'offered_by_team',
              'fee', 'asking_fee', 'proposed_salary', 'listed_at', 'expires_at', 'resolved_at',
              'loan_return_season', 'loan_ends_at'], 'integer'],
            [['status', 'transfer_type'], 'string', 'max' => 20],
            [['status'], 'in', 'range' => [
                self::STATUS_LISTED, self::STATUS_BID_MADE, self::STATUS_ACCEPTED,
                self::STATUS_REJECTED, self::STATUS_COMPLETED, self::STATUS_CANCELLED,
                self::STATUS_EXPIRED,
            ]],
            [['transfer_type'], 'in', 'range' => [
                self::TYPE_SALE,
                self::TYPE_LOAN,
                self::TYPE_FREE,
            ]],
        ];
    }

    public function attributeLabels(): array
    {
        return [
            'id'              => 'ID',
            'player_id'       => 'Player',
            'from_team_id'    => 'Selling Team',
            'to_team_id'      => 'Buying Team',
            'offered_by_team' => 'Bid By',
            'fee'             => 'Transfer Fee (€)',
            'asking_fee'      => 'Asking Fee (€)',
            'proposed_salary' => 'Proposed Salary (€)',
            'status'          => 'Status',
            'transfer_type'   => 'Transfer Type',
            'loan_return_season' => 'Loan Return Season',
            'loan_ends_at'       => 'Loan Ends At',
            'listed_at'       => 'Listed At',
            'resolved_at'     => 'Resolved At',
        ];
    }

    /**
     * Complete a transfer: move player, deduct/credit budgets, update contract.
     */
    public function complete(int $currentSeason): bool
    {
        if ($this->status !== self::STATUS_ACCEPTED) {
            return false;
        }

        $player   = $this->player;
        $fromTeam = $this->fromTeam;
        $toTeam   = $this->toTeam;

        if (!$player || !$toTeam) {
            return false;
        }

        if ($this->transfer_type === self::TYPE_FREE) {
            $player->team_id = $toTeam->id;
            $player->save(false);

            Contract::updateAll(['status' => Contract::STATUS_TRANSFERRED], [
                'player_id' => $player->id,
                'status' => Contract::STATUS_ACTIVE,
            ]);

            $contract = new Contract();
            $contract->player_id = $player->id;
            $contract->team_id = $toTeam->id;
            $contract->salary = max(0, (int) $this->proposed_salary);
            $contract->season_start = $currentSeason;
            $contract->season_end = $currentSeason + 1;
            $contract->status = Contract::STATUS_ACTIVE;
            $contract->save(false);
        } elseif ($this->transfer_type === self::TYPE_LOAN) {
            $player->team_id = $toTeam->id;
            $player->save(false);

            // Loan fee
            if ($this->fee > 0) {
                $toTeam->budget -= $this->fee;
                $toTeam->save(false);
                TeamTransaction::log((int) $toTeam->id, TeamTransaction::CAT_TRANSFER_FEE, -$this->fee, sprintf('Indennizzo prestito %s', $player->name));
                if ($fromTeam) {
                    $fromTeam->budget += $this->fee;
                    $fromTeam->save(false);
                    TeamTransaction::log((int) $fromTeam->id, TeamTransaction::CAT_TRANSFER_FEE, $this->fee, sprintf('Indennizzo prestito %s', $player->name));
                }
            }

            // Suspend original contract (status = on_loan)
            Contract::updateAll(
                ['status' => Contract::STATUS_ON_LOAN],
                ['player_id' => $player->id, 'status' => Contract::STATUS_ACTIVE]
            );

            // Create loan contract for receiving team
            $loanEndSeason = $this->loan_return_season ?? ($currentSeason + 1);
            $loanContract = new Contract();
            $loanContract->player_id = $player->id;
            $loanContract->team_id = $toTeam->id;
            $loanContract->salary = max(0, (int) $this->proposed_salary);
            $loanContract->season_start = $currentSeason;
            $loanContract->season_end = max($currentSeason + 1, (int)$loanEndSeason);
            $loanContract->status = Contract::STATUS_ACTIVE;
            $loanContract->termination_fee = 0; // loans have no termination fee
            $loanContract->save(false);
        } else {
            $player->team_id = $toTeam->id;
            $player->save(false);

            $toTeam->budget -= $this->fee;
            $toTeam->save(false);
            TeamTransaction::log((int) $toTeam->id, TeamTransaction::CAT_TRANSFER_FEE, -$this->fee, sprintf('Acquisto %s', $player->name));

            if ($fromTeam) {
                $fromTeam->budget += $this->fee;
                $fromTeam->save(false);
                TeamTransaction::log((int) $fromTeam->id, TeamTransaction::CAT_TRANSFER_FEE, $this->fee, sprintf('Cessione %s', $player->name));
            }

            Contract::updateAll(['status' => Contract::STATUS_TRANSFERRED], [
                'player_id' => $player->id,
                'status' => Contract::STATUS_ACTIVE,
            ]);

            $contract = new Contract();
            $contract->player_id = $player->id;
            $contract->team_id = $toTeam->id;
            $contract->salary = max(0, (int) $this->proposed_salary);
            $contract->season_start = $currentSeason;
            $contract->season_end = $currentSeason + 2; // default 3-season deal
            $contract->status = Contract::STATUS_ACTIVE;
            $contract->save(false);
        }

        // A transferred player starts from the new club's bench. Remove stale
        // lineup slots, role assignments and both sides of any fixture-specific
        // man marking. Match snapshots (is_snapshot=1) are history: replays and
        // reports of played fixtures read who started from them, so they keep
        // the player.
        \app\components\FormationAvailabilityService::removePlayerFromFormations((int) $player->id);

        $this->status      = self::STATUS_COMPLETED;
        $this->resolved_at = time();
        $this->save(false);
        TransferNotificationService::notifySellerCompleted($this);

        if ($fromTeam !== null) {
            \app\components\WeeklyMissionService::incrementTeam((int) $fromTeam->id, 'transfer');
        }
        \app\components\WeeklyMissionService::incrementTeam((int) $toTeam->id, 'transfer');

        return true;
    }

    /** Whether this loan has expired (loan_ends_at in the past). */
    public function isLoanExpired(): bool
    {
        return $this->transfer_type === self::TYPE_LOAN
            && $this->loan_ends_at !== null
            && $this->loan_ends_at <= time();
    }

    public function getPlayer()
    {
        return $this->hasOne(Player::class, ['id' => 'player_id']);
    }
    public function getFromTeam()
    {
        return $this->hasOne(Team::class, ['id' => 'from_team_id']);
    }
    public function getToTeam()
    {
        return $this->hasOne(Team::class, ['id' => 'to_team_id']);
    }
    public function getOffers()
    {
        return $this->hasMany(TransferOffer::class, ['transfer_id' => 'id']);
    }
}
