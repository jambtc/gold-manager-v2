<?php

declare(strict_types=1);

namespace app\components;

class WorldData
{
    public const FIRST_NAMES = [
        'Alessandro', 'Andrea', 'Antonio', 'Carlo', 'Christian',
        'Davide', 'Emanuele', 'Fabio', 'Federico', 'Francesco',
        'Gabriele', 'Giacomo', 'Giorgio', 'Giovanni', 'Giuseppe',
        'Luca', 'Marco', 'Massimo', 'Matteo', 'Michele',
        'Nicola', 'Paolo', 'Pietro', 'Riccardo', 'Roberto',
        'Salvatore', 'Simone', 'Stefano', 'Tommaso', 'Vincenzo',
        'Alberto', 'Alfredo', 'Angelo', 'Bruno', 'Claudio',
        'Daniele', 'Diego', 'Edoardo', 'Enrico', 'Enzo',
        'Filippo', 'Gianluca', 'Gianni', 'Giulio', 'Igor',
        'Leonardo', 'Lorenzo', 'Luigi', 'Mauro', 'Mirko',
        'Moreno', 'Pasquale', 'Raffaele', 'Renato', 'Rocco',
        'Sergio', 'Silvio', 'Ugo', 'Valentino', 'Vittorio',
        'Adriano', 'Alan', 'Aldo', 'Alessio', 'Alex',
        'Alfio', 'Amedeo', 'Armando', 'Arturo', 'Attilio',
        'Cesare', 'Corrado', 'Cosimo', 'Dario', 'Dino',
        'Domenico', 'Donato', 'Elio', 'Emilio', 'Ernesto',
        'Ettore', 'Eugenio', 'Ezio', 'Fausto', 'Fernando',
        'Flavio', 'Franco', 'Fulvio', 'Gennaro', 'Giordano',
        'Giuliano', 'Guido', 'Ignazio', 'Italo', 'Ivano',
        'Luciano', 'Manlio', 'Mario', 'Nino', 'Orazio',
        'Piero', 'Rino', 'Sandro', 'Tiziano', 'Walter',
    ];

    public const LAST_NAMES = [
        'Rossi', 'Russo', 'Ferrari', 'Esposito', 'Bianchi',
        'Romano', 'Colombo', 'Ricci', 'Marino', 'Greco',
        'Bruno', 'Gallo', 'Conti', 'De Luca', 'Mancini',
        'Costa', 'Giordano', 'Rizzo', 'Lombardi', 'Moretti',
        'Barbieri', 'Fontana', 'Santoro', 'Mariani', 'Rinaldi',
        'Caruso', 'Ferrara', 'Gatti', 'Monti', 'Vitale',
        'Serra', 'Coppola', 'De Santis', 'Marchetti', 'Parisi',
        'Villa', 'Conte', 'Ferraro', 'Longo', 'Martini',
        'Palumbo', 'Sanna', 'Farina', 'Gentile', 'Monaco',
        'Sorrentino', 'Cattaneo', 'Pellegrini', 'Sala', 'Valentini',
        'Bernardi', 'Benedetti', 'Barone', 'Graziani', 'Fiore',
        'Battaglia', 'Leone', 'Amato', 'Testa', 'Orlandi',
        'Bianco', 'De Rosa', 'Ferri', 'Palma', 'Piras',
        'Mazza', 'Grasso', 'Ferretti', 'Riva', 'Brambilla',
        'Caputo', 'Donati', 'Bassi', 'Ruggieri', 'Orlando',
        'Martino', 'Bellini', 'Neri', 'Silvestri', 'Crespi',
        'Carbone', 'Zanetti', 'Gagliardi', 'Lupo', 'Moro',
        'Negri', 'Ravasi', 'Taddei', 'Viviani', 'Cattani',
        'Fontanesi', 'Improta', 'Osti', 'Pagnini', 'Quartieri',
        'Sassoli', 'Ungaro', 'Borrelli', 'Catalano', 'D\'Agostino',
        'Damiani', 'Del Vecchio', 'Fabbri', 'Falco', 'Grassi',
        'Gualtieri', 'Iannone', 'La Rosa', 'Mele', 'Napolitano',
        'Pinto', 'Pugliese', 'Quaglia', 'Ragusa', 'Schiavone',
        'Spada', 'Todaro', 'Troia', 'Vella', 'Zaccaria',
    ];

