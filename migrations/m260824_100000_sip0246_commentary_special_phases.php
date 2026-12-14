<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * SIP-0246: deterministic IT/EN commentary for pre-match milestones and real cup phases.
 * Shootouts are currently emitted as one aggregate event, so no orphan per-kick templates
 * are seeded here.
 */
final class m260824_100000_sip0246_commentary_special_phases extends Migration
{
    public function safeUp(): void
    {
        $now = time();
        foreach ($this->rows() as [$type, $subtype, $gameState, $language, $weight, $text]) {
            $this->insert('{{%commentary_template}}', [
                'event_type' => $type,
                'subtype' => $subtype,
                'game_state' => $gameState,
                'weight' => $weight,
                'text' => $text,
                'enabled' => 1,
                'language' => $language,
                'created_at' => $now,
            ]);
        }
    }

    public function safeDown(): void
    {
        $texts = array_map(static fn(array $row): string => (string) $row[5], $this->rows());
        $this->delete('{{%commentary_template}}', ['text' => $texts]);
    }

    /** @return array<int,array{string,?string,?string,string,int,string}> */
    private function rows(): array
    {
        return [
            // Generic pre-match introduction.
            ['pre_match', null, 'general', 'it-IT', 20, "Benvenuti allo {stadium}: {home_team} e {away_team} completano il riscaldamento davanti a {spectators} spettatori. Meteo {weather}, {field_condition}."],
            ['pre_match', null, 'general', 'it-IT', 20, "Il pubblico prende posto allo {stadium}. {home_team} e {away_team} studiano il terreno: {field_condition}, meteo {weather}."],
            ['pre_match', null, 'general', 'it-IT', 18, "Le squadre sono sul prato per gli ultimi esercizi. {home_team} contro {away_team}, {spectators} presenze attese per {competition}."],
            ['pre_match', null, 'general', 'it-IT', 18, "Cresce il rumore sugli spalti: {home_team} e {away_team} si preparano al calcio d'inizio allo {stadium}."],
            ['pre_match', null, 'general', 'en-US', 20, "Welcome to {stadium}: {home_team} and {away_team} complete their warm-up in front of {spectators} supporters. Weather: {weather}; {field_condition}."],
            ['pre_match', null, 'general', 'en-US', 20, "The crowd is taking its seats at {stadium}. {home_team} and {away_team} inspect the surface: {field_condition}, with {weather}."],
            ['pre_match', null, 'general', 'en-US', 18, "Both teams are out for their final drills. {home_team} face {away_team}, with {spectators} expected for {competition}."],
            ['pre_match', null, 'general', 'en-US', 18, "The noise rises around the ground as {home_team} and {away_team} prepare for kick-off at {stadium}."],

            // League context.
            ['pre_match', 'league', 'general', 'it-IT', 24, "Giornata di campionato allo {stadium}: {home_team} riceve {away_team}. Classifica: {home_rank}; {away_rank}."],
            ['pre_match', 'league', 'general', 'it-IT', 22, "Tre punti in palio e tensione che sale. {home_team} e {away_team} rifiniscono i dettagli prima del via."],
            ['pre_match', 'league', 'general', 'it-IT', 20, "Il campionato porta {away_team} sul campo di {home_team}: circa {spectators} spettatori seguono il riscaldamento."],
            ['pre_match', 'league', 'general', 'it-IT', 20, "Confronto importante per la classifica: {home_team} contro {away_team}, terreno {field_condition}."],
            ['pre_match', 'league', 'general', 'en-US', 24, "League day at {stadium}: {home_team} host {away_team}. Standings: {home_rank}; {away_rank}."],
            ['pre_match', 'league', 'general', 'en-US', 22, "Three points at stake and tension building. {home_team} and {away_team} make their final adjustments."],
            ['pre_match', 'league', 'general', 'en-US', 20, "The league brings {away_team} to {home_team}, with around {spectators} watching the warm-up."],
            ['pre_match', 'league', 'general', 'en-US', 20, "An important league test: {home_team} against {away_team} on {field_condition}."],

            // Friendly context.
            ['pre_match', 'friendly', 'general', 'it-IT', 22, "Amichevole allo {stadium}: {home_team} e {away_team} sfruttano la gara per provare uomini e schemi."],
            ['pre_match', 'friendly', 'general', 'it-IT', 20, "Clima disteso ma ritmo gia alto nel riscaldamento: {home_team} affronta {away_team}."],
            ['pre_match', 'friendly', 'general', 'it-IT', 18, "Test utile per i due allenatori: {home_team} e {away_team} sono quasi pronti a iniziare."],
            ['pre_match', 'friendly', 'general', 'en-US', 22, "Friendly action at {stadium}: {home_team} and {away_team} use the match to test players and ideas."],
            ['pre_match', 'friendly', 'general', 'en-US', 20, "A relaxed setting but a sharp warm-up: {home_team} are about to face {away_team}."],
            ['pre_match', 'friendly', 'general', 'en-US', 18, "A useful test for both coaches as {home_team} and {away_team} get ready to begin."],

            // National Cup context.
            ['pre_match', 'national_cup', 'general', 'it-IT', 26, "Coppa nazionale, gara secca: {home_team} e {away_team} sanno che questa sera non sono ammessi calcoli."],
            ['pre_match', 'national_cup', 'general', 'it-IT', 24, "Atmosfera da eliminazione diretta allo {stadium}. {home_team} contro {away_team}, in palio il passaggio del turno."],
            ['pre_match', 'national_cup', 'general', 'it-IT', 22, "La coppa riempie gli spalti: {spectators} spettatori accompagnano il riscaldamento di {home_team} e {away_team}."],
            ['pre_match', 'national_cup', 'general', 'it-IT', 20, "Novanta minuti, ed eventualmente oltre, per decidere chi avanza: {home_team} sfida {away_team}."],
            ['pre_match', 'national_cup', 'general', 'en-US', 26, "National Cup, single-leg tie: {home_team} and {away_team} know there is no room for calculation tonight."],
            ['pre_match', 'national_cup', 'general', 'en-US', 24, "Knockout atmosphere at {stadium}. {home_team} face {away_team} for a place in the next round."],
            ['pre_match', 'national_cup', 'general', 'en-US', 22, "Cup football fills the stands: {spectators} supporters watch {home_team} and {away_team} warm up."],
            ['pre_match', 'national_cup', 'general', 'en-US', 20, "Ninety minutes, and perhaps more, will decide who advances: {home_team} against {away_team}."],

            // Champions context.
            ['pre_match', 'champions', 'general', 'it-IT', 28, "Notte internazionale allo {stadium}: {home_team} e {away_team} si giocano un posto tra le migliori."],
            ['pre_match', 'champions', 'general', 'it-IT', 26, "La Champions porta un'atmosfera speciale: bandiere sugli spalti e {home_team} contro {away_team}."],
            ['pre_match', 'champions', 'general', 'it-IT', 24, "Sfida tra campioni nazionali: {home_team} ospita {away_team}, tensione alta gia nel tunnel."],
            ['pre_match', 'champions', 'general', 'it-IT', 22, "Serata europea e gara senza ritorno: {home_team} e {away_team} completano il riscaldamento."],
            ['pre_match', 'champions', 'general', 'en-US', 28, "An international night at {stadium}: {home_team} and {away_team} compete for a place among the best."],
            ['pre_match', 'champions', 'general', 'en-US', 26, "Champions Cup atmosphere: flags in the stands and {home_team} preparing to face {away_team}."],
            ['pre_match', 'champions', 'general', 'en-US', 24, "A meeting of national champions: {home_team} host {away_team}, with tension already building in the tunnel."],
            ['pre_match', 'champions', 'general', 'en-US', 22, "A major European night and a single-leg tie: {home_team} and {away_team} finish their warm-up."],

            // Real -15/-10/-5 milestones emitted by worker-go/main.go.
            ['pre_match', null, 'minus_15', 'it-IT', 22, "Quindici minuti al via allo {stadium}. Gli spalti accolgono circa {spectators} spettatori mentre {home_team} e {away_team} iniziano il riscaldamento finale."],
            ['pre_match', null, 'minus_15', 'it-IT', 20, "Mancano quindici minuti: primi cori, squadre sul prato e allenatori concentrati sugli ultimi dettagli."],
            ['pre_match', null, 'minus_15', 'it-IT', 18, "Il conto alla rovescia entra negli ultimi quindici minuti. Meteo {weather}, {field_condition}."],
            ['pre_match', null, 'minus_15', 'en-US', 22, "Fifteen minutes to kick-off at {stadium}. Around {spectators} supporters welcome {home_team} and {away_team} for their final warm-up."],
            ['pre_match', null, 'minus_15', 'en-US', 20, "Fifteen minutes remain: the first chants ring out as both coaches focus on the final details."],
            ['pre_match', null, 'minus_15', 'en-US', 18, "The countdown reaches fifteen minutes. Weather: {weather}; {field_condition}."],
            ['pre_match', null, 'minus_10', 'it-IT', 22, "Dieci minuti al calcio d'inizio. Gli spalti continuano a riempirsi e le squadre completano gli ultimi allunghi."],
            ['pre_match', null, 'minus_10', 'it-IT', 20, "Mancano dieci minuti: i portieri rientrano verso le panchine, gli allenatori richiamano i gruppi."],
            ['pre_match', null, 'minus_10', 'it-IT', 18, "Ultimi palloni del riscaldamento per {home_team} e {away_team}; il pubblico alza il volume."],
            ['pre_match', null, 'minus_10', 'en-US', 22, "Ten minutes to kick-off. The stands keep filling while both teams complete their final sprints."],
            ['pre_match', null, 'minus_10', 'en-US', 20, "Ten minutes remain: the goalkeepers head back toward the benches and the coaches call their groups in."],
            ['pre_match', null, 'minus_10', 'en-US', 18, "The final warm-up balls for {home_team} and {away_team}; the crowd raises the volume."],
            ['pre_match', null, 'minus_5', 'it-IT', 22, "Cinque minuti al via. {home_team} e {away_team} lasciano gli spogliatoi e si raccolgono nel tunnel."],
            ['pre_match', null, 'minus_5', 'it-IT', 20, "Squadre nel tunnel, arbitri pronti: allo {stadium} manca pochissimo al calcio d'inizio."],
            ['pre_match', null, 'minus_5', 'it-IT', 18, "Il pubblico e in piedi per l'ingresso in campo. Tra cinque minuti comincia {home_team}-{away_team}."],
            ['pre_match', null, 'minus_5', 'en-US', 22, "Five minutes to go. {home_team} and {away_team} leave their dressing rooms and gather in the tunnel."],
            ['pre_match', null, 'minus_5', 'en-US', 20, "Teams in the tunnel, officials ready: kick-off is moments away at {stadium}."],
            ['pre_match', null, 'minus_5', 'en-US', 18, "The crowd rises for the teams' entrance. {home_team} against {away_team} begins in five minutes."],

            // Extra time: event emitted at minute 90 by PHP and Go cup engines.
            ['extra_time_start', null, null, 'it-IT', 22, "Parita dopo novanta minuti: {home_team} e {away_team} vanno ai supplementari sul {score_home}-{score_away}."],
            ['extra_time_start', null, null, 'it-IT', 20, "Non bastano i tempi regolamentari. Breve pausa, poi altri trenta minuti per trovare un vincitore."],
            ['extra_time_start', null, null, 'it-IT', 18, "Le squadre si raccolgono attorno alle panchine: cominciano i tempi supplementari."],
            ['extra_time_start', null, null, 'it-IT', 18, "Stanchezza e tensione aumentano: la sfida prosegue oltre il novantesimo."],
            ['extra_time_start', null, null, 'en-US', 22, "Level after ninety minutes: {home_team} and {away_team} enter extra time at {score_home}-{score_away}."],
            ['extra_time_start', null, null, 'en-US', 20, "Regulation time is not enough. A short break, then thirty more minutes to find a winner."],
            ['extra_time_start', null, null, 'en-US', 18, "The players gather around their benches: extra time is about to begin."],
            ['extra_time_start', null, null, 'en-US', 18, "Fatigue and tension rise as the tie moves beyond the ninetieth minute."],
            ['extra_time_start', 'national_cup', null, 'it-IT', 24, "La gara secca di Coppa nazionale resta in equilibrio: si va ai supplementari."],
            ['extra_time_start', 'national_cup', null, 'it-IT', 22, "La Coppa non ammette pareggi: {home_team} e {away_team} devono giocare altri trenta minuti."],
            ['extra_time_start', 'national_cup', null, 'en-US', 24, "The National Cup tie remains level: extra time will decide who stays alive."],
            ['extra_time_start', 'national_cup', null, 'en-US', 22, "The Cup allows no draw: {home_team} and {away_team} must play another thirty minutes."],
            ['extra_time_start', 'champions', null, 'it-IT', 26, "La notte internazionale si allunga: {home_team} e {away_team} entrano nei supplementari."],
            ['extra_time_start', 'champions', null, 'it-IT', 24, "Servono altri trenta minuti nella Champions Cup: equilibrio totale dopo il novantesimo."],
            ['extra_time_start', 'champions', null, 'en-US', 26, "The international night runs longer as {home_team} and {away_team} enter extra time."],
            ['extra_time_start', 'champions', null, 'en-US', 24, "Another thirty minutes are needed in the Champions Cup after a level ninety minutes."],

            // Aggregate shootout result: this is the only shootout event currently emitted.
            ['penalty_shootout', null, null, 'it-IT', 22, "La lotteria dei rigori ha deciso la sfida: {home_team} {home_penalties}-{away_penalties} {away_team}."],
            ['penalty_shootout', null, null, 'it-IT', 20, "Si chiude dal dischetto: serie terminata {home_penalties}-{away_penalties}, esplode la festa dei vincitori."],
            ['penalty_shootout', null, null, 'it-IT', 18, "Nervi, rincorse e parate: i calci di rigore finiscono {home_penalties}-{away_penalties}."],
            ['penalty_shootout', null, null, 'it-IT', 18, "Verdetto ai rigori tra {home_team} e {away_team}: {home_penalties}-{away_penalties}."],
            ['penalty_shootout', null, null, 'en-US', 22, "The shootout settles the tie: {home_team} {home_penalties}-{away_penalties} {away_team}."],
            ['penalty_shootout', null, null, 'en-US', 20, "Decided from the spot: the shootout ends {home_penalties}-{away_penalties} and the winners celebrate."],
            ['penalty_shootout', null, null, 'en-US', 18, "Nerves, run-ups and saves: the penalty shootout finishes {home_penalties}-{away_penalties}."],
            ['penalty_shootout', null, null, 'en-US', 18, "A shootout verdict between {home_team} and {away_team}: {home_penalties}-{away_penalties}."],
            ['penalty_shootout', 'national_cup', null, 'it-IT', 24, "La Coppa nazionale sceglie il suo vincitore ai rigori: {home_penalties}-{away_penalties}."],
            ['penalty_shootout', 'national_cup', null, 'it-IT', 22, "Dramma dal dischetto nella Coppa nazionale: {home_team} {home_penalties}-{away_penalties} {away_team}."],
            ['penalty_shootout', 'national_cup', null, 'en-US', 24, "The National Cup tie finds its winner on penalties: {home_penalties}-{away_penalties}."],
            ['penalty_shootout', 'national_cup', null, 'en-US', 22, "Shootout drama in the National Cup: {home_team} {home_penalties}-{away_penalties} {away_team}."],
            ['penalty_shootout', 'champions', null, 'it-IT', 26, "La Champions Cup si decide dal dischetto: {home_team} {home_penalties}-{away_penalties} {away_team}."],
            ['penalty_shootout', 'champions', null, 'it-IT', 24, "Notte europea risolta ai rigori, con il tabellone della serie sul {home_penalties}-{away_penalties}."],
            ['penalty_shootout', 'champions', null, 'en-US', 26, "The Champions Cup tie is decided from the spot: {home_team} {home_penalties}-{away_penalties} {away_team}."],
            ['penalty_shootout', 'champions', null, 'en-US', 24, "A European night settled on penalties, the shootout ending {home_penalties}-{away_penalties}."],
        ];
    }
}
