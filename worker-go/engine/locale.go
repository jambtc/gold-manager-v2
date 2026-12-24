package engine

// matchLocale holds all user-visible strings for a single language.
// Format verbs (%s, %d) must stay identical across locales.
type matchLocale struct {
	// ── Kickoff ───────────────────────────────────────────────────────────────
	KickoffFallback string // %s (kickoffTeam), %s (otherTeam)
	KickoffNotif    string // %s (home), %s (away)
	KickoffNotifTg  string // %s (home), %s (away)

	// ── Second half ───────────────────────────────────────────────────────────
	SecondHalfFallback  string // %s (kickoffTeam)
	ExtraTimeWait       string
	ExtraTimeStart      string
	ExtraTimeHalfTime   string
	ExtraTimeSecondHalf string
	ShootoutWait        string

	// ── Half time ─────────────────────────────────────────────────────────────
	// variants picked by score situation (0=level, 1=home ahead, 2=away ahead)
	HalfTimeFallbacks []string // each: %s home, %d homeScore, %d awayScore, %s away
	HalfTimeNotif     string   // %s home, %d homeScore, %d awayScore, %s away  (→ Sprintf)
	HalfTimeNotifTg   string

	// ── Full time ─────────────────────────────────────────────────────────────
	FullTimeFallback string // %s home, %d homeScore, %s away, %d awayScore
	FullTimeNotif    string // %s home, %d, %d, %s away
	FullTimeNotifTg  string

	// ── Goal ──────────────────────────────────────────────────────────────────
	GoalWithAssist   string // scorer, assister, minute, home, homeScore, awayScore, away
	GoalNoAssist     string // scorer, team, minute, homeScore, awayScore
	GoalHomeSuspense []string
	GoalAwaySuspense []string

	GoalNotifScorer     string // scorer, minute, homeScore, awayScore
	GoalNotifScorerTg   string
	GoalNotifConceded   string // minute, home, homeScore, awayScore, away
	GoalNotifConcededTg string

	// ── Near miss / GK save ───────────────────────────────────────────────────
	NearMissHome []string // %s shooter
	NearMissAway []string // %s shooter
	GkSaveHome   []string // %s gk, %s shooter
	GkSaveAway   []string // %s gk, %s shooter

	// ── Midfield / attack ─────────────────────────────────────────────────────
	MidfieldPhrases []string // %s player
	AttackPhrases   []string // %s player

	// ── Set pieces ────────────────────────────────────────────────────────────
	CornerPhrases []string // %s team, %s player
	FreekickAward string   // %s team, %s player
	PenaltyAward  string   // %s team, %s player

	// SIP-0297: narrative-only setup tick before the set-piece resolves.
	FreekickSetup string // %s gk, %s taker
	PenaltySetup  string // %s gk, %s taker
	CornerSetup   string // %s taker (or corner target)

	PenaltyScored string // %s player, %s home, %d homeScore, %d awayScore, %s away
	PenaltySaved  string // %s gk, %s player
	PenaltyMissed string // %s player
	// SIP-0208: talent-flavoured variants
	PenaltyScoredComposure string // %s player, %s home, %d homeScore, %d awayScore, %s away — freddezza
	PenaltySavedReflex     string // %s gk, %s player — riflessi

	// ── Penalty shootout ──────────────────────────────────────────────────────
	ShootoutStart string // %s first team
	ShootoutTaker string // %s player, %s team
	ShootoutGoal  string // %s player, %d home pens, %d away pens
	ShootoutSaved string // %s gk, %s player, %d home pens, %d away pens
	ShootoutMiss  string // %s player, %d home pens, %d away pens

	FreekickScored  string // %s player, %s home, %d homeScore, %d awayScore, %s away
	FreekickSaved   string // %s gk, %s player
	FreekickMissed  string // %s player
	FreekickCleared string // %s player

	CornerScored  string // %s player, %s home, %d homeScore, %d awayScore, %s away
	CornerSaved   string // %s gk, %s player
	CornerMissed  string // %s player
	CornerCleared string // %s player

	// ── Cards ─────────────────────────────────────────────────────────────────
	RedCard    string // %s player
	YellowCard string // %s player

	// ── Discipline notification (SIP-0171) ────────────────────────────────────
	CardReasonSecondYellow string // red card (second yellow) reason label
	CardReasonYellowBan    string // %d yellow count -> suspension reason label
	DisciplineNotifTitle   string // %s playerName, %s reason
	DisciplineNotifBody    string // %d matches
	DisciplineNotifTg      string // %s playerName, %s reason, %d matches

	// ── Injury ────────────────────────────────────────────────────────────────
	InjurySeverity []string // [minor, medium, severe]
	InjuryEvent    string   // %s player, %s severity, %d weeks

	// ── Injury notification (SIP-0171) ────────────────────────────────────────
	InjuryNotifTitle string // %s playerName, %s severity
	InjuryNotifBody  string // %d weeks
	InjuryNotifTg    string // %s playerName, %s severity, %d weeks

	// ── Substitution / effort ─────────────────────────────────────────────────
	Substitution string // %s out, %s in
	EffortChange string // %s team, %d pct
	TacticChange string // %s team
	EffortUp     string // %s team
	EffortDown   string // %s team

	// ── Standing ──────────────────────────────────────────────────────────────
	StandingNA      string
	StandingPos     string // %d pos, %d pts
	StandingPosFull string // %d pos, %d total, %d pts

	// ── Weather ───────────────────────────────────────────────────────────────
	// SIP-0315: keyed by the stable fixture.weather code.
	Weather map[string]weatherOption

	// ── Man of the Match ──────────────────────────────────────────────────────
	MotmNotifTitle string // %s playerName, %.1f rating
	MotmNotifBody  string // %s playerName, %.1f rating, %s homeTeam, %d, %d, %s awayTeam

	// ── Offside trap chronicle ────────────────────────────────────────────────
	OffsideTrapFail    []string // %s attacker name
	OffsideTrapSuccess []string // %s attacker name

	// ── Man marking chronicle ─────────────────────────────────────────────────
	ManMarkingStop []string // %s defender name, %s attacker name

	// SIP-0208 Phase 3: duel-talent chronicle events.
	TalentDribbling   []string // %s attacker name
	TalentMarkingStop []string // %s defender name, %s attacker name
	TalentSpeedBreak  []string // %s attacker name
	TalentHeadingOpen []string // %s attacker name
	TalentVision      []string // %s attacker name
	TalentCreativity  []string // %s attacker name
	TalentFinishing   []string // %s scorer name
	TalentReflexSave  []string // %s goalkeeper name
	TalentComposure   []string // %s player name
	TalentSetPiece    []string // %s taker name
	TalentHeadingGoal []string // %s scorer name

	// ── Misc ──────────────────────────────────────────────────────────────────
	PlayerFallback string
}