    public const TEAM_NAMES = [
        'Atletico Riviera', 'FC Montebello', 'Unione Castelforte',
        'Sporting Altavalle', 'Calcio Miramare', 'Torrente FC',
        'Borghetto United', 'Rocca Calcio', 'Stella Adriatica',
        'Aquile Verdi', 'FC Bellariva', 'Città di Montagna',
        'Rapid Colli', 'Pro Vallesana', 'Folgore Litorale',
        'Virtus Pianura', 'Aurora Calcio', 'Fortis Borgo',
        'Polisportiva Trebbia', 'Olimpia Lacuale',
        'Accademia Castellana', 'Dinamica Ponente',
        'FC Portochiaro', 'Leoni del Sud', 'Falchi Neri',
        'Nuova Primavera FC', 'Atletica Collinare',
        'Granata Calcio', 'Biancazzurri Riuniti', 'Arancioni FC',
        'Vigor Meridionale', 'Sporting Fontanelle',
        'Unione Terrazze', 'Calcio Ponterosso',
        'Meteora Calcio', 'FC Vallecalda', 'Ala d\'Argento',
        'Tempesta FC', 'Libertas Calcio', 'Pro Montagna',
        'Azzurri Levante', 'Torri Unite', 'Real Pedemonte',
        'FC Laguna', 'Aquila Bianca', 'Rovers del Nord',
        'Corsa Calcio', 'Martelli FC', 'Balilla Calcio',
        'FC Cenacolo', 'Pionieri United', 'Capo Nera FC',
        'Radici Calcio', 'Ponte Vecchio FC', 'Faro Azzurro',
        'FC Terraverde', 'Sporting Borgate', 'Unione Rivoli',
        'Scintilla Calcio', 'Fiamma Rossa FC',
    ];

    /** SIP-0173 #5: fictional English-style club names for GB-generated leagues. */
    public const TEAM_NAMES_EN = [
        'Ashford United', 'Brookfield Town', 'Millbrook Athletic',
        'Stanmoor Rovers', 'Eastwick City', 'Foxbury Wanderers',
        'Greenhall Albion', 'Harrowgate County', 'Kingsmere United',
        'Larkfield Rangers', 'Marsden Town', 'Norwood Athletic',
        'Oakridge City', 'Pelham Rovers', 'Quarrymoor United',
        'Redcliffe Wanderers', 'Sandhurst Albion', 'Thornbury Town',
        'Underwood Athletic', 'Westmere County', 'Abingdale Rovers',
        'Barnstead United', 'Calderbrook City', 'Denholm Town',
        'Elmsworth Athletic', 'Fenwick Rangers', 'Glastonmere United',
        'Hartwell Wanderers', 'Ivybridge Albion', 'Juniper Vale Town',
        'Knightswood Rovers', 'Linmouth City', 'Marlow Heath United',
        'Northgate Athletic', 'Oxendale Town', 'Penbury Rangers',
        'Ravensmoor United', 'Sutton Vale Wanderers', 'Tilbrook Athletic',
        'Uppermill City', 'Valeford Town', 'Wraxbury United',
        'Yewdale Rovers', 'Bracknell Heath', 'Cliffmere Albion',
        'Dunmore Athletic', 'Eastfold Rangers', 'Forthgate United',
        'Greendale Wanderers', 'Hollowbrook Town', 'Inglemere City',
        'Kettlewell Rovers', 'Longmarsh Athletic', 'Mossbury United',
        'Norbridge Albion', 'Oatlands Town', 'Priorsfield Rangers',
        'Roxby Wanderers', 'Stourmere City', 'Whitecliffe United',
    ];

