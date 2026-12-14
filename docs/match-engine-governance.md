# Match Engine Governance

> Ultimo aggiornamento: 2026-06-08
> Riferimento: SIP-0105

## Fonte di verità

**Il Go engine (`worker-go/engine/match.go`) è l'unico motore autorizzato per:**

- partite ufficiali di campionato
- fixture live con streaming SSE
- fixture simulate automaticamente dall'orchestratore
- aggiornamento risultati competitivi e classifica

**Il PHP engine (`components/MatchEngine.php`) è autorizzato esclusivamente per:**

- Primavera / Youth League — simulazione istantanea (non live, niente SSE)
- tool diagnostici e test admin non competitivi
- test unitari legacy

Nessun nuovo codice deve usare il PHP engine per fixture ufficiali o live.

> ## ✅ Violazione chiusa (2026-07-17)
>
> Per sei settimane `game.run_fixtures` ha eseguito un **tick completo del motore PHP** su
> tutte le partite di campionato in corso, ogni 5 minuti, in parallelo al Go che ticca ogni
> 5 secondi: circa **1 minuto ogni 90** girava sulle formule legacy — senza lane matchup,
> `style_fit`, `lane_role_fit`. Non un minuto in piu': fisica diversa su una frazione della
> partita. Il job fu schedulato il 2026-06-02, quando il PHP era l'unico motore; SIP-0105
> dichiaro' il Go source of truth il 2026-06-06 e **nessuno lo spense**.
>
> Rimossi: il job, la mappatura nel runner Go, `/orchestrator/run-fixtures`,
> `OrchestratorTaskBridge::runFixtures()`, `GameController::actionRunFixtures()` e la
> registrazione nel cron legacy. Il tick PHP non e' piu' raggiungibile per le fixture
> ufficiali: non basta disabilitarlo, la strada non esiste piu'.
>
> Il blocco temuto — "il tick PHP e' l'unico che consuma le `pending_*_actions`" — si e'
> rivelato falso alla verifica: `LiveActionController::actionTactic()` scrive **direttamente
> sullo snapshot** della fixture, che e' cio' che il Go legge. Mancava pero' il `case
> "tactic"` nel command loop del Go, che ingoiava il comando marcandolo `processed`: il
> cambio si applicava ma non compariva nel feed live. Ora il case esiste e l'evento c'e'.
>
> **AI live della CPU: riscritta in Go** il 2026-07-17 (`worker-go/engine/cpu_live_ai.go`).
> Girava solo nel tick PHP, tramite le `pending_*_actions`. Ora la CPU emette `match_command`
> come un allenatore umano e il command loop li esegue: una sola strada di decisione, una
> sola di esecuzione, per giocatore e CPU. La reattivita' non dipende piu' da tier e
> posizione in classifica ma dall'**allenatore** (`staff.efficiency`, continuo), mentre lo
> `playing_style` sceglie *quale* tattica. Vedi `docs/game-formulas.md`.
>
> Analisi completa: `docs/analysis/2026-07-17-audit-dichiarato-vs-reale.md`.

---

## Entrypoint partita — censimento

| Entrypoint | Engine | Tipo partita | Aggiorna classifica | Live/SSE | Note |
|---|---|---|---|---|---|
| Go worker `processActiveMatches()` | **Go** | campionato, coppa | sì | sì | source of truth |
| Orchestratore `game.run_youth_fixtures` → `/orchestrator/run-youth-fixtures` | **PHP** | youth (Primavera) | sì | no | istantaneo, 1h prima del senior |
| `GameController::actionRunYouthFixtures()` | **PHP** | youth only | sì | no | chiamato dall'orchestratore |
| `GameController::actionSimulateFixture()` | PHP | test/admin | no | no | solo ambienti dev |
| `GameController::actionFriendly()` | PHP | amichevole | no | no | niente classifica |
| `GameController::actionBatchFriendly()` | PHP | amichevole batch | no | no | diagnostica/calibrazione |
| `OrchestratorController::actionFriendlyStartNow()` | PHP | amichevole | no | no | sfide manager |

---

## Calibrazione goal rate

### Fix applicato (2026-06-06)

I parametri moltiplicativi del Go engine erano inizializzati a `0` invece di `1`.
La moltiplicazione azzerava il valore base del goal threshold, producendo partite
con 0 gol o distribuzione distorta.

**Fix:** tutti i parametri moltiplicativi inizializzano a `1.0`.

### Variabile `GM_GOAL_THRESHOLD`

```
GM_GOAL_THRESHOLD alto  → più gol attesi
GM_GOAL_THRESHOLD basso → meno gol attesi
```

Range operativo verificato: **3.2 – 4.0**

| Valore | Comportamento |
|--------|---------------|
| 3.0 | conservativo, pochi gol |
| 3.6 | compromesso consigliato |
| 4.0 | vivacità offensiva |

### Target statistici (guardrail, non vincoli rigidi)

| Metrica | Target |
|---------|--------|
| Gol medi/partita | 2.2 – 3.0 |
| 0-0 rate | 8% – 14% |
| Over 2.5 | 35% – 50% |

---

## Regola permanente

> PHP engine per Primavera only. Go engine per tutto il resto.
> Qualsiasi nuovo tipo di competizione va implementato nel Go engine.
