<?php

declare(strict_types=1);

namespace app\tests\Functional;

use app\models\ScoutingRecommendation;
use app\models\ScoutingReport;
use app\models\Staff;
use app\models\Team;
use app\models\User;
use app\tests\Support\FunctionalTester;
use Yii;

/**
 * SIP-0292: "Available players" and "Archived reports" are removed from the
 * Scouting page; "Scout selections" and "Players under observation" stay,
 * since the latter is the only place a report scouted from the former can be
 * read (ScoutingController::actionReport is otherwise unreachable).
 */
final class ScoutingPageSimplificationCest
{
    private ?User $_user = null;
    private ?Team $_team = null;
    private int $_playerId = 0;

    public function _before(FunctionalTester $I): void
    {
        $this->_user = new User([
            'username' => 'scouting_simpl_' . bin2hex(random_bytes(4)),
            'password_hash' => Yii::$app->security->generatePasswordHash(bin2hex(random_bytes(16))),
            'auth_key' => Yii::$app->security->generateRandomString(),
            'role' => User::ROLE_MANAGER,
            'status' => User::STATUS_ACTIVE,
            'created_at' => time(),
            'updated_at' => time(),
        ]);
        $I->assertTrue($this->_user->save(false));

        $this->_team = new Team([
            'name' => 'Scouting Simpl ' . bin2hex(random_bytes(4)),
            'user_id' => (int) $this->_user->id,
            'is_cpu' => 0,
            'is_active' => 1,
            'budget' => 1000000,
            'country_code' => 'IT',
        ]);
        $I->assertTrue($this->_team->save(false));

        $now = time();
        Yii::$app->db->createCommand()->insert('{{%staff}}', [
            'team_id' => (int) $this->_team->id,
            'name' => 'Test Scout',
            'role' => Staff::ROLE_SCOUT,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();

        Yii::$app->db->createCommand()->insert('{{%player}}', [
            'team_id' => null,
            'name' => 'Scouted Prospect',
            'number' => null,
            'position' => 'MF',
            'foot' => 'LR',
            'age' => 22,
            'skill_po' => 60,
            'skill_df' => 60,
            'skill_cn' => 60,
            'skill_pa' => 60,
            'skill_rg' => 60,
            'skill_cr' => 60,
            'skill_tc' => 60,
            'skill_tr' => 60,
            'general_skill' => 60,
            'is_youth' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();
        $this->_playerId = (int) Yii::$app->db->getLastInsertID();

        $suggestion = new ScoutingRecommendation();
        $suggestion->team_id = (int) $this->_team->id;
        $suggestion->player_id = $this->_playerId;
        $suggestion->source_type = ScoutingRecommendation::SOURCE_POOL;
        $suggestion->score = 70;
        $suggestion->confidence = 70;
        $suggestion->reason_text = 'test suggestion';
        $suggestion->status = ScoutingRecommendation::STATUS_ACTIVE;
        $suggestion->ai_status = 'ranked';
        $suggestion->ai_rank = 1;
        $suggestion->expires_at = $now + 86400;
        $I->assertTrue($suggestion->save(false));

        $ready = new ScoutingReport();
        $ready->team_id = (int) $this->_team->id;
        $ready->player_id = $this->_playerId;
        $ready->status = ScoutingReport::STATUS_READY;
        $ready->ready_at = $now - 10;
        $ready->scout_eff = 50;
        $I->assertTrue($ready->save(false));

        $archived = new ScoutingReport();
        $archived->team_id = (int) $this->_team->id;
        $archived->player_id = $this->_playerId;
        $archived->status = ScoutingReport::STATUS_ARCHIVED;
        $archived->ready_at = $now - 20;
        $archived->scout_eff = 50;
        $I->assertTrue($archived->save(false));

        $I->amLoggedInAs($this->_user);
    }

    public function _after(): void
    {
        if ($this->_team !== null && !$this->_team->isNewRecord) {
            ScoutingReport::deleteAll(['team_id' => (int) $this->_team->id]);
            ScoutingRecommendation::deleteAll(['team_id' => (int) $this->_team->id]);
            Staff::deleteAll(['team_id' => (int) $this->_team->id]);
            $this->_team->delete();
        }
        if ($this->_playerId > 0) {
            Yii::$app->db->createCommand()->delete('{{%player}}', ['id' => $this->_playerId])->execute();
        }
        $this->_user?->delete();
    }

    public function availablePlayersAndArchivedReportsAreGoneButObservationStays(FunctionalTester $I): void
    {
        $I->amOnRoute('scouting/index');
        $I->seeResponseCodeIsSuccessful();

        // Kept: Scout selections (AI suggestions) and the persistent search filter.
        $I->see('Scout selections');
        $I->see('Persistent search request');
        $I->see('Scouted Prospect');

        // Kept: "Players under observation" — the only way to reach a ready report.
        $I->see('Players under observation');
        $readyReportId = (int) ScoutingReport::find()
            ->where(['team_id' => (int) $this->_team->id, 'status' => ScoutingReport::STATUS_READY])
            ->one()->id;
        $I->seeLink('View', \yii\helpers\Url::to(['/scouting/report', 'id' => $readyReportId]));

        // Removed: raw list and historical archive.
        $I->dontSee('Available players');
        $I->dontSee('Archived reports');
    }
}