    /** SIP-0173 #5: fictional French-style club names for FR-generated leagues. */
    public const TEAM_NAMES_FR = [
        'AS Beaumont', 'FC Lessart', 'Racing Vaucelles',
        'Olympique Fontenay', 'Stade Maurville', 'US Clairval',
        'Union Charvonnet', 'CS Mortagne', 'AS Pontorel',
        'FC Valcourt', 'Olympique Brassac', 'Racing Saint-Méloir',
        'Stade Lavernoux', 'US Roquefort-le-Bas', 'Union Ferrand',
        'CS Brieuville', 'AS Montchamps', 'FC Lourmel',
        'Olympique Gardanche', 'Racing Coutières', 'Stade Aubreville',
        'US Lacrouzette', 'Union Pélissier', 'CS Vergnolles',
        'AS Hautecourt', 'FC Quincival', 'Olympique Servignac',
        'Racing Bellecombe', 'Stade Trémolières', 'US Marchamps',
        'Union Sainte-Aulde', 'CS Fontvieux', 'AS Cournanel',
        'FC Estréville', 'Olympique Pradelles', 'Racing Verlinghem',
        'Stade Chasseval', 'US Beaurepaire-le-Bas', 'Union Lartigues',
        'CS Montrazet', 'AS Sourdeval-en-Caux', 'FC Pierrelongue',
        'Olympique Tournefeuille-Sud', 'Racing Joinville-le-Bois', 'Stade Castillon-d\'Oc',
        'US Roybonnet', 'Union Vauclairmont', 'CS Mauvières',
        'AS Plessac', 'FC Combernay', 'Olympique Gravillon',
        'Racing Sainte-Yvonne', 'Stade Lurçat', 'US Brassempouy-Nord',
        'Union Carcanières', 'CS Vallorbe-le-Haut', 'AS Tronchet',
        'FC Mervilliers', 'Olympique Sénoville', 'Racing Béchereau',
    ];

    /** SIP-0173 #5: fictional German-style club names for DE-generated leagues. */
    public const TEAM_NAMES_DE = [
        'SV Lindenbach', '1. FC Rothenfeld', 'FC Steinmark',
        'TSV Eichenau', 'Borussia Wallendorf', 'VfL Birkenheim',
        'VfB Mühlrode', 'SpVgg Falkenstein', 'TuS Hartwiesen',
        'SC Tannenburg', 'SV Grünwiese', '1. FC Aschendorf',
        'FC Brachfeld', 'TSV Hohenrade', 'Borussia Dornbach',
        'VfL Kaltenbrunn', 'VfB Reichenwald', 'SpVgg Sandheim',
        'TuS Moosburg-Ost', 'SC Steinach', 'SV Waldkirchen',
        '1. FC Lichtenrode', 'FC Felsbronn', 'TSV Eberau',
        'Borussia Neumark', 'VfL Hartenstein', 'VfB Birkach',
        'SpVgg Rotenfels', 'TuS Bergheide', 'SC Marbachtal',
        'SV Steinfurth', '1. FC Wendelstein', 'FC Erlenbach',
        'TSV Falkenburg', 'Borussia Talheim', 'VfL Greifenstein',
        'VfB Lautenbach', 'SpVgg Hochwald', 'TuS Auenfeld',
        'SC Rabenstein', 'SV Burgrode', '1. FC Mooshausen',
        'FC Steinwald', 'TSV Friedheim', 'Borussia Eckental',
        'VfL Hagenbrunn', 'VfB Wiesbach', 'SpVgg Rommelshausen',
        'TuS Dornholz', 'SC Falkenrieth', 'SV Untermoos',
        '1. FC Brunnstadt', 'FC Lindholz', 'TSV Sachsenrode',
        'Borussia Heideck', 'VfL Hagenrode', 'VfB Wiesenthal',
        'SpVgg Dornstetten', 'TuS Lindenrode', 'SC Wolfsbach',
    ];

