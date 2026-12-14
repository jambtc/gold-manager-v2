<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * SIP-0240: expand the commentary template pool (less repetition) and add tactical-change lines
 * that name the coach ({coach} token) — module changes, rallying the players, pushing forward,
 * sitting deep, marking switches. All templates are deterministic, IT + EN.
 */
class m260817_100000_sip0240_commentary_expansion extends Migration
{
    public function safeUp(): void
    {
        $now = time();

        // [event_type, language, weight, text]
        $rows = [
            // ── tactic_change: name the coach + the action ──────────────────
            ['tactic_change', 'it-IT', 18, "{coach} rivoluziona l'assetto: nuovo modulo e squadra che riparte con un'altra idea."],
            ['tactic_change', 'it-IT', 18, "Dalla panchina {coach} sprona i suoi: gesti, indicazioni, si cambia passo."],
            ['tactic_change', 'it-IT', 18, "{coach} passa all'attacco: la squadra si sbilancia in avanti a caccia del gol."],
            ['tactic_change', 'it-IT', 16, "{coach} ordina di chiudersi: baricentro basso e maggiore copertura."],
            ['tactic_change', 'it-IT', 16, "Cambio di marcatura voluto da {coach}: adesso si stringono le maglie."],
            ['tactic_change', 'it-IT', 16, "{coach} richiama la squadra: più aggressività e pressing alto."],
            ['tactic_change', 'it-IT', 16, "Mossa tattica di {coach}: ridisegna le linee e prova a spaccare la partita."],
            ['tactic_change', 'en-US', 18, "{coach} reshapes the side: a new shape and a fresh plan going forward."],
            ['tactic_change', 'en-US', 18, "From the touchline {coach} fires up the players: new energy, new instructions."],
            ['tactic_change', 'en-US', 18, "{coach} pushes forward: the team commits numbers up the pitch chasing a goal."],
            ['tactic_change', 'en-US', 16, "{coach} tells them to sit deep: a lower block and tighter cover at the back."],
            ['tactic_change', 'en-US', 16, "A marking switch ordered by {coach}: they tighten the screws now."],
            ['tactic_change', 'en-US', 16, "{coach} rallies the team: more aggression and a higher press."],
            ['tactic_change', 'en-US', 16, "Tactical move by {coach}: redrawing the lines to crack the game open."],

            // ── substitution ────────────────────────────────────────────────
            ['substitution', 'it-IT', 16, "Cambio deciso da {coach}: dentro {player_in}, fuori {player_out}."],
            ['substitution', 'it-IT', 16, "{coach} pesca dalla panchina: {player_in} rileva {player_out}."],
            ['substitution', 'it-IT', 15, "Forze fresche: entra {player_in} al posto di {player_out}."],
            ['substitution', 'en-US', 16, "Change from {coach}: {player_in} on, {player_out} makes way."],
            ['substitution', 'en-US', 16, "{coach} turns to the bench: {player_in} replaces {player_out}."],
            ['substitution', 'en-US', 15, "Fresh legs: {player_in} comes on for {player_out}."],

            // ── kickoff ─────────────────────────────────────────────────────
            ['kickoff', 'it-IT', 15, "Si comincia! {home_team} contro {away_team}, arbitro pronto e via."],
            ['kickoff', 'it-IT', 15, "Pallone che rotola: {home_team} e {away_team} danno il via alle danze."],
            ['kickoff', 'en-US', 15, "Underway! {home_team} against {away_team}, the whistle goes."],
            ['kickoff', 'en-US', 15, "The ball is rolling: {home_team} and {away_team} get us started."],

            // ── second_half_start ───────────────────────────────────────────
            ['second_half_start', 'it-IT', 15, "Si riparte per la ripresa: {home_team} {score_home}, {away_team} {score_away}."],
            ['second_half_start', 'en-US', 15, "We're back for the second half: {home_team} {score_home}, {away_team} {score_away}."],

            // ── injury ──────────────────────────────────────────────────────
            ['injury', 'it-IT', 15, "Gioco fermo: c'è un giocatore a terra, entra lo staff medico."],
            ['injury', 'it-IT', 15, "Problema fisico in campo: si teme un guaio muscolare, attimi di apprensione."],
            ['injury', 'en-US', 15, "Play stops: a player is down and the medical staff come on."],
            ['injury', 'en-US', 15, "An injury concern on the pitch: it looks like a muscle problem."],

            // ── yellow_card ─────────────────────────────────────────────────
            ['yellow_card', 'it-IT', 15, "Ammonizione: l'arbitro estrae il giallo, intervento in ritardo."],
            ['yellow_card', 'it-IT', 15, "Cartellino giallo! Fallo tattico e nome sul taccuino."],
            ['yellow_card', 'en-US', 15, "Booking: out comes the yellow for a late challenge."],
            ['yellow_card', 'en-US', 15, "Yellow card! A tactical foul goes into the book."],

            // ── red_card ────────────────────────────────────────────────────
            ['red_card', 'it-IT', 15, "Rosso diretto! La squadra resta in dieci, che episodio."],
            ['red_card', 'en-US', 15, "A straight red! Down to ten men — what a moment."],
        ];

        foreach ($rows as [$type, $lang, $weight, $text]) {
            $this->insert('{{%commentary_template}}', [
                'event_type' => $type,
                'weight'     => $weight,
                'text'       => $text,
                'enabled'    => 1,
                'language'   => $lang,
                'created_at' => $now,
            ]);
        }
    }

    public function safeDown(): void
    {
        echo "m260817_100000_sip0240_commentary_expansion cannot be reverted safely.\n";
    }
}
