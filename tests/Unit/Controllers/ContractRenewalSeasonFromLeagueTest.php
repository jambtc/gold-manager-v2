<?php

declare(strict_types=1);

namespace app\tests\Unit\Controllers;

use app\controllers\ContractController;
use app\models\Competition;
use app\models\Contract;
use app\models\Player;
use app\models\Team;
use app\models\User;
use Codeception\Test\Unit;
use Yii;
use yii\db\Transaction;

/**
 * Issue #78 point 6: ContractController::currentSeason() used MIN(season) over every
 * competition, including friendly/admin_test rows stuck at season 1 — so a renewal signed
 * during season 3 got season_start/season_end computed from season 1, already-expired
 * durations. Fixed to SeasonHelper::currentLeagueSeason() (MAX season where type='league'),
 * the same source StaffController/TransferController already use. This locks the fix: a
 * stale friendly at season 1 must not pull the renewed contract's dates backwards.
 */
final class ContractRenewalSeasonFromLeagueTest extends Unit
{
    private ?Transaction $_transaction = null;
    private mixed $_identity;
    private mixed $_controller;
    private bool $_csrf;
    private array $_body;
    private ?string $_requestUri;
    private int $_teamId;
    private int $_playerId;

    protected function _before(): void
    {
        $this->_transaction = Yii::$app->db->beginTransaction();
        $this->_identity = Yii::$app->user->identity;
        $this->_controller = Yii::$app->controller;
        Yii::$app->controller = new ContractController('contract', Yii::$app);
        $this->_csrf = Yii::$app->request->enableCsrfValidation;
        $this->_body = Yii::$app->request->bodyParams;
        $this->_requestUri = $_SERVER['REQUEST_URI'] ?? null;
        $_SERVER['REQUEST_URI'] = '/contract/renew';
        Yii::$app->request->enableCsrfValidation = false;
        $_SERVER['REQUEST_METHOD'] = 'POST';

        $db = Yii::$app->db;
        $now = time();
        $db->createCommand()->insert('{{%user}}', [
            'username' => 'contract-season-' . bin2hex(random_bytes(6)), 'password_hash' => 'unused',
            'auth_key' => 'unused', 'role' => 'manager', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $userId = (int) $db->getLastInsertID();
        Yii::$app->user->setIdentity(User::findOne($userId));

        $team = new Team(['name' => 'Contract season ' . bin2hex(random_bytes(4)), 'user_id' => $userId,
            'is_cpu' => 0, 'is_active' => 1, 'budget' => 1000000, 'country_code' => 'IT']);
        $this->assertTrue($team->save(false));
        $this->_teamId = (int) $team->id;

        $player = new Player(['team_id' => $this->_teamId, 'name' => 'Contract season player', 'position' => 'MF',
            'is_youth' => 0, 'foot' => 'R', 'age' => 24, 'number' => 1,
            'general_skill' => 50, 'experience' => 10, 'morale' => 70, 'morale_low_weeks' => 0]);
        $this->assertTrue($player->save(false));
        $this->_playerId = (int) $player->id;

        $contract = new Contract(['player_id' => $this->_playerId, 'team_id' => $this->_teamId,
            'salary' => 10000, 'season_start' => 1, 'season_end' => 2, 'status' => Contract::STATUS_ACTIVE,
            'termination_fee' => 0]);
        $this->assertTrue($contract->save(false));
    }

    protected function _after(): void
    {
        Yii::$app->user->setIdentity($this->_identity);
        Yii::$app->controller = $this->_controller;
        Yii::$app->request->enableCsrfValidation = $this->_csrf;
        Yii::$app->request->setBodyParams($this->_body);
        if ($this->_requestUri === null) {
            unset($_SERVER['REQUEST_URI']);
        } else {
            $_SERVER['REQUEST_URI'] = $this->_requestUri;
        }
        Yii::$app->response->clear();
        $this->_transaction?->rollBack();
    }

    public function testRenewalUsesTheLeagueSeasonNotAStaleFriendlyCompetition(): void
    {
        $friendly = new Competition(['name' => '_contract_season_friendly_', 'type' => Competition::TYPE_FRIENDLY,
            'season' => 1, 'tier' => Competition::TIER_C, 'group_number' => 1, 'country_code' => 'IT']);
        $this->assertTrue($friendly->save(false));

        $league = new Competition(['name' => '_contract_season_league_', 'type' => Competition::TYPE_LEAGUE,
            'season' => 3, 'tier' => Competition::TIER_C, 'group_number' => 1, 'country_code' => 'IT']);
        $this->assertTrue($league->save(false));

        // 20.000 = double the current 10.000 salary: exactly at the raise cap, so the offer is accepted
        // regardless of the market-value specifics, and only the season arithmetic is under test here.
        Yii::$app->request->setBodyParams(['player_id' => $this->_playerId, 'seasons' => 2, 'new_salary' => 20000]);
        Yii::$app->controller->runAction('renew');

        $newContract = Contract::find()
            ->where(['player_id' => $this->_playerId, 'team_id' => $this->_teamId, 'status' => Contract::STATUS_ACTIVE])
            ->one();
        $this->assertNotNull($newContract, 'the renewal must have created a new active contract');

        // currentSeason() now resolves to the league's season (3), not the friendly's (1).
        // Issue #108: a 2-season renewal covers seasons 4 and 5, not 4 to 6.
        $this->assertSame(4, (int) $newContract->season_start);
        $this->assertSame(5, (int) $newContract->season_end);
    }

    public function testOfferToAPlayerWithoutContractStartsInTheLeagueSeason(): void
    {
        foreach ([[Competition::TYPE_FRIENDLY, 1], [Competition::TYPE_LEAGUE, 3]] as [$type, $season]) {
            $this->assertTrue((new Competition(['name' => '_contract_offer_' . $type . '_', 'type' => $type,
                'season' => $season, 'tier' => Competition::TIER_C, 'group_number' => 1, 'country_code' => 'IT']))->save(false));
        }
        Contract::updateAll(['status' => Contract::STATUS_EXPIRED], ['player_id' => $this->_playerId]);

        $_SERVER['REQUEST_URI'] = '/contract/offer';
        Yii::$app->request->setBodyParams(['player_id' => $this->_playerId, 'seasons' => 2, 'new_salary' => 20000]);
        Yii::$app->controller->runAction('offer');

        $newContract = Contract::find()
            ->where(['player_id' => $this->_playerId, 'team_id' => $this->_teamId, 'status' => Contract::STATUS_ACTIVE])
            ->one();
        $this->assertNotNull($newContract, 'the offer must have created a new active contract');
        $this->assertSame(3, (int) $newContract->season_start, 'An offer starts in the current league season.');
        // Issue #108: a 2-season offer covers seasons 3 and 4, the current one counted.
        $this->assertSame(4, (int) $newContract->season_end);
    }
}