    /** SIP-0173 #5: fictional Spanish-style club names for ES-generated leagues. */
    public const TEAM_NAMES_ES = [
        'CD Almoraima', 'Real Valdecasas', 'UD Montenuevo',
        'Atlético Serranova', 'CF Riomanso', 'Deportivo Peñalba',
        'Unión Cantalejo', 'CD Fuenterroya', 'Real Vallarosa',
        'UD Sierranegra', 'Atlético Olivares del Río', 'CF Montealto',
        'Deportivo Bellaterra-Oeste', 'Unión Castelmoral', 'CD Aldeacampos',
        'Real Pinarejo', 'UD Torreblanca del Pozo', 'Atlético Cuevasanta',
        'CF Villanovela', 'Deportivo Robledosur', 'Unión Lagunares',
        'CD Encinarrubio', 'Real Montecabra', 'UD Berrocalvivo',
        'Atlético Valdemoros', 'CF Sotoverde', 'Deportivo Carraspina',
        'Unión Quintamoreda', 'CD Olivarejo', 'Real Sauceda Alta',
        'UD Penacastro', 'Atlético Riveralta', 'CF Almenares',
        'Deportivo Torrecampo', 'Unión Cerrobravo', 'CD Valdemiranda',
        'Real Cantarranas', 'UD Olmedillo', 'Atlético Fuenllana',
        'CF Mirabueno', 'Deportivo Sierravieja', 'Unión Castropino',
        'CD Pinoseco', 'Real Albamoral', 'UD Cervantares',
        'Atlético Montalcázar', 'CF Robledillo del Mar', 'Deportivo Almendrillo',
        'Unión Castañedo', 'CD Vegabella', 'Real Torremocha del Sol',
        'UD Olivenda', 'Atlético Cabrejas', 'CF Penaranda Vieja',
        'Deportivo Lagunilla', 'Unión Castelnuevo', 'CD Sierranueva',
        'Real Olivardo', 'UD Montefrío del Norte', 'Atlético Valderoble',
    ];

    /**
     * SIP-0173 #5: per-country team name pools, keyed by {@see CountryContext} code.
     * Used by LeagueTeamNameGenerator so generated leagues match their country/locale.
     *
     * @var array<string,string[]>
     */
    public const TEAM_NAME_POOLS = [
        'IT' => self::TEAM_NAMES,
        'GB' => self::TEAM_NAMES_EN,
        'FR' => self::TEAM_NAMES_FR,
        'DE' => self::TEAM_NAMES_DE,
        'ES' => self::TEAM_NAMES_ES,
    ];

    /**
     * SIP-0173 #5: fallback nationality (matches {@see WorldData::randomLastName()}
     * / the name_last table) used to build a country-neutral "FC {Lastname} {n}"
     * name once a country's pool is exhausted.
     *
     * @var array<string,string>
     */
    public const TEAM_NAME_FALLBACK_NATIONALITY = [
        'IT' => 'ITA',
        'GB' => 'ENG',
        'FR' => 'FRA',
        'DE' => 'DEU',
        'ES' => 'ESP',
    ];

    public const CHARACTERS = [
        'grintoso', 'ambizioso', 'razionale', 'diligente', 'corretto',
        'duttile', 'inflessibile', 'introverso', 'carismatico', 'popolare',
        'costante', 'irrequieto', 'egoista', 'fantasioso',
    ];

    /** Nationality weights for random pick (SIP-0070). Sum = 100. */
    private const NAT_WEIGHTS = [
        'ITA' => 25, 'BRA' => 8, 'ARG' => 7, 'ESP' => 7,
        'FRA' => 6,  'DEU' => 6, 'ENG' => 6, 'PRT' => 5,
        'NLD' => 4,  'HRV' => 3, 'SRB' => 3, 'BEL' => 2,
        'COL' => 2,  'URY' => 2, 'MEX' => 2, 'NGA' => 2,
        'SEN' => 2,  'MAR' => 2, 'DZA' => 2, 'USA' => 2,
        'CMR' => 1,  'CHI' => 1, 'JPN' => 1, 'KOR' => 1,
    ];

