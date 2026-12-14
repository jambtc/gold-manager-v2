<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\ScoutingService;
use app\models\Stadium;
use app\models\Team;
use Yii;

/**
 * SIP-0210 #1/#2 + SIP-0254: per-season upgrade caps per gruppo, 24h build cap, 8h scouting cap.
 */
final class SeasonUpgradeAndCapsTest extends \Codeception\Test\Unit
{
    private const TEAM_ID = 995071;

    protected function _after(): void
    {
        Yii::$app->db->createCommand()->delete('{{%team}}', ['id' => self::TEAM_ID])->execute();
    }

    // ── SIP-0254: cap upgrade per gruppo (logica di attributo, no DB) ──

    public function testGroupCaps(): void
    {
        $this->assertSame(2, Team::MAX_STADIUM_UPGRADES);
        $this->assertSame(4, Team::MAX_FACILITY_UPGRADES);
        $this->assertSame(2, Team::MAX_ACADEMY_UPGRADES);
        // SIP-0279: tetto separato per gli ampliamenti stadio.
        $this->assertSame(3, Team::MAX_STADIUM_AMENITY_UPGRADES);
    }

    public function testGroupResolution(): void
    {
        $this->assertSame(Team::UPGRADE_GROUP_STADIUM, Team::upgradeGroupForType('stadium'));
        foreach (['medical_center', 'physio_room', 'training_fields', 'performance_lab'] as $type) {
            $this->assertSame(Team::UPGRADE_GROUP_FACILITY, Team::upgradeGroupForType($type), $type);
        }
        foreach (['academy_support', 'media_room'] as $type) {
            $this->assertSame(Team::UPGRADE_GROUP_ACADEMY, Team::upgradeGroupForType($type), $type);
        }
        // SIP-0279: i 7 ampliamenti stadio vanno nel loro gruppo separato, non in "facility".
        foreach (['parking', 'museum', 'shopping_mall', 'gates', 'roof_upgrade', 'heated_pitch', 'screen_upgrade'] as $type) {
            $this->assertSame(Team::UPGRADE_GROUP_STADIUM_AMENITY, Team::upgradeGroupForType($type), $type);
        }
    }

    public function testNewSeasonResetsEachGroup(): void
    {
        $t = new Team();
        $t->season_upgrades_season = 4;
        $t->stadium_upgrades = 2;
        $t->facility_upgrades = 4;
        $t->academy_upgrades = 2;
        $t->stadium_amenity_upgrades = 3;
        // Stagione nuova → cap pieno per ogni gruppo.
        $this->assertSame(2, $t->seasonUpgradesRemaining(5, Team::UPGRADE_GROUP_STADIUM));
        $this->assertSame(4, $t->seasonUpgradesRemaining(5, Team::UPGRADE_GROUP_FACILITY));
        $this->assertSame(2, $t->seasonUpgradesRemaining(5, Team::UPGRADE_GROUP_ACADEMY));
        $this->assertSame(3, $t->seasonUpgradesRemaining(5, Team::UPGRADE_GROUP_STADIUM_AMENITY));
    }

    public function testGroupsAreIndependentWithinSeason(): void
    {
        $t = new Team();
        $t->season_upgrades_season = 5;
        $t->facility_upgrades = 4; // impianti esauriti
        $t->academy_upgrades = 0;
        $t->stadium_upgrades = 1;
        $t->stadium_amenity_upgrades = 1;
        $this->assertSame(0, $t->seasonUpgradesRemaining(5, Team::UPGRADE_GROUP_FACILITY));
        $this->assertSame(2, $t->seasonUpgradesRemaining(5, Team::UPGRADE_GROUP_ACADEMY));
        $this->assertSame(1, $t->seasonUpgradesRemaining(5, Team::UPGRADE_GROUP_STADIUM));
        // Esaurire "facility" non deve toccare il gruppo separato degli ampliamenti stadio.
        $this->assertSame(2, $t->seasonUpgradesRemaining(5, Team::UPGRADE_GROUP_STADIUM_AMENITY));
    }

    public function testConsumeIsPerGroupAndCaps(): void
    {
        Yii::$app->db->createCommand()->insert('{{%team}}', [
            'id' => self::TEAM_ID, 'name' => '_upgrade_caps_', 'is_cpu' => 1, 'budget' => 0,
            'created_at' => time(), 'updated_at' => time(),
        ])->execute();
        $t = Team::findOne(self::TEAM_ID);
        $s = 7;

        // Impianti tecnici: 4 consentiti, il 5° rifiutato.
        for ($i = 0; $i < 4; $i++) {
            $this->assertTrue($t->consumeSeasonUpgrade($s, Team::UPGRADE_GROUP_FACILITY), "facility #$i");
        }
        $this->assertFalse($t->consumeSeasonUpgrade($s, Team::UPGRADE_GROUP_FACILITY), 'facility 5th');

        // Academy indipendente: 2 consentiti, il 3° rifiutato.
        $this->assertTrue($t->consumeSeasonUpgrade($s, Team::UPGRADE_GROUP_ACADEMY));
        $this->assertTrue($t->consumeSeasonUpgrade($s, Team::UPGRADE_GROUP_ACADEMY));
        $this->assertFalse($t->consumeSeasonUpgrade($s, Team::UPGRADE_GROUP_ACADEMY));

        // Stadio indipendente: 2 consentiti, il 3° rifiutato.
        $this->assertTrue($t->consumeSeasonUpgrade($s, Team::UPGRADE_GROUP_STADIUM));
        $this->assertTrue($t->consumeSeasonUpgrade($s, Team::UPGRADE_GROUP_STADIUM));
        $this->assertFalse($t->consumeSeasonUpgrade($s, Team::UPGRADE_GROUP_STADIUM));

        // SIP-0279: ampliamenti stadio indipendenti: 3 consentiti, il 4° rifiutato.
        $this->assertTrue($t->consumeSeasonUpgrade($s, Team::UPGRADE_GROUP_STADIUM_AMENITY));
        $this->assertTrue($t->consumeSeasonUpgrade($s, Team::UPGRADE_GROUP_STADIUM_AMENITY));
        $this->assertTrue($t->consumeSeasonUpgrade($s, Team::UPGRADE_GROUP_STADIUM_AMENITY));
        $this->assertFalse($t->consumeSeasonUpgrade($s, Team::UPGRADE_GROUP_STADIUM_AMENITY));

        // Cambio stagione → tutto azzerato.
        $this->assertSame(4, $t->seasonUpgradesRemaining($s + 1, Team::UPGRADE_GROUP_FACILITY));
        $this->assertSame(3, $t->seasonUpgradesRemaining($s + 1, Team::UPGRADE_GROUP_STADIUM_AMENITY));
    }

    // ── #1 stadium 24h build cap (pure, no DB) ──

    public function testStadiumBuildCappedAt24h(): void
    {
        foreach ([1, 3, 5, 10] as $level) {
            $s = new Stadium();
            $s->level = $level;
            $this->assertLessThanOrEqual(86400, $s->constructionDuration());
        }
        // Constant is exactly 24h.
        $this->assertSame(86400, Stadium::MAX_BUILD_SECONDS);
    }

    // ── #2 scouting 8h cap ──

    public function testScoutMaxIsEightHours(): void
    {
        $this->assertSame(8 * 3600, ScoutingService::SCOUT_MAX_SECONDS);
    }
}
