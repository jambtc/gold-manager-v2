<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\PitchZoneHelper;
use app\components\UiIconHelper;
use app\models\Competition;
use app\models\Fixture;
use app\models\FormationSlot;
use app\models\ManMarking;
use app\models\Player;
use app\models\Team;
use Yii;
use yii\web\View;

final class MarkingViewTest extends \Codeception\Test\Unit
{
    private function render(int $status): string
    {
        $home = new Team(['id' => 1, 'name' => 'Home']);
        $away = new Team(['id' => 2, 'name' => 'Away']);
        $fixture = new Fixture(['id' => 7, 'home_team_id' => 1, 'away_team_id' => 2,
            'status' => $status, 'match_date' => 1791378000]);
        $fixture->populateRelation('homeTeam', $home);
        $fixture->populateRelation('awayTeam', $away);
        $fixture->populateRelation('competition', new Competition(['type' => 'league']));
        $player = new Player(['id' => 3, 'name' => '</script><img src=x onerror=alert(1)>', 'position' => 'DF', 'number' => 4]);
        $slot = new FormationSlot(['player_id' => 3, 'zone' => PitchZoneHelper::encodeStoredDisplayZone(60)]);
        $slot->populateRelation('player', $player);
        $marking = new ManMarking(['id' => 9, 'marker_id' => 3, 'marked_id' => 4]);
        $marking->populateRelation('marker', $player);
        $marking->populateRelation('marked', new Player(['name' => 'Opponent']));
        return (new View())->renderFile(Yii::getAlias('@app/views/marking/index.php'), [
            'fixture' => $fixture, 'myTeam' => $home, 'oppTeam' => $away,
            'myStarters' => [$slot], 'myDefenders' => [$slot],
            'oppRoster' => [['player_id' => 4, 'zone' => PitchZoneHelper::encodeStoredDisplayZone(4),
                'name' => 'Opponent', 'position' => 'FW', 'number' => 9, 'skill' => '~50']],
            'markings' => [$marking], 'canAdd' => true,
        ]);
    }

    public function testScheduledViewEncodesDataAndUsesPlayerListsWithoutQuickForm(): void
    {
        $html = $this->render(Fixture::STATUS_SCHEDULED);
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringNotContainsString('pitch-zone', $html);
        $this->assertStringNotContainsString('id="marking-form"', $html);
        $this->assertStringContainsString('class="marking-remove"', $html);
        $this->assertStringContainsString('method="post"', $html);
        $this->assertStringNotContainsString('id="marking-quick-assignment"', $html);
        $this->assertStringContainsString('class="marking-number text-gold">4</span>', $html);
        // SIP-0307 lot 12: role badges at .72rem, above the 11px legibility floor.
        $this->assertStringContainsString(UiIconHelper::renderPositionBadge('DF', true, 12, 'font-size:.72rem;'), $html);
        $this->assertStringContainsString(UiIconHelper::renderPositionBadge('FW', true, 12, 'font-size:.72rem;'), $html);
        $this->assertStringContainsString('bi-arrow-left', $html);
        preg_match('/<script type="application\/json" id="marking-config">(.*?)<\/script>/s', $html, $matches);
        $data = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(60, $data['ownSlots'][0]['zone']);
        $this->assertSame(4, $data['opponentSlots'][0]['zone']);
        $this->assertSame([3], $data['markerIds']);
        $this->assertTrue($data['canEdit']);
    }

    public function testLiveViewIsReadOnlyButKeepsTextualAssignments(): void
    {
        $html = $this->render(Fixture::STATUS_PLAYING);
        $this->assertStringNotContainsString('id="marking-form"', $html);
        $this->assertStringNotContainsString('class="marking-remove"', $html);
        $this->assertStringContainsString('Opponent', $html);
        $this->assertStringContainsString('marking-player-unavailable', $html);
        $this->assertStringContainsString('aria-disabled="true"', $html);
        $this->assertStringContainsString('"canEdit":false', $html);
    }
}
