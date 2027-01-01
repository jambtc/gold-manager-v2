<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * Issue #158: tactic_change commentary follows the change actually made.
 *
 * The engine now asks for a subtype (attack, defend, marking_man, marking_zone, offside_on,
 * offside_off) and, for a team with no head coach, only for lines without {coach}.
 *
 * - Existing lines get the subtype they describe; the others stay generic (subtype NULL).
 * - Three lines saying the team changes its formation are disabled: a tactic change never
 *   changes the formation.
 * - New lines fill each subtype, with and without the coach, in Italian and English.
 *
 * Saved match events are not touched.
 */
class m270101_100000_tactic_commentary_by_change extends Migration
{
    private const TABLE = '{{%commentary_template}}';

    /** [language, subtype, text] of lines already seeded by SIP-0240. */
    private const RETAGGED = [
        ['it-IT', 'attack', "{coach} passa all'attacco: la squadra si sbilancia in avanti a caccia del gol."],
        ['it-IT', 'attack', "{coach} richiama la squadra: più aggressività e pressing alto."],
        ['it-IT', 'defend', "{coach} ordina di chiudersi: baricentro basso e maggiore copertura."],
        ['it-IT', 'marking_man', "Cambio di marcatura voluto da {coach}: adesso si stringono le maglie."],
        ['en-US', 'attack', "{coach} pushes forward: the team commits numbers up the pitch chasing a goal."],
        ['en-US', 'attack', "{coach} rallies the team: more aggression and a higher press."],
        ['en-US', 'defend', "{coach} tells them to sit deep: a lower block and tighter cover at the back."],
        ['en-US', 'marking_man', "A marking switch ordered by {coach}: they tighten the screws now."],
    ];

    /** [language, text] of lines that claim a formation change. */
    private const DISABLED = [
        ['it-IT', "Nuova disposizione! La squadra cambia modulo e riparte."],
        ['it-IT', "{coach} rivoluziona l'assetto: nuovo modulo e squadra che riparte con un'altra idea."],
        ['en-US', "{coach} reshapes the side: a new shape and a fresh plan going forward."],
    ];

    /** [language, subtype or null, weight, text] */
    private const ADDED = [
        ['it-IT', 'attack', 16, "{coach} chiede di spingere: più uomini in avanti e squadra più alta."],
        ['it-IT', 'attack', 16, "La squadra si alza e spinge in avanti a caccia del gol."],
        ['it-IT', 'defend', 16, "{coach} abbassa la squadra: linee strette e meno spazio alle spalle della difesa."],
        ['it-IT', 'defend', 16, "La squadra arretra: baricentro basso e più copertura davanti alla porta."],
        ['it-IT', 'marking_man', 16, "Si passa alla marcatura a uomo: ognuno prende il suo avversario diretto."],
        ['it-IT', 'marking_zone', 16, "{coach} passa alla marcatura a zona: ognuno copre il proprio spazio."],
        ['it-IT', 'marking_zone', 16, "Si passa alla marcatura a zona: ognuno copre il proprio spazio."],
        ['it-IT', 'offside_on', 16, "{coach} alza la linea difensiva: si gioca con la trappola del fuorigioco."],
        ['it-IT', 'offside_on', 16, "La difesa sale in linea: si cerca di mettere in fuorigioco gli attaccanti."],
        ['it-IT', 'offside_off', 16, "{coach} rinuncia alla trappola del fuorigioco: la difesa resta più bassa."],
        ['it-IT', 'offside_off', 16, "Niente più trappola del fuorigioco: la difesa resta più bassa."],
        ['en-US', 'attack', 16, "{coach} wants more going forward: extra bodies in attack and a higher line."],
        ['en-US', 'attack', 16, "The team pushes higher and commits more players forward in search of a goal."],
        ['en-US', 'defend', 16, "{coach} drops the side deeper: compact lines and less space behind the defence."],
        ['en-US', 'defend', 16, "The team drops deeper: a lower block and more cover in front of goal."],
        ['en-US', 'marking_man', 16, "They switch to man marking: everyone picks up a direct opponent."],
        ['en-US', 'marking_zone', 16, "{coach} switches to zonal marking: everyone covers their own space."],
        ['en-US', 'marking_zone', 16, "They switch to zonal marking: everyone covers their own space."],
        ['en-US', 'offside_on', 16, "{coach} pushes the back line up: the offside trap is on."],
        ['en-US', 'offside_on', 16, "The back line steps up together, trying to catch the forwards offside."],
        ['en-US', 'offside_off', 16, "{coach} calls off the offside trap: the back line sits deeper."],
        ['en-US', 'offside_off', 16, "No more offside trap: the back line sits deeper."],
        ['en-US', null, 10, "Tactical change on the pitch: the coach redraws the set-up."],
    ];

    public function safeUp(): void
    {
        foreach (self::RETAGGED as [$lang, $subtype, $text]) {
            $this->update(self::TABLE, ['subtype' => $subtype], $this->line($lang, $text));
        }
        foreach (self::DISABLED as [$lang, $text]) {
            $this->update(self::TABLE, ['enabled' => 0], $this->line($lang, $text));
        }
        $now = time();
        foreach (self::ADDED as [$lang, $subtype, $weight, $text]) {
            $exists = (new \yii\db\Query())->from(self::TABLE)->where($this->line($lang, $text))->exists($this->db);
            if ($exists) {
                continue;
            }
            $this->insert(self::TABLE, [
                'event_type' => 'tactic_change',
                'language' => $lang,
                'subtype' => $subtype,
                'weight' => $weight,
                'text' => $text,
                'enabled' => 1,
                'created_at' => $now,
            ]);
        }
    }

    public function safeDown(): void
    {
        foreach (self::ADDED as [$lang, , , $text]) {
            $this->delete(self::TABLE, $this->line($lang, $text));
        }
        foreach (self::DISABLED as [$lang, $text]) {
            $this->update(self::TABLE, ['enabled' => 1], $this->line($lang, $text));
        }
        foreach (self::RETAGGED as [$lang, , $text]) {
            $this->update(self::TABLE, ['subtype' => null], $this->line($lang, $text));
        }
    }

    /** @return array<string, string> */
    private function line(string $lang, string $text): array
    {
        return ['event_type' => 'tactic_change', 'language' => $lang, 'text' => $text];
    }
}