type weatherOption struct{ label, field string }

func getLocale(lang string) matchLocale {
	if lang == "en-US" {
		return localeEN
	}
	return localeIT
}

// ── English ───────────────────────────────────────────────────────────────────

var localeEN = matchLocale{
	KickoffFallback: "Kickoff! %s gets the ball rolling against %s.",
	KickoffNotif:    "Kickoff: %s vs %s",
	KickoffNotifTg:  "🏁 <b>Kickoff</b>: %s vs %s",

	SecondHalfFallback:  "The referee blows for the second half — %s kicks off!",
	ExtraTimeWait:       "Level after 90 minutes. The teams catch their breath while extra time approaches.",
	ExtraTimeStart:      "Extra time begins. Thirty minutes remain to find a winner.",
	ExtraTimeHalfTime:   "End of the first period of extra time. The teams change ends at 105 minutes.",
	ExtraTimeSecondHalf: "The second period of extra time begins. Fifteen minutes remain.",
	ShootoutWait:        "Still level after extra time. The penalty takers gather: the shootout is moments away.",

	HalfTimeFallbacks: []string{
		"Half time: %s %d-%d %s. An even first half — anything could happen.",
		"Half time: %s %d-%d %s. The home side holds the advantage going into the break.",
		"Half time: %s %d-%d %s. The visitors lead — the hosts need to respond.",
	},
	HalfTimeNotif:   "Half time: %s %d–%d %s",
	HalfTimeNotifTg: "🔔 <b>Half time</b>: %s %d–%d %s",

	FullTimeFallback: "Full time! That's all folks! %s %d – %s %d.",
	FullTimeNotif:    "Final: %s %d–%d %s",
	FullTimeNotifTg:  "🏁 <b>Final</b>: %s %d–%d %s",

	GoalWithAssist: "GOAL! %s, assisted by %s in minute %d! %s %d-%d %s!",
	GoalNoAssist:   "GOAL! %s scores for %s in minute %d! Score: %d-%d!",
	GoalHomeSuspense: []string{
		"Thunderous strike from distance…",
		"Relentless pressure — shot on target!",
		"Attacker bursts into the box…",
		"Low cross, deflection — danger!",
		"Solo run, cuts inside — fires!",
		"Header from the corner, powerful attempt!",
		"One-two on the edge of the area — finish!",
		"Keeper off his line — lobbed attempt!",
	},
	GoalAwaySuspense: []string{
		"The visitors make their move — shot!",
		"Lightning counter-attack — finish!",
		"Cross from the flank, keeper scrambling…",
		"Curling effort toward the far post…",
		"Striker latches onto a through ball!",
		"Long-range rocket — keeper rooted!",
		"Clinical break — one-on-one with the keeper!",
		"Whipped cross, first-time volley!",
	},

	GoalNotifScorer:     "GOAL! %s scores in minute %d! %d–%d",
	GoalNotifScorerTg:   "⚽ <b>GOAL!</b> %s in minute %d! %s %d–%d %s",
	GoalNotifConceded:   "Goal conceded in minute %d: %s %d–%d %s",
	GoalNotifConcededTg: "😰 <b>Goal conceded</b> in minute %d! %s %d–%d %s",

	NearMissHome: []string{
		"%s fires wide — so close!",
		"%s's shot rattles the woodwork!",
		"%s curls one just over the bar.",
		"Incredible chance for %s — blazed over!",
		"%s strikes sweetly but it's straight at the keeper.",
		"A diving header from %s — millimetres wide!",
	},
	NearMissAway: []string{
		"The visitors go close — %s can't believe it!",
		"%s's long-range effort clips the post!",
		"Near miss! %s puts it just over.",
		"%s had a golden chance — wasted!",
		"The crossbar saves the hosts — %s left frustrated.",
		"A thunderbolt from %s — inches wide!",
	},
	GkSaveHome: []string{
		"%s flies across to deny %s! Brilliant stop!",
		"%s tips it around the post — denies %s magnificently!",
		"%s stands tall and blocks the effort from %s.",
		"Instinct stop from %s — %s was clean through!",
		"Point-blank save! %s smothers the shot from %s.",
	},
	GkSaveAway: []string{
		"%s answers the call — saves from %s!",
		"%s flies to his left — %s can't believe it!",
		"Superb reflexes from %s — keeps out %s.",
		"%s reads it perfectly and catches %s's effort.",
		"Keeper's delight — %s parries away %s's low drive.",
	},

	MidfieldPhrases: []string{
		"%s spreads the play calmly. The teams feel each other out.",
		"%s keeps it simple — a quieter spell in midfield.",
		"%s wins the ball and launches the move.",
		"%s circulates the ball — possession without real threat.",
		"%s wins the challenge — the press is on!",
		"%s zips the ball around the middle third.",
		"%s threads a clever pass — intercepted.",
		"%s slows the tempo — both sides catching their breath.",
		"%s battles hard in the centre — neither side giving an inch.",
	},
	AttackPhrases: []string{
		"%s surges forward but is halted by the defence.",
		"%s bursts through — powerful shot blocked.",
		"%s tests the keeper from distance — straight at him.",
		"%s receives the cross — just fails to connect.",
		"%s receives in the box but the angle is too tight.",
		"%s chases the through ball — offside flag raised.",
		"%s dribbles past one defender but loses it in the area.",
	},

	CornerPhrases: []string{
		"Corner for %s! %s steps up to deliver.",
		"%s wins a corner! %s takes the dead ball.",
		"%s earns the corner — %s swings it in.",
		"Set piece for %s — corner kick. %s on the ball.",
		"Corner for %s — %s curls it in from the flag.",
	},
	FreekickAward: "Free kick awarded to %s. %s shapes to deliver.",
	PenaltyAward:  "Penalty! %s point to the spot — %s gets the ball.",

	FreekickSetup: "%s lines up the wall as %s steps back to strike.",
	PenaltySetup:  "%s plants himself on the line as %s stares down the spot.",
	CornerSetup:   "Markers are set inside the box as %s prepares to deliver.",

	PenaltyScored:          "%s steps up and calmly converts! %s %d-%d %s.",
	PenaltySaved:           "%s guesses right and saves %s's penalty! Incredible stop!",
	PenaltyMissed:          "%s blazes the penalty over the bar! Huge let-off.",
	PenaltyScoredComposure: "Ice-cold from the spot — %s never flinches and buries it! %s %d-%d %s.",
	PenaltySavedReflex:     "Cat-like reflexes! %s flies across and claws out %s's penalty!",
	ShootoutStart:          "The shootout begins. %s will take the first penalty.",
	ShootoutTaker:          "%s walks to the spot for %s and places the ball.",
	ShootoutGoal:           "%s scores. The shootout is now %d-%d.",
	ShootoutSaved:          "%s reads it and saves from %s! The shootout remains %d-%d.",
	ShootoutMiss:           "%s misses the target! The shootout remains %d-%d.",

	FreekickScored:  "Exquisite free kick from %s — over the wall and in! %s %d-%d %s.",
	FreekickSaved:   "%s pushes the free kick around the post — %s denied.",
	FreekickMissed:  "%s's free kick drifts narrowly wide.",
	FreekickCleared: "Free kick from %s — defence heads it clear.",

	CornerScored:  "Near-post flick — %s steals it and scores! %s %d-%d %s.",
	CornerSaved:   "%s claims the corner with authority — %s denied.",
	CornerMissed:  "Corner whipped in by %s — header skims the bar.",
	CornerCleared: "Corner from %s — the defence scrambles it away.",

	RedCard:    "%s is sent off for a second yellow! Down to ten men.",
	YellowCard: "Yellow card for %s — the referee has his name.",

	CardReasonSecondYellow: "red card (second yellow)",
	CardReasonYellowBan:    "yellow card #%d — suspension",
	DisciplineNotifTitle:   "%s suspended (%s)",
	DisciplineNotifBody:    "Misses %d match(es)",
	DisciplineNotifTg:      "🟥 <b>%s</b> suspended (%s) — misses %d match(es)",

	InjurySeverity: []string{"minor", "moderate", "serious"},
	InjuryEvent:    "%s goes down — %s injury. Out for %d week(s).",

	InjuryNotifTitle: "%s injured: %s",
	InjuryNotifBody:  "Out for %d week(s)",
	InjuryNotifTg:    "🏥 <b>%s</b> injured (%s) — out for %d week(s)",

	Substitution: "Substitution: %s comes off, %s enters the fray.",
	EffortChange: "%s adjusts pressing to %d%%.",
	TacticChange: "%s reshapes the side from the touchline.",
	EffortUp:     "(%s pushes up the intensity.)",
	EffortDown:   "(%s manages the energy levels.)",

	StandingNA:      "standing unavailable",
	StandingPos:     "%d. place, %d pts",
	StandingPosFull: "%d/%d, %d pts",

	Weather: map[string]weatherOption{
		"sunny":    {"sunny", "dry and fast pitch"},
		"overcast": {"overcast", "firm, even surface"},
		"windy":    {"windy", "swirling wind across the pitch"},
		"rain":     {"rainy", "heavy, slippery pitch"},
		"fog":      {"foggy", "low visibility on the pitch"},
		"cold":     {"cold", "frozen turf, tricky footing"},
	},

	MotmNotifTitle: "Man of the Match: %s (%.1f)",
	MotmNotifBody:  "%s rated %.1f — best on the pitch. %s %d–%d %s.",

	PlayerFallback: "a player",

	OffsideTrapFail: []string{
		"%s exploits the offside trap — the defensive line was caught out!",
		"The offside trap fails! %s was onside and breaks through.",
		"Untrained trap — %s times the run perfectly and surges past the last defender.",
	},
	OffsideTrapSuccess: []string{
		"Offside! %s is caught by the trap — the linesman's flag goes up.",
		"The offside trap springs perfectly — %s is ruled out.",
		"Brilliant defensive line — %s is caught offside by centimetres.",
	},
	ManMarkingStop: []string{
		"%s shuts down %s with a perfectly timed challenge.",
		"Man-for-man coverage pays off — %s tracks %s out of the game.",
		"%s neutralises %s with relentless man marking.",
	},
	TalentDribbling: []string{
		"%s dances past the defender with a brilliant dribble.",
		"%s is unstoppable on the ball, nobody can stop him.",
	},
	TalentMarkingStop: []string{
		"%s reads it perfectly — tight marking shuts down %s.",
		"%s times the tackle to perfection, no way through for %s.",
	},
	TalentSpeedBreak: []string{
		"%s burns the defence with blistering pace on the counter.",
		"%s leaves the defence standing with pure speed.",
	},
	TalentHeadingOpen: []string{
		"%s rises highest to win it in the air, a powerful header.",
		"%s dominates the aerial duel on the cross.",
	},
	TalentVision: []string{
		"%s threads an illuminating through ball to unlock the defence.",
		"%s spots the killer pass no one else saw.",
	},
	TalentCreativity: []string{
		"%s conjures a moment of pure invention.",
		"%s carves the defence open with a flash of creativity.",
	},
	TalentFinishing: []string{
		"%s turns the chance into a goal with elite finishing.",
		"%s finds the corner with a clinical finish.",
	},
	TalentReflexSave: []string{
		"%s reacts instantly and makes an exceptional reflex save.",
		"Lightning reflexes from %s keep the ball out.",
	},
	TalentComposure: []string{
		"%s stays ice-cold at the decisive moment.",
		"%s shows total composure under pressure.",
	},
	TalentSetPiece: []string{
		"%s delivers the set piece with outstanding precision.",
		"A masterful dead-ball delivery from %s creates the danger.",
	},
	TalentHeadingGoal: []string{
		"%s dominates in the air and powers the header home.",
		"Perfect timing from %s: an unstoppable header.",
	},
}