    public static function pickNationality(): string
    {
        $roll = random_int(1, 100);
        $cum = 0;
        foreach (self::NAT_WEIGHTS as $nat => $w) {
            $cum += $w;
            if ($roll <= $cum) return $nat;
        }
        return 'ITA';
    }

    // ── SIP-0034 / SIP-0070: DB-backed name generation with static array fallback ──

    public static function randomFirstName(string $nationality = 'ITA'): string
    {
        try {
            $name = \Yii::$app->db->createCommand(
                'SELECT name FROM {{%name_first}} WHERE nationality=:nat ORDER BY RAND() LIMIT 1',
                [':nat' => $nationality]
            )->queryScalar();
            if ($name) return (string)$name;
        } catch (\Throwable) {
            // fallback
        }
        return self::FIRST_NAMES[array_rand(self::FIRST_NAMES)];
    }

    public static function randomLastName(string $nationality = 'ITA'): string
    {
        try {
            $name = \Yii::$app->db->createCommand(
                'SELECT name FROM {{%name_last}} WHERE nationality=:nat ORDER BY RAND() LIMIT 1',
                [':nat' => $nationality]
            )->queryScalar();
            if ($name) return (string)$name;
        } catch (\Throwable) {
            // fallback
        }
        return self::LAST_NAMES[array_rand(self::LAST_NAMES)];
    }

    /** Returns a stat profile for a position: [primary, secondary, others] = stat keys. */
    public static function statProfile(string $position): array
    {
        return match ($position) {
            'GK' => [
                'primary'   => ['skill_po'],
                'secondary' => ['skill_rg', 'skill_pa'],
                'low'       => ['skill_df', 'skill_cn', 'skill_cr', 'skill_tc', 'skill_tr'],
            ],
            'DF' => [
                'primary'   => ['skill_df', 'skill_cn'],
                'secondary' => ['skill_tc', 'skill_pa'],
                'low'       => ['skill_po', 'skill_rg', 'skill_cr', 'skill_tr'],
            ],
            'MF' => [
                'primary'   => ['skill_pa', 'skill_rg'],
                'secondary' => ['skill_cn', 'skill_tc'],
                'low'       => ['skill_po', 'skill_df', 'skill_cr', 'skill_tr'],
            ],
            'FW' => [
                'primary'   => ['skill_tr', 'skill_tc'],
                'secondary' => ['skill_cr', 'skill_pa'],
                'low'       => ['skill_po', 'skill_df', 'skill_cn', 'skill_rg'],
            ],
            'WG' => [
                'primary'   => ['skill_cr', 'skill_tc'],
                'secondary' => ['skill_pa', 'skill_tr'],
                'low'       => ['skill_po', 'skill_df', 'skill_cn', 'skill_rg'],
            ],
            default => throw new \InvalidArgumentException("Unknown position: $position"),
        };
    }

    /** 45% R / 40% L / 15% LR — used by all player generators. */
    public static function randomFoot(): string
    {
        $roll = random_int(1, 100);
        if ($roll <= 45) return 'R';
        if ($roll <= 85) return 'L';
        return 'LR';
    }

    /** Age range [min, max] for a position. */
    public static function ageRange(string $position): array
    {
        return match ($position) {
            'GK' => [22, 35],
            'DF' => [20, 32],
            'MF' => [19, 31],
            'FW' => [19, 30],
            'WG' => [19, 30],
            default => [18, 35],
        };
    }

    /** Standard 20-player roster composition. */
    public static function rosterComposition(): array
    {
        return [
            'GK' => 2,
            'DF' => 6,
            'MF' => 6,
            'WG' => 2,
            'FW' => 4,
        ];
    }
}
