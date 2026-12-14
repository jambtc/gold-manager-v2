<?php

declare(strict_types=1);

namespace app\tests\Unit\Controllers;

use app\controllers\StadiumController;
use app\models\Competition;
use app\models\Fixture;
use app\models\Stadium;
use app\models\StadiumDamageIncident;
use app\models\Team;
use app\models\TeamTransaction;
use app\models\User;
use Codeception\Test\Unit;
use Yii;
use yii\db\Transaction;
use yii\web\NotFoundHttpException;

/**
 * SIP-0289 DEP-10: minimal controller wiring for StadiumDamageService, added so the
 * mechanic (already correct and unit-tested at the service layer) is actually
 * reachable from the live app before PR #139 ships. Covers: incident ownership,
 * repair charged exactly once, and seats returning to operative capacity once the
 * repair timer elapses (the two behaviors the user asked to be able to test).
 */
final class StadiumDamageRepairFlowTest extends Unit
{
    private ?Transaction $_transaction = null;
    private mixed $_identity;
    private mixed $_controller;
    private bool $_csrf;
    private array $_body;
    private ?string $_requestUri;
    private int $_teamId;
    private int $_foreignTeamId;
    private int $_stadiumId;

    protected function _before(): void
    {
        $this->_transaction = Yii::$app->db->beginTransaction();
        $this->_identity = Yii::$app->user->identity;
        $this->_controller = Yii::$app->controller;
        Yii::$app->controller = new StadiumController('stadium', Yii::$app);
        $this->_csrf = Yii::$app->request->enableCsrfValidation;
        $this->_body = Yii::$app->request->bodyParams;
        $this->_requestUri = $_SERVER['REQUEST_URI'] ?? null;
        $_SERVER['REQUEST_URI'] = '/stadium/view';
        Yii::$app->request->enableCsrfValidation = false;
        $_SERVER['REQUEST_METHOD'] = 'POST';

        $db = Yii::$app->db;
        $now = time();
        $db->createCommand()->insert('{{%user}}', [
            'username' => 'stadium-damage-' . bin2hex(random_bytes(6)), 'password_hash' => 'unused',
            'auth_key' => 'unused', 'role' => 'manager', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $userId = (int) $db->getLastInsertID();
        Yii::$app->user->setIdentity(User::findOne($userId));

        $team = new Team(['name' => 'Damage flow ' . bin2hex(random_bytes(4)), 'user_id' => $userId,
            'is_cpu' => 0, 'is_active' => 1, 'budget' => 1000000]);
        $this->assertTrue($team->save(false));
        $this->_teamId = (int) $team->id;

        $foreign = new Team(['name' => 'Damage flow foreign ' . bin2hex(random_bytes(4)), 'is_cpu' => 1,
            'is_active' => 0, 'budget' => 1000000]);
        $this->assertTrue($foreign->save(false));
        $this->_foreignTeamId = (int) $foreign->id;

        $stadium = new Stadium(['team_id' => $this->_teamId, 'name' => 'Damage flow stadium', 'level' => 1,
            'capacity' => 10000, 'upgrade_cost' => 100000, 'ticket_price' => 20, 'friendly_ticket_price' => 10]);
        $this->assertTrue($stadium->save(false));
        $this->_stadiumId = (int) $stadium->id;

        Yii::$app->response->clear();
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

    private function incident(int $teamId, int $seats = 500, string $status = StadiumDamageIncident::STATUS_ACTIVE): StadiumDamageIncident
    {
        $competition = new Competition(['name' => 'Damage flow league ' . bin2hex(random_bytes(4)), 'type' => 'league',
            'season' => 1, 'tier' => Competition::TIER_C, 'group_number' => 1, 'country_code' => 'IT']);
        $this->assertTrue($competition->save(false));
        $fixture = new Fixture(['competition_id' => (int) $competition->id, 'home_team_id' => $teamId,
            'away_team_id' => $this->_foreignTeamId, 'home_score' => 0, 'away_score' => 1,
            'status' => Fixture::STATUS_FINISHED, 'language' => 'en-US', 'match_date' => 1_800_000_000]);
        $this->assertTrue($fixture->save(false));

        $incident = new StadiumDamageIncident(['team_id' => $teamId, 'fixture_id' => (int) $fixture->id,
            'seats_damaged' => $seats, 'status' => $status]);
        $this->assertTrue($incident->save(false));
        return $incident;
    }

    private function post(array $body): void
    {
        Yii::$app->request->setBodyParams($body);
    }

    public function testStartRepairRejectsAnotherTeamsIncident(): void
    {
        $incident = $this->incident($this->_foreignTeamId);
        $this->post(['incident_id' => $incident->id, 'mode' => StadiumDamageIncident::REPAIR_MODE_ECONOMY]);

        $this->expectException(NotFoundHttpException::class);
        try {
            (new StadiumController('stadium', Yii::$app))->runAction('start-damage-repair');
        } finally {
            $this->assertSame(StadiumDamageIncident::STATUS_ACTIVE, StadiumDamageIncident::findOne($incident->id)->status);
            $this->assertSame(1000000, (int) Team::findOne($this->_foreignTeamId)->budget);
        }
    }

    public function testStartRepairRejectsUnknownMode(): void
    {
        $incident = $this->incident($this->_teamId);
        $this->post(['incident_id' => $incident->id, 'mode' => 'not-a-mode']);

        (new StadiumController('stadium', Yii::$app))->runAction('start-damage-repair');

        $this->assertSame(StadiumDamageIncident::STATUS_ACTIVE, StadiumDamageIncident::findOne($incident->id)->status);
        $this->assertSame(1000000, (int) Team::findOne($this->_teamId)->budget);
    }

    public function testStartRepairRejectsInsufficientBudget(): void
    {
        Team::findOne($this->_teamId)->updateAttributes(['budget' => 0]);
        $incident = $this->incident($this->_teamId);
        $this->post(['incident_id' => $incident->id, 'mode' => StadiumDamageIncident::REPAIR_MODE_URGENT]);

        (new StadiumController('stadium', Yii::$app))->runAction('start-damage-repair');

        $this->assertSame(StadiumDamageIncident::STATUS_ACTIVE, StadiumDamageIncident::findOne($incident->id)->status);
        $this->assertSame(0, (int) Team::findOne($this->_teamId)->budget);
    }

    public function testStartRepairDebitsBudgetExactlyOnce(): void
    {
        $incident = $this->incident($this->_teamId, 500);
        $this->post(['incident_id' => $incident->id, 'mode' => StadiumDamageIncident::REPAIR_MODE_STANDARD]);

        (new StadiumController('stadium', Yii::$app))->runAction('start-damage-repair');

        $afterFirst = StadiumDamageIncident::findOne($incident->id);
        $this->assertSame(StadiumDamageIncident::STATUS_REPAIRING, $afterFirst->status);
        $budgetAfterFirst = (int) Team::findOne($this->_teamId)->budget;
        $this->assertLessThan(1000000, $budgetAfterFirst);
        $this->assertSame(1, (int) TeamTransaction::find()->where(['team_id' => $this->_teamId])->count());

        // Re-submitting the same incident (double click / resubmitted form) must not charge again:
        // status is no longer ACTIVE, so the controller's own precondition check rejects it.
        (new StadiumController('stadium', Yii::$app))->runAction('start-damage-repair');

        $this->assertSame($budgetAfterFirst, (int) Team::findOne($this->_teamId)->budget);
        $this->assertSame(1, (int) TeamTransaction::find()->where(['team_id' => $this->_teamId])->count());
        $this->assertSame(StadiumDamageIncident::STATUS_REPAIRING, StadiumDamageIncident::findOne($incident->id)->status);
    }

    public function testViewLazilyFreesSeatsOnceRepairTimerElapses(): void
    {
        $incident = $this->incident($this->_teamId, 500, StadiumDamageIncident::STATUS_REPAIRING);
        $incident->repair_mode = StadiumDamageIncident::REPAIR_MODE_ECONOMY;
        $incident->repair_cost = 5000;
        $incident->repair_started_at = time() - 100;
        $incident->repair_ends_at = time() - 1; // already due
        $this->assertTrue($incident->save(false));

        $stadium = Stadium::findOne($this->_stadiumId);
        $this->assertSame(9500, $stadium->operativeCapacity());

        $_SERVER['REQUEST_METHOD'] = 'GET';
        (new StadiumController('stadium', Yii::$app))->runAction('view');

        $this->assertSame(StadiumDamageIncident::STATUS_REPAIRED, StadiumDamageIncident::findOne($incident->id)->status);
        $this->assertSame(10000, Stadium::findOne($this->_stadiumId)->operativeCapacity());
    }

    public function testViewLeavesAnIncidentUntouchedBeforeItsRepairTimerElapses(): void
    {
        $incident = $this->incident($this->_teamId, 500, StadiumDamageIncident::STATUS_REPAIRING);
        $incident->repair_mode = StadiumDamageIncident::REPAIR_MODE_ECONOMY;
        $incident->repair_cost = 5000;
        $incident->repair_started_at = time();
        $incident->repair_ends_at = time() + 86400;
        $this->assertTrue($incident->save(false));

        $_SERVER['REQUEST_METHOD'] = 'GET';
        (new StadiumController('stadium', Yii::$app))->runAction('view');

        $this->assertSame(StadiumDamageIncident::STATUS_REPAIRING, StadiumDamageIncident::findOne($incident->id)->status);
        $this->assertSame(9500, Stadium::findOne($this->_stadiumId)->operativeCapacity());
    }
}