// ── Italian ───────────────────────────────────────────────────────────────────

var localeIT = matchLocale{
	KickoffFallback: "Calcio d'inizio! %s muove il primo pallone contro %s.",
	KickoffNotif:    "Calcio d'inizio: %s vs %s",
	KickoffNotifTg:  "🏁 <b>Calcio d'inizio</b>: %s vs %s",

	SecondHalfFallback:  "Si riprende! L'arbitro fischia il via del secondo tempo — palla a %s.",
	ExtraTimeWait:       "Parita dopo 90 minuti. Le squadre riprendono fiato mentre si preparano i supplementari.",
	ExtraTimeStart:      "Iniziano i tempi supplementari. Restano trenta minuti per trovare un vincitore.",
	ExtraTimeHalfTime:   "Finisce il primo tempo supplementare. Al 105' le squadre cambiano campo.",
	ExtraTimeSecondHalf: "Inizia il secondo tempo supplementare. Restano quindici minuti.",
	ShootoutWait:        "La parita resiste dopo i supplementari. I rigoristi si raccolgono: tra poco iniziera la serie dal dischetto.",

	HalfTimeFallbacks: []string{
		"Intervallo: %s %d-%d %s. Primo tempo equilibrato, partita apertissima.",
		"Intervallo: %s %d-%d %s. La squadra di casa comanda al riposo.",
		"Intervallo: %s %d-%d %s. Gli ospiti avanti — i padroni di casa devono reagire.",
	},
	HalfTimeNotif:   "Intervallo: %s %d–%d %s",
	HalfTimeNotifTg: "🔔 <b>Intervallo</b>: %s %d–%d %s",

	FullTimeFallback: "Triplice fischio! Finisce qui! %s %d – %s %d.",
	FullTimeNotif:    "Finale: %s %d–%d %s",
	FullTimeNotifTg:  "🏁 <b>Finale</b>: %s %d–%d %s",

	GoalWithAssist: "GOL! %s su assist di %s al minuto %d! %s %d-%d %s!",
	GoalNoAssist:   "GOL! %s segna per %s al minuto %d! Risultato: %d-%d!",
	GoalHomeSuspense: []string{
		"Conclusione potente dalla distanza…",
		"Azione insistita: tiro in porta!",
		"Percussione di un attaccante verso l'area…",
		"Cross basso, deviazione — pericolo!",
		"Azione personale, rientra sul destro e calcia!",
		"Colpo di testa imperioso sul secondo palo!",
		"Triangolo sull'area piccola — conclusione!",
		"Portiere fuori dai pali — tentativo a scavalcarlo!",
	},
	GoalAwaySuspense: []string{
		"L'ospite si fa pericoloso: tiro!",
		"Ripartenza veloce — conclusione!",
		"Cross dalla fascia, il portiere in uscita…",
		"Tiro a giro verso l'angolino…",
		"Attaccante lanciato in profondità!",
		"Missile dal limite — portiere immobile!",
		"Uno contro uno con il portiere!",
		"Cross teso, conclusione al volo!",
	},

	GoalNotifScorer:     "GOL! %s segna al minuto %d! %d–%d",
	GoalNotifScorerTg:   "⚽ <b>GOL!</b> %s al minuto %d! %s %d–%d %s",
	GoalNotifConceded:   "Gol subito al minuto %d: %s %d–%d %s",
	GoalNotifConcededTg: "😰 <b>Gol subito</b> al minuto %d! %s %d–%d %s",

	NearMissHome: []string{
		"%s calcia ma non trova la porta! Che occasione sprecata.",
		"%s colpisce il palo! Il legno dice no.",
		"%s manda il pallone di poco fuori.",
		"Incredibile chance per %s — palla sul fondo!",
		"%s calcia bene ma il portiere devia.",
		"Colpo di testa di %s — di un soffio a lato!",
	},
	NearMissAway: []string{
		"Pericolo sventato! %s degli ospiti non inquadra la porta.",
		"Traversa! %s non ci crede.",
		"Vicino al gol! %s spedisce fuori di poco.",
		"%s aveva la porta spalancata — occasione buttata!",
		"Il palo salva la squadra di casa — %s sbuffa.",
		"Potente destro di %s — di un niente a lato!",
	},
	GkSaveHome: []string{
		"%s vola e para! %s non riesce a battere il portiere.",
		"%s manda il pallone in angolo — %s rimane incredulo!",
		"%s si distende e blocca il tiro di %s.",
		"Riflesso felino di %s — %s era solo davanti a lui!",
		"Parata ravvicinata! %s soffoca il tiro di %s.",
	},
	GkSaveAway: []string{
		"%s risponde presente! Para il tiro di %s.",
		"%s vola alla sua sinistra — %s fermato!",
		"Riflessi prontissimi di %s — nega il gol a %s.",
		"%s legge la traiettoria e blocca il tiro di %s.",
		"Parata di piede di %s — %s protesta.",
	},

	MidfieldPhrases: []string{
		"%s smista la palla a centrocampo. Le squadre si studiano.",
		"%s rallenta i ritmi — fase interlocutoria a centrocampo.",
		"%s recupera palla e lancia la manovra.",
		"%s gestisce il possesso senza creare pericoli.",
		"%s vince il contrasto — pressing alto!",
		"%s fa girare la palla a centrocampo.",
		"%s innesca il compagno — intercettato.",
		"%s abbassa i ritmi — le squadre rifiatano.",
		"%s in un duello serrato in mezzo — nessuno cede.",
	},
	AttackPhrases: []string{
		"%s accelera ma viene fermato dalla difesa.",
		"Percussione di %s: conclusione bloccata.",
		"%s prova il tiro dalla distanza — deviato.",
		"Cross dalla fascia, %s non arriva di testa.",
		"%s riceve in area ma l'angolo è chiuso.",
		"Passaggio filtrante per %s — bandiera alzata.",
		"%s salta un avversario ma perde il pallone in area.",
	},

	CornerPhrases: []string{
		"Calcio d'angolo per %s! %s va a battere dalla bandierina.",
		"%s guadagna il corner! %s sistema il pallone.",
		"%s conquista l'angolo — %s batte dalla bandierina.",
		"Corner per %s — %s pronto a crossare dalla bandierina.",
		"Palla in angolo per %s — %s si avvicina alla bandierina.",
	},
	FreekickAward: "Calcio di punizione per %s: %s sistema il pallone.",
	PenaltyAward:  "Rigore per %s! %s prende il pallone e si prepara dal dischetto.",

	FreekickSetup: "%s si piazza tra i pali mentre %s arretra per calciare la punizione.",
	PenaltySetup:  "%s si piazza sulla linea di porta mentre %s fissa il dischetto.",
	CornerSetup:   "I difensori si posizionano in area mentre %s si prepara a battere il corner.",

	PenaltyScored:          "Dal dischetto %s resta freddo e segna! %s %d-%d %s.",
	PenaltySaved:           "%s intuisce il rigore e para il tiro di %s! Parata strepitosa!",
	PenaltyMissed:          "%s calcia il rigore ma non trova lo specchio. Errore pesante!",
	PenaltyScoredComposure: "Sangue freddo glaciale dal dischetto — %s non trema e la mette dentro! %s %d-%d %s.",
	PenaltySavedReflex:     "Riflessi felini! %s vola e respinge il rigore di %s!",
	ShootoutStart:          "Comincia la serie dal dischetto. Il primo rigore sara battuto da %s.",
	ShootoutTaker:          "%s raggiunge il dischetto per %s e sistema il pallone.",
	ShootoutGoal:           "%s segna. La serie e ora sul %d-%d.",
	ShootoutSaved:          "%s intuisce e para il rigore di %s! La serie resta sul %d-%d.",
	ShootoutMiss:           "%s non trova la porta! La serie resta sul %d-%d.",

	FreekickScored:  "Punizione perfetta di %s: palla oltre la barriera e gol! %s %d-%d %s.",
	FreekickSaved:   "%s respinge la punizione di %s.",
	FreekickMissed:  "Punizione di %s fuori di poco.",
	FreekickCleared: "Punizione battuta da %s, la difesa libera l'area.",

	CornerScored:  "Corner tagliato, %s anticipa tutti e segna! %s %d-%d %s.",
	CornerSaved:   "%s esce sul corner e salva la porta, anticipando %s.",
	CornerMissed:  "Corner battuto da %s, colpo di testa fuori di poco.",
	CornerCleared: "Corner di %s, respinta della difesa sul primo palo.",

	RedCard:    "%s espulso per doppio giallo! La squadra rimane in dieci.",
	YellowCard: "Cartellino giallo per %s! L'arbitro lo ammonisce.",

	CardReasonSecondYellow: "rosso (doppio giallo)",
	CardReasonYellowBan:    "%d° giallo — squalifica",
	DisciplineNotifTitle:   "%s squalificato (%s)",
	DisciplineNotifBody:    "Salta %d gara/e",
	DisciplineNotifTg:      "🟥 <b>%s</b> squalificato (%s) — salta %d gara/e",

	InjurySeverity: []string{"lieve", "medio", "grave"},
	InjuryEvent:    "%s si accascia a terra — infortunio %s. Fuori per %d settimane.",

	InjuryNotifTitle: "%s infortunato: %s",
	InjuryNotifBody:  "Fuori %d settimane",
	InjuryNotifTg:    "🏥 <b>%s</b> infortunato (%s) — fuori %d settimane",

	Substitution: "Sostituzione: esce %s, entra %s.",
	EffortChange: "%s modifica l'impegno a %d%%.",
	TacticChange: "%s interviene dalla panchina e ridisegna l'assetto.",
	EffortUp:     "(%s alza l'impegno.)",
	EffortDown:   "(%s gestisce le energie.)",

	StandingNA:      "classifica non disponibile",
	StandingPos:     "%d° posto, %d punti",
	StandingPosFull: "%d°/%d, %d punti",

	Weather: map[string]weatherOption{
		"sunny":    {"soleggiato", "terreno asciutto e rapido"},
		"overcast": {"nuvoloso", "manto regolare e compatto"},
		"windy":    {"ventoso", "vento a raffiche sul terreno di gioco"},
		"rain":     {"piovoso", "terreno pesante e scivoloso"},
		"fog":      {"nebbioso", "scarsa visibilità in campo"},
		"cold":     {"freddo", "terreno ghiacciato, appoggi incerti"},
	},

	MotmNotifTitle: "MVP della partita: %s (%.1f)",
	MotmNotifBody:  "%s valutato %.1f — migliore in campo. %s %d–%d %s.",

	PlayerFallback: "un giocatore",

	OffsideTrapFail: []string{
		"%s sfrutta il fuorigioco male impostato — la linea difensiva lascia troppo spazio!",
		"Il fuorigioco non funziona! %s era in gioco e sfonda.",
		"Difesa fuori sincronia — %s azzecca i tempi e supera l'ultimo difensore.",
	},
	OffsideTrapSuccess: []string{
		"Fuorigioco! %s resta incastrato — il guardalinee alza la bandierina.",
		"Fuorigioco perfetto — %s è in posizione irregolare.",
		"Linea difensiva calibrata — %s è colto in fuorigioco per questione di centimetri.",
	},
	ManMarkingStop: []string{
		"%s chiude %s con un intervento perfettamente calibrato.",
		"La marcatura a uomo paga — %s segue %s come un'ombra e lo annulla.",
		"%s neutralizza %s con una marcatura a uomo impeccabile.",
	},
	TalentDribbling: []string{
		"%s salta l'uomo con un dribbling strepitoso.",
		"%s è indemoniato con la palla, nessuno riesce a fermarlo.",
	},
	TalentMarkingStop: []string{
		"%s chiude %s in marcatura, ottima lettura difensiva.",
		"%s anticipa %s alla perfezione, non gli lascia scampo.",
	},
	TalentSpeedBreak: []string{
		"%s brucia la difesa in ripartenza, irraggiungibile.",
		"%s scatta via in contropiede, nessuno può stargli dietro.",
	},
	TalentHeadingOpen: []string{
		"%s stacca imperioso di testa sul cross, che incornata.",
		"%s domina il gioco aereo e vince il duello sul traversone.",
	},
	TalentVision: []string{
		"%s pesca l'assente con un filtrante illuminante.",
		"%s vede il passaggio che nessun altro aveva visto.",
	},
	TalentCreativity: []string{
		"%s inventa una giocata di pura fantasia.",
		"%s apre la difesa con un lampo di creatività.",
	},
	TalentFinishing: []string{
		"%s trasforma l'occasione in gol con una finalizzazione perfetta.",
		"%s trova l'angolo con una conclusione da vero finalizzatore.",
	},
	TalentReflexSave: []string{
		"%s reagisce in un istante e salva con riflessi eccezionali.",
		"Riflessi fulminei di %s: il pallone non passa.",
	},
	TalentComposure: []string{
		"%s resta glaciale nel momento decisivo.",
		"%s mostra grande freddezza sotto pressione.",
	},
	TalentSetPiece: []string{
		"%s disegna il calcio piazzato con precisione straordinaria.",
		"Battuta magistrale di %s: nasce un pericolo concreto.",
	},
	TalentHeadingGoal: []string{
		"%s domina nel gioco aereo e schiaccia il pallone in rete.",
		"Tempo di stacco perfetto per %s: colpo di testa imprendibile.",
	},
}
