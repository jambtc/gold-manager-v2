<?php

declare(strict_types=1);

namespace app\tests\Unit\Controllers;

use app\controllers\TrainingController;
use app\models\Player;
use app\models\User;
use Codeception\Test\Unit;
use Yii;
use yii\db\Transaction;

/**
 * SIP-0296: "Top Growth"/"Top Decline" must name the specific technical
 * skill with the largest delta (e.g. "Passing +4"), never form/condition/
 * freshness/morale, in both the training_log path and the training_snapshot
 * fallback path.
 */
final class TrainingStatsSkillAttributionTest extends Unit
{
    private ?Transaction $_transaction = null;
    private mixed $_identity;
    private mixed $_controller;
    private mixed $_method;
    private array $_query;
    private ?string $_path;
    private int $_teamId;
    private int $_playerId;

    protected function _before(): void
    {
        $this->_transaction = Yii::$app->db->beginTransaction();
        $this->_identity = Yii::$app->user->identity;
        $this->_controller = Yii::$app->controller;
        $this->_method = $_SERVER['REQUEST_METHOD'] ?? null;
        $this->_query = Yii::$app->request->queryParams;
        $this->_path = (new \ReflectionProperty(\yii\web\Request::class, '_pathInfo'))->getValue(Yii::$app->request);
        $_SERVER['REQUEST_METHOD'] = 'GET';

        $db  = Yii::$app->db;
        $now = time();
        $db->createCommand()->insert('{{%user}}', [
            'username' => 'training-stats-' . bin2hex(random_bytes(6)), 'password_hash' => 'unused',
            'auth_key' => 'unused', 'role' => 'manager', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $userId = (int) $db->getLastInsertID();
        Yii::$app->user->setIdentity(User::findOne($userId));
        $db->createCommand()->insert('{{%team}}', [
            'name' => 'Training stats test ' . bin2hex(random_bytes(6)), 'user_id' => $userId,
            'is_cpu' => 0, 'is_active' => 1, 'budget' => 1000000, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $this->_teamId = (int) $db->getLastInsertID();

        $player = new Player(['team_id' => $this->_teamId, 'name' => 'Skill Attribution Player', 'position' => 'MF', 'is_youth' => 0]);
        $this->assertTrue($player->save(false));
        $this->_playerId = (int) $player->id;
    }

    protected function _after(): void
    {
        Yii::$app->user->setIdentity($this->_identity);
        Yii::$app->controller = $this->_controller;
        Yii::$app->request->setQueryParams($this->_query);
        Yii::$app->request->setPathInfo($this->_path);
        if ($this->_method === null) {
            unset($_SERVER['REQUEST_METHOD']);
        } else {
            $_SERVER['REQUEST_METHOD'] = $this->_method;
        }
        Yii::$app->response->clear();
        $this->_transaction?->rollBack();
    }

    private function callStats(): \yii\web\Response
    {
        Yii::$app->request->setQueryParams([]);
        Yii::$app->request->setPathInfo('training/stats');
        Yii::$app->controller = new TrainingController('training', Yii::$app);
        return Yii::$app->controller->runAction('stats', []);
    }

    private function findMomentumRow(array $rows): ?array
    {
        foreach ($rows as $row) {
            if ((int) $row['player_id'] === $this->_playerId) {
                return $row;
            }
        }
        return null;
    }

    public function testPrimaryPathNamesDominantSkillAndIgnoresNonSkillStats(): void
    {
        $db = Yii::$app->db;
        $ts = time() - 86400;
        $rows = [
            ['stat' => 'skill_pa', 'xp' => 2],
            ['stat' => 'skill_tr', 'xp' => 5],
            ['stat' => 'skill_df', 'xp' => -1],
            // Non-skill stats are stored in the same table but must never be
            // summed into the total nor picked as the dominant skill.
            ['stat' => 'form', 'xp' => 999],
            ['stat' => 'condition', 'xp' => 999],
            ['stat' => 'freshness', 'xp' => 999],
        ];
        foreach ($rows as $r) {
            $db->createCommand()->insert('{{%training_log}}', [
                'team_id' => $this->_teamId, 'player_id' => $this->_playerId,
                'week' => 1, 'season' => 1, 'stat' => $r['stat'], 'xp_gained' => $r['xp'],
                'new_value' => 50, 'created_at' => $ts,
            ])->execute();
        }

        $response = $this->callStats();
        $this->assertSame(200, $response->statusCode);
        $row = $this->findMomentumRow($response->data['topGrowth']);
        $this->assertNotNull($row, 'Player should appear in topGrowth with a positive aggregate delta.');
        $this->assertSame(6.0, $row['delta'], 'Aggregate delta must stay the sum of the 9 technical skills only.');
        $this->assertSame('Shooting', $row['skill_label'], 'skill_tr (+5) must win over skill_pa/skill_df and any non-skill stat.');
        $this->assertSame(5.0, $row['skill_delta']);
    }

    public function testFallbackPathNamesDominantSkillAndIgnoresFormCondition(): void
    {
        $db = Yii::$app->db;
        $firstDate = date('Y-m-d', strtotime('-13 days'));
        $lastDate  = date('Y-m-d');
        $db->createCommand()->insert('{{%training_snapshot}}', [
            'team_id' => $this->_teamId, 'player_id' => $this->_playerId, 'snapshot_date' => $firstDate,
            'general_skill' => 45, 'skill_po' => 30, 'skill_df' => 30, 'skill_cn' => 30, 'skill_pa' => 50,
            'skill_rg' => 30, 'skill_cr' => 30, 'skill_tc' => 30, 'skill_tr' => 40,
            'form' => 70, 'condition_val' => 80, 'created_at' => time() - 1200000,
        ])->execute();
        $db->createCommand()->insert('{{%training_snapshot}}', [
            'team_id' => $this->_teamId, 'player_id' => $this->_playerId, 'snapshot_date' => $lastDate,
            'general_skill' => 50, 'skill_po' => 30, 'skill_df' => 30, 'skill_cn' => 30, 'skill_pa' => 52,
            'skill_rg' => 30, 'skill_cr' => 30, 'skill_tc' => 30, 'skill_tr' => 48,
            // form/condition swing far more than any skill, but must never be picked.
            'form' => 30, 'condition_val' => 20, 'created_at' => time(),
        ])->execute();

        $response = $this->callStats();
        $this->assertSame(200, $response->statusCode);
        $row = $this->findMomentumRow($response->data['topGrowth']);
        $this->assertNotNull($row, 'Player should appear in topGrowth via the training_snapshot fallback.');
        $this->assertSame(5, $row['delta'], 'Aggregate delta must stay general_skill last-first, unchanged behaviour.');
        $this->assertSame('Shooting', $row['skill_label'], 'skill_tr (+8) must win over skill_pa (+2) and form/condition.');
        $this->assertSame(8, $row['skill_delta']);
    }
}
