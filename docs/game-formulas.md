# Gold Manager v2 — Formule Tecniche di Gioco

Questo documento riassume le formule attive nel codice per:

- scelta posizione/miglior ruolo del giocatore
- allenamento fisico/tattico/talenti
- simulazione partita (PHP engine / Go parity target)
- impatto staff
- valore mercato e altre variabili che influenzano il gameplay

Riferimenti principali:

- `models/Player.php`
- `components/FormationAutoHelper.php`
- `components/MatchEngine.php`
- `commands/EconomyController.php`
- `components/PlayerAttributeHelper.php`
- `components/PhysicalHelper.php`
- `components/WorldData.php`
- `components/PitchZoneHelper.php`
- `models/Staff.php`
- `components/PlayerValuator.php`
- `components/ScoutingService.php`
- `models/Stadium.php`

---

## 0) Modello attributi (canone)

### 0.1 Skill tecniche giocatore (0..99)

Usate da motore partita e valutazione ruolo:

- `skill_po` (parate)
- `skill_df` (difesa)
- `skill_cn` (contrasti)
- `skill_pa` (passaggi)
- `skill_rg` (regia)
- `skill_cr` (cross)
- `skill_tc` (tecnica)
- `skill_tr` (tiro)

`general_skill = media arrotondata delle 8 skill` (usata ancora in alcuni calcoli legacy).

Per UI e confronto giocatori il riferimento canonico e:

- `OVR = getNaturalOverall()`
- zona canonica per ruolo:
  - `GK -> zone 10`
  - `DF -> zone(3,2)`
  - `MF -> zone(6,2)`
  - `WG -> zone(8,1)`
  - `FW -> zone(9,2)`

### 0.2 Stato atletico/forma giocatore

- `form` (forma)
- `freshness` (freschezza)
- `condition` (condizione atletica)
- `experience` (esperienza, non percentuale)

Questi valori modificano direttamente i moltiplicatori in match.

### 0.2b Recupero freshness giornaliero

La freshness giornaliera dipende esclusivamente dal piano **Gym** individuale:

```text
gymLoad = alloc_forma + alloc_cond          // cap condiviso 0..100
physicalLoad = clamp(gymLoad, 0, 100)
freshnessDelta = round(10 - gymLoad / 10)
```

- gym `0` -> freshness `+10`;
- gym `50` -> freshness `+5`;
- gym `100` (es. forma 50 + condizione 50) -> freshness invariata;
- focus tattico, marcatura e fuorigioco non consumano freshness e non aumentano
  `physicalLoad`;
- rischio infortunio in allenamento e warning pre-partita leggono solo
  `physicalLoad`.

### 0.3 Talenti giocatore

- indipendenti dal carattere
- max `2` talenti per giocatore
- livello `1..3`
- crescita lenta: richiede lavoro prolungato + probabilità

Talenti supportati:

- `creativita`, `dribbling`, `velocita`, `visione`, `marcatura`
- `riflessi`, `finalizzazione`, `freddezza`, `calci_piazzati`, `colpo_di_testa`

`leadership`, `tenacia`, `disciplina` e `resistenza` non sono talenti: gli
effetti di personalita' appartengono esclusivamente a `player.character` e a
`CharacterTraitHelper`. Forma, freschezza e condizione restano attributi atletici.

#### 0.3.1 Assegnazione iniziale per ruolo

Codice: `PlayerAttributeHelper::ensureInitialTalents`.

Il numero iniziale resta casuale: 35% nessun talento, 47% un talento, 18% due
talenti. La scelta del codice usa affinità di ruolo pesate, senza imporre un
vincolo rigido:

- primaria: peso `20`;
- importante: peso `5`;
- secondaria: peso `2`;
- non classificata: peso `1`.

| Ruolo | Primari | Importanti | Secondari |
| --- | --- | --- | --- |
| GK | `riflessi` | - | - |
| DF | `marcatura`, `colpo_di_testa` | `velocita` | `visione`, `freddezza`, `calci_piazzati` |
| MF | `creativita`, `visione` | `dribbling`, `freddezza`, `calci_piazzati` | `marcatura`, `velocita`, `finalizzazione`, `colpo_di_testa` |
| WG | `dribbling`, `velocita` | `creativita`, `visione`, `finalizzazione`, `freddezza`, `calci_piazzati`, `colpo_di_testa` | - |
| FW | `finalizzazione`, `freddezza` | `dribbling`, `velocita`, `calci_piazzati`, `colpo_di_testa` | `creativita`, `visione` |

L'estrazione avviene senza reinserimento: massimo due talenti e nessun duplicato.
La regola vale per nuovi giocatori del mondo, CPU, mercato e Primavera. I
talenti già assegnati non vengono modificati retroattivamente.

### 0.4 Allenamento squadra

- **Fisico/tecnico (allocazioni 0..100, somma max 100):**  
  `alloc_forma`, `alloc_cond`, `alloc_po`, `alloc_df`, `alloc_cn`, `alloc_pa`, `alloc_rg`, `alloc_cr`, `alloc_tc`, `alloc_tr`, `alloc_calci_piazzati`.
- **Focus tattico (pool indipendente max 100):**
  `pressing`, `contropiede`, `possesso`, `palla_bassa`, `lancio_lungo`, `catenaccio`,
  `ampiezza_fasce`, `attacco_centrale`.
- **Organizzazione difensiva (pool indipendente max 100):**
  `marcatura_uomo`, `marcatura_zona`, `fuorigioco`.
- I due pool tattici non entrano nel carico fisico: questo appartiene solo al Gym individuale.
- `calci_piazzati` non è più tattica live: viene allenato dal blocco fisico/tecnico e alimenta il valore team set-piece.

### 0.5 Tattiche squadra in partita

Stile gara:

- `balanced`
- `ultra_defensive`
- `all_out_attack`

Switch live immediato:

- marcatura `zone/man`
- trappola fuorigioco `on/off`
- focus su tattica allenata (solo elenco tattico sopra, senza `calci_piazzati`)

---

## 1) Migliore posizione in campo (per giocatore)

### 1.1 Rating per zona (`Player::getOverallForPosition`)

Per ogni zona viene usata la matrice statica `PitchZoneHelper::FORMULA_2_COEFFS`
(SIP-0067; tabella `calcolatore` rimossa).

Normalizzazione zona:

- input zona UI legacy/stored/current -> `PitchZoneHelper::normalizeToCurrent()`
- lookup coefficienti sul codice zona normalizzato (`10`, `21..103` con lane `1..3`)

Formula:

`overall_zone = (pdd + po*c_po + df*c_df + cn*c_cn + pa*c_pa + rg*c_rg + cr*c_cr + tc*c_tc + tr*c_tr) / (101 - 15)`

con:

- `pdd` = bonus/malus piede dominante in base alla corsia:
  - corsia sinistra: `R=-6`, `L=+6`, `LR=+4`
  - corsia centrale: `LR=+7`, altrimenti `+4`
  - corsia destra: `R=+6`, `L=-6`, `LR=+4`
- output arrotondato a 1 decimale.

### 1.3 Schema campo (implementato)

Modello logico engine:

- `GK_ZONE = 10` (solo GK)
- righe `2..10` con 3 corsie (`L/C/R`) => zone `21..103`
- helper: `PitchZoneHelper::zone(row,lane)`, `coords()`, `laneCode()`

Modello visuale UI (compatibilita storica):

- griglia display `7x9` = `1..63` + cella GK display `64`
- storage supporta anche codifica non ambigua `1001..1063` (`STORED_DISPLAY_*`)
- mapping bidirezionale:
  - `normalizeDisplayZone()` / `normalizeToCurrent()`
  - `toLegacyDisplayZone()`

Regola on-pitch:

- `PitchZoneHelper::onPitchSql()` include zone current + legacy + stored display + GK display.

### 1.2 Auto-formazione (`FormationAutoHelper::autoAssign`)

#### 1.2.1 Regola attiva (ora)

L'auto-formazione e vincolata al modulo con **ruolo hard**:

- slot `GK` -> solo giocatori `GK`
- slot `DF` -> solo giocatori `DF`
- slot `MF` -> solo giocatori `MF`
- slot `FW` -> solo giocatori `FW`

Giocatori infortunati/squalificati sono esclusi automaticamente.

Se il ruolo richiesto non ha abbastanza giocatori disponibili:

- lo slot resta vuoto
- ritorna warning con conteggio ruoli mancanti (`missing_by_role`)

Questo garantisce coerenza modulo (es. `4-3-3` = 4 difensori reali in auto).

Per i candidati dello stesso ruolo:

`score = overall_zone + roleFit + readiness + tacticScore`

assegnazione greedy in ordine decrescente score (1 player per 1 zona).

Componenti attive:

- `roleFit`:
  - GK in ruolo `+25`, fuori ruolo non ammesso
  - DF/MF/FW in ruolo `+10` (fuori ruolo non ammesso in auto)
- `readiness`:
  - `((form-50)*0.08) + ((freshness-50)*0.06) + ((condition-50)*0.06)`
- `tacticScore` (stile gara):
  - `all_out_attack`: `tr/tc/cr`, bonus FW, training `contropiede+palla_bassa`
  - `ultra_defensive`: `df/cn/po`, bonus DF/GK, training `catenaccio+fuorigioco`
  - `balanced`: `pa/rg/cn`, bonus MF, training `possesso+pressing`

#### 1.2.2 Estensione target (prossimo step): peso del focus `trained_tactic`

Il focus tattico allenato (`trained_tactic`) deve entrare nello score auto.

Formula target:

`score_final = score_base + focusScore`

dove:

- `score_base` = formula attiva sopra
- `focusScore` dipende da:
  - tattica allenata (`trained_tactic`)
  - livello allenamento squadra per quella tattica (`0..100`)
  - profilo giocatore (skill, stato atletico, talenti coerenti)

Esempi target:

- `lancio_lungo`: premia `tr`, `tc`, profondita, talento `velocita`, buona `freshness`
- `catenaccio`: premia `df`, `cn`, `po`, `freshness/condition`, talento `marcatura`
- `pressing`: premia `cn`, `freshness` e `condition`; non usa falsi talenti caratteriali
- `contropiede`: premia progressione verticale, finalizzazione, talento `velocita`
- `possesso` / `palla_bassa`: premia `pa`, `rg`, `tc`, controllo ritmo
- `fuorigioco`: premia linea difensiva disciplinata, `df/cn`, lettura tempi

Nota design: il focus non deve rompere il modulo/ruolo; deve solo ordinare i
giocatori **dentro** i candidati gia validi per ruolo.

#### 1.2.3 Forza squadra (card `formation/view`) — SIP-0215

> **Aggiornato 2026-07-29.** Fino alla fase 6 di SIP-0215 questa card aveva una
> **formula propria** (`overall_per_zona * readinessMult * roleFitMult * styleMult *
> focusMult`), diversa da quella del motore: ignorava piede/corsia ed esperienza, e
> riapplicava stile e focus che il motore applica gia nei gate. Quella formula e stata
> **rimossa**, non deprecata. La card non mostra piu una forza "teorica": mostra
> **esattamente** il numero con cui il motore risolve i duelli.

La forza viene dal contratto unico `StrengthProfile v2`
(`resources/strength/strength-profile-v2.json`), lo stesso che usa il worker Go. Per
ogni slot:

`slot_score = ((base * roleFit * laneFit * laneRoleFit) + esperienza) * staff * prontezza * styleFit`

con:

- `base`: media pesata delle skill secondo il **ruolo atteso della cella** (i pesi
  cambiano per GK/DF/MF/FW);
- `roleFit`: quanto il ruolo del giocatore si adatta a quello atteso dalla cella
  (un WG vale `0.86` a centrocampo e `0.92` in attacco: e un ruolo misto);
- `laneFit`: **piede** contro corsia (piede giusto `1.03`, piede sbagliato `0.98`,
  ala a piede invertito `1.00` — neutra, non penalizzata);
- `laneRoleFit`: affinita **ruolo/corsia**, solo sulle corsie laterali (ala `1.12`,
  punta centrale `0.93`, centrocampista `0.97`, difensore e portiere neutri);
- `esperienza`: bonus quadrante + cella (additivo, cap `+10` e `+3`);
- `staff`: bonus tecnico del reparto (cap `8%`);
- `prontezza`: `(0.75 + forma/100*0.25) * (0.90 + freschezza/100*0.10) * (0.90 +
  condizione/100*0.10)` — da `0.608` a `1.00`. **La forma pesa 4 volte** freschezza e
  condizione. E l'unica differenza fra forza `base` e forza `live`;
- `styleFit`: scambio reparto per reparto dello stile gara, applicato nel profilo
  una sola volta. Non e' un bonus gratuito.

Output:

- reparto (`GK/DF/MF/FW`) = media degli `slot_score` di quel reparto;
- corsie (`l/c/r` per DF/MF/FW) = media per corsia, usate dai gate del motore;
- `overall` = media pesata dei reparti (pesi fissi del contratto) per
  `starters/11`.

**Cosa NON e qui dentro:** focus allenato, marcatura, fuorigioco, effort,
talenti. Sono applicati **una sola volta**, nei gate del motore. Duplicarli nella forza
base li conterebbe due volte — vedi "Ownership dei modificatori" in SIP-0215.

Effetto atteso:

- schierare fuori ruolo abbassa la forza (`roleFit`), e ora il piede sbagliato e la
  corsia sbagliata costano davvero anche in partita, non solo a video;
- ogni ruolo ha una cella dove rende piu degli altri: la punta al centro, l'ala in
  fascia, il centrocampista in mezzo;
- il numero sul badge e quello che il motore usa: se cambia la forza, cambia il
  risultato.

Per le fixture concluse il badge legge `match_state.home_strength_profile` /
`away_strength_profile`, JSON congelato al kickoff. Le fixture storiche anteriori
alla migration mostrano una stima dichiarata dalla formazione snapshot; le fixture
programmate ricalcolano sempre la formazione corrente.

### 1.4 Ruolo WG (Ala/Esterno) — SIP-0142

#### 1.4.1 Zona naturale e overall

`getNaturalOverall()` per `WG` usa `PitchZoneHelper::zone(8,1)` (riga 8,
corsia sinistra) -> zona `81`.

Coefficienti zona `81` (`FORMULA_2_COEFFS`):

`po=0.0, df=1.3, cn=6.9, pa=27.4, rg=7.5, cr=36.7, tc=10.7, tr=8.4`

`cr` e `pa` dominano la formula `overall_zone` (1.1): un `WG` viene valutato
soprattutto su cross e passaggio, con tecnica/tiro a corredo.

Il bonus/malus piede `pdd` (1.1) si applica come per ogni giocatore in corsia
laterale: `WG` con piede coerente alla fascia (es. piede destro a destra)
ottiene `+6`; `WG` "a piede invertito" (piede opposto alla fascia, per
rientrare verso il centro) prende `-6` su `overall_zone` nella propria zona
naturale, compensato in match dal profilo di gioco descritto in SIP-0142.

> **Attenzione: `pdd` NON e il piede del motore.** Questo termine vive dentro
> `getOverallForPosition()` e serve all'**OVR mostrato** (rosa, card giocatore, barra
> fit). Il motore usa invece `laneFit` e `laneRoleFit` del contratto v2 (vedi 1.2.3),
> dove l'ala a piede invertito e **neutra** (`1.00`, nessuna penalita) e l'ala in fascia
> ha un bonus di ruolo (`1.12`). Sono due grandezze diverse: la prima descrive quanto
> vale il giocatore, la seconda quanto rende **in quella cella**. Confonderle e' l'errore
> che SIP-0215 ha dovuto correggere.

#### 1.4.2 Profilo di generazione (`WorldData`)

- skill `primary`: `skill_cr`, `skill_tc`
- skill `secondary`: `skill_pa`, `skill_tr`
- skill `low`: `skill_po`, `skill_df`, `skill_cn`, `skill_rg`
- range eta generazione: `[19, 30]` (come `FW`)
- composizione rosa standard: `2` `WG` su 20 (`GK 2, DF 6, MF 6, WG 2, FW 4`)
- piede: stessa distribuzione di tutti i ruoli (`45% R / 40% L / 15% LR`)

#### 1.4.3 Profilo fisico (`PhysicalHelper`)

`WG` ha un proprio gruppo fisico in `PhysicalHelper::group()`, distinto da
`FW`:

| Ruolo | REF_BMI | Altezza (cm) | Peso (kg) |
| --- | --- | --- | --- |
| GK | 24.0 | 183-198 | 78-95 |
| DF | 23.5 | 178-194 | 75-90 |
| MF | 22.5 | 170-183 | 65-80 |
| WG | 21.5 | 170-185 | 65-80 |
| FW | 22.0 | 170-188 | 65-82 |

Queste righe alimentano `pfi()` (BMI vs `REF_BMI` -> `clamp(1.04 - dev*0.02,
0.92, 1.04)`), `randomHeight()` e `randomWeight()` per i `WG` generati. `WG`
ha il `REF_BMI` piu basso di tutti i ruoli (fisico piu snello/agile).

#### 1.4.4 Auto-formazione (`FormationAutoHelper`)

- bucket ruolo: i giocatori `WG` vengono inseriti nel bucket `FW` per
  l'assegnazione slot (hard-role resta `GK/DF/MF/FW`, vedi 1.2.1).
- `roleFitScore('FW')`: `WG` riceve lo stesso bonus di un `FW` nativo
  (`+10.0`), nessuna penalita fuori ruolo.
- `tacticScore` per stile gara: in `all_out_attack`, `WG` riceve lo stesso
  `roleBonus = +4.0` di un `FW` nativo.
- `focusScore` (peso del `trained_tactic`, SIP-0134) — formula attiva, gia
  implementata per le tattiche `ampiezza_fasce` e `attacco_centrale`:
  - `ampiezza_fasce`: `profile = cr*0.05 + tr*0.04 + tc*0.03 +
    freshnessFactor*2.0 + talentLv(velocita)*0.8 + talentLv(dribbling)*0.7 +
    talentLv(cross)*0.7`; `roleBonus = 2.5` se `position === 'WG'` (il piu
    alto: `MF +1.8`, `FW +1.0`, altri `+0.4`)
  - `attacco_centrale`: `profile = rg*0.05 + pa*0.04 + tc*0.04 + tr*0.03 +
    energy*1.8 + talentLv(visione)*0.8 + talentLv(creativita)*0.7 +
    talentLv(finalizzazione)*0.5`; `roleBonus = 0.8` per `WG` (inferiore a
    `MF +2.0` e `FW +1.6`)
  - in entrambi i casi: `raw = profile + roleBonus`,
    `scaled = raw * (0.15 + 0.45*focusFactor)`, clamp `[-2.0, 7.0]`,
    arrotondato a 3 decimali (`focusFactor = livello trained_tactic / 100`)

`WG` e quindi il ruolo che beneficia di piu dal focus tattico `ampiezza_fasce`,
mentre `attacco_centrale` resta orientato a `MF`/`FW`.

---

## 2) Allenamento giornaliero (skill/tattica/talenti)

Codice: `EconomyController::actionApplyWeeklyTraining()` (ora con cadenza daily-scaled).

### 2.1 Vincolo allocazioni UI (SIP-0177 + SIP-0179)

Tre blocchi separati per giocatore/squadra:

- **Palestra** (per giocatore): `alloc_forma + alloc_cond`, cap `100`. Default 50/50.
- **Tecnico** (per giocatore): `alloc_po + alloc_df + alloc_cn + alloc_pa + alloc_rg + alloc_cr + alloc_tc + alloc_tr + alloc_calci_piazzati` (9 slider), cap `100`.
- **Tattico** (per squadra): somma slider max `100` (`TrainingController::actionSaveTactic`).

### 2.2 Crescita skill giocatore

Per ogni skill tecnica viene accumulato XP frazionario deterministico. Raggiunto
`+1.0` o `-1.0`, il valore della skill viene aggiornato; non esiste roll casuale
per le skill (la casualita resta limitata alla crescita dei talenti).

Modifier:

- `ageMod`: `1.25` fino a 21 anni, `1.00` da 22 a 28, `0.75` da 29 anni; modifica solo la crescita, non il decay
- `charMod` da `CharacterTraitHelper::trainingModifier(...)`
- `staffMod = 1 + sum(eff/1000)` per `head_coach + assistant_coach + fitness_coach`
- `skillMod`:
  - base `assistantSkillMod = 1 + ((assistantEff*0.05)/100)`
  - per portieri: ulteriore `gkSkillMod = 1 + ((gkCoachEff*0.15)/100)`

Se `pts = 0`:

- possibile decay `-1` (solo se stat > 30), chance daily-scaled.

### 2.3 Forma, condizione, freschezza

- Forma gain:
  - `net = alloc_forma - 5`
  - `rawDelta = (net > 0 ? (net / 95) * assistantSkillMod * dailyScale : net < 0 ? (net / 5) * 0.5 * dailyScale : 0)`
  - accumulator `xp_form` persists fractional progress
- Condizione gain:
  - `net = alloc_cond - 5`
  - `rawDelta = (net > 0 ? (net / 95) * assistantSkillMod * dailyScale : net < 0 ? (net / 5) * 0.5 * dailyScale : 0)`
  - accumulator `xp_cond` persists fractional progress
- `alloc = 0` decresce, `alloc = 5` resta fermo, `alloc > 5` cresce in modo deterministico

Delta freschezza — funzione lineare **solo** della gym (`PhysicalHelper::dailyFreshnessDelta`):

- `gymLoad = alloc_forma + alloc_cond` (pool condivisa 0..100)
- `delta = round(10 - gymLoad / 10)`
- `0 (riposo) => +10` · `50 => +5` · `100 (es. 50+50, 100+0) => 0`
- **Nessuna** influenza di tattica, coach, morale, carattere, BMI o freschezza attuale.
- La proiezione nel pannello allenamento usa la stessa formula → mostra il delta reale.

Penalty forma pre-partita (`matchSoon` entro 3 giorni e **gym** > 60):

- `formPenalty = ((physicalLoad - 60) * 0.1) * dailyScale` (solo carico gym; il tattico non penalizza)

### 2.3b Corporatura → crescita skill e talenti

La corporatura (altezza/peso, mostrata come "Corporatura" nella scheda giocatore)
modula la crescita (non il decay):

- Skill (`PhysicalHelper::physicalSkillGrowthMod`, range 0.85–1.15): alto/forte →
  `skill_df`/`skill_po`/`skill_cn` più veloci, `skill_tr` un po'; basso/agile →
  `skill_tc`/`skill_cr` più veloci. `skill_pa`/`skill_rg` neutre.
- Talenti (`PhysicalHelper::physicalTalentGrowthMod`, range 0.80–1.20):
  `colpo_di_testa` → alto; `marcatura` → alto+forte; `dribbling` → agile;
  `velocita` → leggero. Altri talenti neutri.

### 2.4 General skill

Ricalcolo a ogni update:

`general_skill = round((po+df+cn+pa+rg+cr+tc+tr)/8)`

### 2.5 Crescita talenti

Codice: `PlayerAttributeHelper::progressTalentsDaily`.

Questa sezione riguarda solo i **talenti** del giocatore, non i caratteri.
I caratteri sono gestiti da `CharacterTraitHelper` e agiscono come modificatori
separati su allenamento e partita.

Regole:

- nessun talento, tranne `calci_piazzati`, ha uno slider dedicato;
- i talenti indiretti usano una media pesata delle allocazioni correlate;
- `trainingFactor = clamp((trainingSignal - 5) / 95, 0, 1)`;
- `calci_piazzati`: nessun XP sotto 50; da 50 usa `alloc_calci_piazzati / 100`;
- `dailyXp = (trainingFactor / SeasonHelper::seasonDays()) * physicalTalentGrowthMod * infrastructureTalentGrowthMod`;
- `progress_xp` e' decimale: nessun arrotondamento giornaliero a centesimi;
- raggiunto XP 1.0 viene eseguito un solo tiro di livello nel ciclo daily;
- chance da `GM_TALENT_LEVEL_UP_CHANCE` (default 65%): successo aumenta il livello,
  fallimento consuma XP senza crescita; livello massimo 3.

Segnali: creativita `60% RG + 25% PA + 15% TC`; dribbling `70% TC + 30% CR`;
velocita `65% condizione + 35% forma`; visione `60% PA + 40% RG`; marcatura
`55% DF + 45% CN`; riflessi `100% PO`; finalizzazione `70% TR + 30% TC`;
freddezza `50% TC + 50% TR`; calci piazzati `100% CP`. Colpo di testa varia
per ruolo: DF/GK `55% DF + 45% CN`, MF `35% CN + 35% CR + 30% TR`, WG/FW
`45% TR + 35% CR + 20% CN`.

Infortunati non ricevono XP. I Primavera usano lo stesso calcolo sui preset automatici
del ruolo. Academy e performance lab aumentano XP, con bonus infrastruttura totale
limitato a +25%.

---

## 3) Formula partita (engine)

Codice: `MatchEngine::resolveTick`.

Pipeline:

1. Cartellini
2. Infortuni
3. Duello centrocampo / bypass lancio lungo
4. scelta lato attacco (L/C/R)
5. attacco vs difesa
6. tiro vs portiere
7. gate precisione (open play / piazzato)
8. evento finale (goal / near_miss / gk_save / rumore)

### 3.1 Moltiplicatore individuale

`playerMult = effortMult * formMult * freshMult * condMult * charBonus`

- `effortMult`: `{1:0.50, 2:0.75, 3:1.00, 4:1.25, 5:1.50}`
- `formMult = (form/100)*0.25 + 0.75`
- `freshMult = (freshness/100)*0.10 + 0.90`
- `condMult = (condition/100)*0.10 + 0.90`
- `charBonus` dipende da tratto (es. `grintoso` in svantaggio, `inflessibile` in/out ruolo, `irrequieto` casa/trasferta, ecc.)

### 3.1a Consumo freschezza per eta (SIP-0247)

Il costo freshness prodotto dai minuti giocati e dall'effort viene moltiplicato per la fascia
d'eta del giocatore. Curva canonica condivisa PHP/Go:

| Eta | Moltiplicatore |
| ---: | ---: |
| `<=21` | `0.90` |
| `22-28` | `1.00` |
| `29-32` | `1.07` |
| `>=33` | `1.15` |

Formula: `freshnessCostFinal = freshnessCostBase * ageMultiplier` (con arrotondamento nel punto
di persistenza del rispettivo motore). Cut-off e moltiplicatori sono configurabili tramite
`GM_FRESHNESS_AGE_YOUNG_MAX`, `GM_FRESHNESS_AGE_PRIME_MAX`,
`GM_FRESHNESS_AGE_VETERAN_MAX` e i quattro `GM_FRESHNESS_AGE_*_MULT`. Configurazioni fuori
range o non monotone ripristinano i default canonici. La curva non modifica recupero giornaliero
o progressione skill.

### 3.2 Totali squadra

Per ogni starter:

- ogni skill contribuisce con `skill * playerMult`
- attacco laterale `at_L/at_C/at_R` derivato dalla colonna zona.

Effetti extra:

- capitano `carismatico`: aura ai compagni (`+1%`, +adiacenza)
- squadra in 10 (`ejected`): riduzione ~9% su blocco outfield
- marcature uomo (`ManMarking`):
  - marker attivo: bonus difesa
  - giocatore marcato: malus output offensivo

### 3.3 Profili tattici

`buildFormationTacticProfile` applica moltiplicatori:

- stile: `balanced / ultra_defensive / all_out_attack`
- focus su tattica allenata (`trained_tactic` + livello)
- `marking`, `offside_enabled`, `longball_mult`, ecc.

Regola importante: solo la tattica selezionata in `formation.trained_tactic`
influenza il match. Allenare piu tattiche al 100% non genera malus e non
crea conflitti impliciti.

### 3.4 Duello centrocampo e fasi offensive

Modello tattico: solo `formation.trained_tactic` dà bonus — le altre tattiche allenate non contribuiscono né penalizzano.

Bypass lancio lungo (solo se `trained_tactic = lancio_lungo`):

- Go realtime: `bypassChance = clamp(0.04 + focus_level/100*0.12, 0, 0.16)`
- il bypass salta solo parte del duello a centrocampo
- non produce gol diretto: passa sempre da `ATT vs DEF` e poi `tiro vs GK`

Se non bypass:

- `mid = (cn+rg+pa) * mid_mult` (pressing/possesso encoded nel mid_mult del profile)

Duello:

- `duel(a,b) = rand(0,a) > rand(0,b)`

Attacco vs difesa:

- `atkForce = (AttScore + CrBonus*0.12) * attackMult * trait/pressure/effort`
- `defForce = (DefScore + MidScore*0.18) * defMult * effort`
- `contropiede`: `attackMult = 1 + level*0.075/100`
- `palla_bassa`: `attackMult = 1 + level*0.05/100`
- `lancio_lungo`: `attackMult = 1 + level*0.10/100`
- `ampiezza_fasce`: `attackMult = 1 + level*0.07/100`
- `attacco_centrale`: `attackMult = 1 + level*0.08/100`
- `catenaccio`: `defMult = 1 + level*0.12/100`

Marcatura (trigger separato, usa `formation.marking`):

- viene letto solo il livello del sistema selezionato;
- livello `0` e neutro, livello `100` applica il massimo;
- uomo: `1.10` al centro, `0.96` sulle corsie laterali;
- zona: `1.02` al centro, `1.06` sulle corsie laterali;
- interpolazione lineare: `mult = 1 + (deltaMax * level/100)`;
- talento giocatore `marcatura` e coppie fixture `man_marking` restano effetti separati.

Fuorigioco (trigger separato — `offside_trap = 1` in formation):

- se `fuorigioco >= 50`: puo bloccare l'attacco prima di `ATT vs DEF`
- se `fuorigioco < 50`: puo fallire e favorire l'attacco
- `lancio_lungo` riduce leggermente l'efficacia della trappola

Tiro vs portiere:

- `shotPower = tc*0.42 + tr*0.48 + cr*0.10`
- `gkPower = po*0.75 + df*0.15 + cn*0.10`

### 3.4b Allenamento tattico - formula crescita (aggiornata)

`levelMod = max(0.3, 1.0 - (value/100)*0.55)`
`prob = (alloc/100) * 0.035 * levelMod * tacticalStaffMod * dailyScale`

- al livello 0: `levelMod=1.0` → prob massima
- al livello 100: `levelMod=0.3` → prob ridotta del 70%
- decay (no alloc): `max(1, round(150 * dailyScale))`

Questa curva resta valida per la pool **Focus tattico**. La pool separata
**Organizzazione difensiva** (`marcatura_uomo`, `marcatura_zona`, `fuorigioco`) usa
invece una soglia di mantenimento dipendente dal livello:

`maintenance = 15 + level * 0.20`

- `allocation > maintenance`: crescita sul solo surplus;
- `allocation = maintenance`: livello stabile;
- `allocation < maintenance`: decay proporzionale al deficit;
- soglie: livello `0 -> 15`, `25 -> 20`, `50 -> 25`, `75 -> 30`, `100 -> 35`;
- nessuna velocita speciale per il fuorigioco;
- `30/30/40` non mantiene tre livelli a 100: i primi due decadono, il terzo resta stabile.

Le due pool hanno cap indipendente `100/100`. Nessuna delle due produce carico fisico:
freshness e rischio allenamento dipendono solo dal Gym individuale.

### 3.5 Precisione finale e piazzati

Base precision cap `44`, con bonus pressione fino a `+26`.

Bonus pressione PHP:

- `near_miss/gk_save` della stessa squadra: `+3` ciascuno
- `attack_attempt`: `+1` ciascuno
- piazzati assegnati: `+4` ciascuno
- dal 60': bonus progressivo
- se match ancora `0-0`: ulteriore bonus dal 55' e 75'

Su piazzati:

- `precisionCapForSetPiece` da `FormationRoleHelper`:
  - `cap = min(60, 30 + int((tc*0.2 + tr*0.3)/10))`
- +bonus livello team `calci_piazzati` (allenato via `alloc_calci_piazzati`)
- bonus razionale sul rigorista.
- PHP/Go: sui tiri arrivati alla fase precisione, `8%` diventa rigore e `12%` punizione.
- Il piazzato viene salvato come evento (`penalty_awarded`, `freekick`, `corner`) e risolto al tick successivo prima della normale azione random.

Se roll > cap -> `near_miss`, altrimenti `goal`.

### 3.5b Conversione Go realtime

Il worker Go usa dal SIP-0206 un modello a 3 fasi per le azioni pericolose:

1. `MID duel`: decide chi porta il possesso in avanti
2. `ATT vs DEF`: decide se l'attacco diventa occasione
3. `Shot vs GK`: decide gol, parata o tiro fuori

`GM_GOAL_THRESHOLD` non e piu una soglia gol diretta. Viene usato come ritmo
delle azioni pericolose:

- `phaseActionWindow = clamp(GM_GOAL_THRESHOLD * 6.5 * avg(eventPaceMod), 7, 22)`
- se il roll del minuto entra nella finestra, parte il flusso a 3 fasi
- se non entra, il tick puo generare eventi ambientali (`midfield_duel`,
  `attack_attempt`, `possession_control`) o nessun evento

- `baseGoalThreshold = GM_GOAL_THRESHOLD` (`2.2` default; valore maggiore = piu gol)
- `effectiveEffort = effort dichiarato`, ma se una squadra vince di 3 goal viene cappato a `60`, se vince di 4+ goal viene cappato a `45`
- SIP-0201: dopo il cap di Gestione Tattica, `effectiveEffort` subisce un decadimento temporale solo dopo il minuto 60, in funzione della freshness live della squadra:
  - `progress = min(1, (minuto-60)/30)` (0 fino al 60', 1 al 90')
  - `fatigue = 1 - freshnessMedia/100`
  - `decayFactor = 1 - progress*fatigue*0.50`
  - `effectiveEffort = round(effectiveEffort * decayFactor)`, con un floor minimo di `30`
  - una squadra fresca (freshness alta) decade poco anche a fine partita; una squadra esausta a minuto 80-90 può perdere fino a circa il 20-25% dell'effort dichiarato
- `effortGoalMod = clamp(0.88 + effectiveEffort/100 * 0.20, 0.88, 1.08)`
- `eventPaceMod = clamp(0.90 + effectiveEffort/100 * 0.20, 0.90, 1.10)`
- `freshnessGoalMod`:
  - `freshness >= 50`: `clamp(0.96 + (freshness-50)/50*0.08, 0.96, 1.04)`
  - `30 <= freshness < 50`: `clamp(0.90 + (freshness-30)/20*0.06, 0.90, 0.96)`
  - `freshness < 30`: `0.90`
- `strengthGoalMod = clamp(1 + (attackingStrength - defendingStrength) * 0.006, 0.82, 1.18)`
- `attackingStrength/defendingStrength` derivano dai giocatori in campo, zona reale, ruolo atteso, skill tecniche, ruolo naturale e readiness (`form`, `freshness`, `condition`); non usano `general_skill` puro
- `homeGoalThreshold/awayGoalThreshold` legacy non decidono piu i gol nel Go realtime
- `tacticGoalModifier` e stato rimosso: gli effetti tattici sono distribuiti nelle fasi
- i diagnostics espongono `phaseActionWindow`, `phaseMidWinner`, `phaseAttackSide`, `phaseAttackSuccess`, `phaseShotSuccess`, `phaseOffside`
- Go applica `pressureGoalMod` per squadra: occasioni, parate, attacchi, piazzati e finale `0-0` aumentano progressivamente la probabilita' di goal.
- `pressureGoalMod` e asimmetrico: chi e sotto puo arrivare a cap piu alto, chi e gia avanti largo viene cappato basso per evitare valanga automatica.
- se ultimo evento e' `corner`, `freekick` o `penalty_awarded`, il tick successivo risolve quel piazzato prima della normale azione random
- il battitore del piazzato viene conservato tra assegnazione ed esito; sul corner il finalizzatore e' un giocatore diverso dal battitore
- marcatori open play scelti solo tra giocatori attivi in campo: `FW/WG 60%`, `MF 30%`, `DF 10%`; il portiere e' sempre escluso
- rigore: `74% goal`, `16% parata`, `10% errore`
- punizione: `20% goal`, `26% parata`, `30% fuori`, resto respinta
- corner: `16% goal`, `24% parata`, `32% fuori`, resto respinta

Obiettivo gameplay: ridurre eccesso di `0-0` senza eliminare partite chiuse.

### 3.6 Cartellini e infortuni

Cartellini (`resolveCards`):

- giallo con modificatore rischio del carattere (`CharacterTraitHelper`)
- doppio giallo -> rosso
- rosso diretto con chance separata
- friendly: no cards.

Infortuni (`resolveInjuries`):

- chance base per tick + modifier carattere/età/condizione
- severità lieve/medio/grave con settimane associate
- friendly: no injuries.

---

## 4) Staff: formule attive

### 4.1 Efficienza staff

`efficiency = round((0.9 * ability * motivation / 100) + (experience / 8))`

### 4.2 Staff su training

Da `EconomyController`:

- `staffMod` globale fisico: somma efficienze scalate
- `tacticalStaffMod` da head coach
- `assistantSkillMod` da assistant coach
- `gkSkillMod` da goalkeeping coach
- fitness coach influenza fatigue/freshness e il recupero giornaliero della freshness.
- bonus strutture di fisioterapia / recovery room aggiunge freshness giornaliera.

### 4.3 Staff su recupero infortuni

`applyWeeklyRecovery`:

- senza doctor: `injury_weeks - 1`
- con doctor: `injury_weeks - 2`

### 4.4 Head coach: reattivita' live della CPU (SIP-0105, 2026-07-17)

`worker-go/engine/cpu_live_ai.go`. Prima dipendeva dal tier di competizione e dalla posizione
in classifica (4 scalini: casual/normal/competitive/hardcore): lo stesso allenatore cambiava
comportamento dopo due risultati, e il manager era scenografia. Ora dipende **da lui**.

Sia `t = clamp((efficiency - 20) / 60, 0, 1)`. Ogni parametro e' lineare in `t`:

| Parametro | eff. 20 | eff. 80 | Significato |
|---|---|---|---|
| `tactic_start_min` | 40 | 22 | prima di questo minuto non tocca niente |
| `tactic_interval` | 15 | 5 | ogni quanto riconsidera |
| `losing_attack_min` | 78 | 56 | da qui, sotto di un gol, si sbilancia |
| `winning_def_min` | 70 | 50 | da qui, sopra di un gol, si copre |
| `freshness_threshold_adj` | -4 | +8 | quanto presto legge le gambe stanche |
| finestre di cambio | 2 | 5 | quanta panchina usa |

I 4 vecchi scalini sopravvivono come **punti sulla curva**: efficienza ~25 si comporta come il
vecchio `casual`, ~78 come `hardcore`. Marcatura a uomo e trappola del fuorigioco solo da
efficienza >= 55: sono cose che si allenano.

Il `playing_style` sceglie *quale* tattica (base + focus) e colora la reazione — un allenatore
difensivo sotto di due gol va comunque all'attacco, solo meno (`very_offensive` invece di
`ultra_offensive`). La CPU emette `match_command` come un allenatore umano.

Range reale dei 92 allenatori CPU: efficienza 24-77.

**Scouting dell'allenatore avversario.** In `fixture/opponent-analysis` il coach avversario e'
sempre visibile (nome, stile, trait); numeri e caratura solo da tier 2. La **lettura della sua
reattivita'** e' invece una sezione del report IA (`coach_read`), a comando, solo da tier 3.

E' **qualitativa per costruzione**, e non per prudenza: la curva qui sopra vive nel motore Go e
in nessun altro posto. Perche' il modello potesse dire *"si sbilancia dal 67°"*, il PHP dovrebbe
conoscere la curva — cioe' duplicarla, che e' il difetto chiuso il 2026-07-17 (vedi
`docs/analysis/2026-07-17-audit-dichiarato-vs-reale.md`). Il prompt passa quindi solo fatti
gia' memorizzati (`playing_style`, `trait`, `efficiency`) e **vieta** minuti, intervalli, soglie
e numero di cambi; le fasi di gara ("verso il finale") restano permesse.

L'unica affermazione che attraversa i due motori e' *"piu' efficiente = piu' reattivo"*: e'
monotona, e la inchioda `TestReactivityIsMonotonicAcrossTheRealCoachRange` nel Go. Finche' quel
test passa, il report non puo' andare in deriva rispetto al motore.

> Se un giorno serve la precisione al minuto, la strada e' estrarre le ancore in un contratto
> condiviso letto da PHP e Go (il pattern di `resources/strength/strength-profile-v2.json`),
> **non** riscrivere la curva in PHP.

### 4.5 Scout

`ScoutingService`:

- giorni report: `ceil(7 - scout_eff/20)` (da ~5 a ~1)
- rumore valutazione: `noise = round(30 - scout_eff*0.25)` (5..30)

---

## 5) Economia che impatta scelte tecniche

### 5.1 Valore mercato giocatore

`marketValue = general_skill * basePerSkill`
`* ageFactor * positionFactor * condMult * (1 + expBonus)`

dove:

- `condMult = (form/100)*0.2 + (freshness/100)*0.1 + (condition/100)*0.1 + 0.60`
- `expBonus <= +15%`

Salario suggerito:

- `suggestedSalary = round(marketValue * 0.10)`

### 5.2 Stadio e ricavi

- `matchRevenue = capacity * attendanceFactor * ticket_price`
- accredito ricavi:
  - a fine partita, dopo `fixture.status = finished`;
  - solo se `fixture.revenue_credited = 0`;
  - dopo accredito viene impostato `fixture.revenue_credited = 1`;
  - `economy.pay_wages` resta fallback settimanale per recuperare eventuali fixture concluse ma non accreditate;
  - `admin_test` non genera incasso.
- amichevoli:
  - se `friendly_spectators` esiste: `friendly_spectators * friendly_ticket_price`;
  - altrimenti fallback `capacity * 0.45 * ticket_price`.
- partite competitive:
  - `attendanceFactor` dipende da posizione squadra casa, forza/posizione avversario e progresso stagione;
  - range finale `0.10..1.00`.
- upgrade:
  - capacità `+5000` per livello
  - costo upgrade `* 1.8`

### 5.3 Regole aste mercato (attive)

Risoluzione bid (`resolveExpiredMarketBids`):

- si considerano solo bid `pending` con `expires_at <= now`
- grouping per target (`market_type`, `market_ref_id`)
- ordinamento:
  - `bid_amount` desc
  - a parita vince la prima (`created_at` asc, poi `id` asc)
- validazione budget:
  - vince la prima offerta con team capiente (`budget >= bid_amount`)
- se nessuna valida: tutte `lost`

Tipi gestiti:

- `transfer_market`
- `staff`
- `sponsor`

---

## 5.4 Contratti e stipendi

Codice: `ContractController`, `TransferController`, `components/SeasonHelper.php`.

### Salario di mercato

```text
market_salary = general_skill * 500 + experience * 100
```

### Soglia minima accettazione (morale-based)

Il floor dipende dal morale corrente del giocatore:

| Morale                                  | Floor (% market_salary) | Flag               |
|-----------------------------------------|-------------------------|--------------------|
| >= 50                                   | 80%                     | base               |
| 25–49                                   | 85%                     | morale_unhappy     |
| < 25                                    | 90%                     | morale_very_unhappy|
| morale basso >= 3 settimane consecutive | floor + 5%              | morale_chronic     |

Se `demanded_salary > morale_floor`: il `demanded_salary` diventa il floor effettivo (WageDemand).

### Salario suggerito al manager

```text
suggestedSalary = round(market_salary * durationMultiplier / 100) * 100
```

Moltiplicatori durata (contratti più lunghi = sconto):

| Stagioni | Moltiplicatore |
|----------|----------------|
| 1        | 1.00           |
| 2        | 0.92           |
| 3        | 0.85           |
| 4        | 0.80           |
| 5        | 0.75           |

Il floor accettazione NON viene scalato per durata.

### Decorrenza contratto rinnovato

```text
season_start = currentSeason + 1
season_end   = currentSeason + 1 + seasons
```

### Prestiti (loan)

- Durata: 1 o 2 stagioni (select UI)
- `loan_ends_at = time() + loan_seasons * SeasonHelper::seasonDays() * 86400`
- `loan_return_season = currentSeason + loan_seasons`
- Fee suggerita: `round(market_value * GM_LOAN_FEE_PERCENT / 100 / 1000) * 1000`
- `GM_LOAN_FEE_PERCENT` default 25

---

## 6) Parametri ENV principali (tuning)

- `GM_TRAINING_DAILY_SCALE`
- `GM_TALENT_LEVEL_UP_CHANCE` (default 65)
- `GM_MAX_FRIENDLIES_PER_WEEK`
- `GM_LEAGUE_MATCH_DAYS`
- `GM_FRIENDLY_SLOT_DOW`
- `GM_FRIENDLY_SLOT_HOUR`
- `GM_SEASON_DAYS` (default 90 — usato da `SeasonHelper::seasonDays()` per calcoli loan)
- `GM_LOAN_FEE_PERCENT` (default 25)
- (commentary) `GM_LLM_*`, `GM_COMMENTARY_STREAM_*`

## 6.1 Scheduling regole gameplay (attive)

- Campionato:
  - giorni giocata da `GM_LEAGUE_MATCH_DAYS` (default `3,6` = mer/sab)
  - calcio d'inizio alle 15:00 `Europe/Rome`, con conversione UTC e DST gestita da `FixtureScheduleHelper`
- Amichevoli:
  - slot da `GM_FRIENDLY_SLOT_DOW` + `GM_FRIENDLY_SLOT_HOUR` (default gio 15:00 `Europe/Rome`)
  - max impegni settimanali per team da `GM_MAX_FRIENDLIES_PER_WEEK` (default attuale 1000 in dev)
- Primavera:
  - stesso giorno della prima squadra, calcio d'inizio alle 14:00 `Europe/Rome`
- Coppa Nazionale:
  - tutte le squadre A/B/C della stessa nazione, eliminazione diretta in gara unica
  - slot predefinito lunedi alle 15:00 `Europe/Rome` (`GM_NATIONAL_CUP_DOW`)
- Champions Cup:
  - solo Serie A; prime 3 per lega con 2-4 leghe, prime 2 con almeno 5 leghe
  - generata solo con almeno due leghe A e classifiche definitive
  - slot predefinito giovedi alle 15:00 `Europe/Rome` (`GM_CHAMPIONS_CUP_DOW`)
- Spareggio coppe:
  - parita al 90' -> supplementari fino al 120' -> rigori
  - risultato ai rigori separato da `home_score`/`away_score`
  - nessun aggiornamento della classifica league; avanzamento tramite `game.cup_progress`
- Persistenza:
  - `fixture.match_date` resta un Unix timestamp UTC; l'orario di gioco viene costruito nel fuso `Europe/Rome`
  - la migration `m260710_200000_normalize_scheduled_fixture_kickoffs` riallinea solo fixture ancora programmate
- Start-now amichevole:
  - se `GM_ORCHESTRATOR_ENABLED=1`, `friendly/start-now` mette evento in `orchestrator_event`
  - consumer Go esegue trigger interno e resetta pre-match della fixture

---

## 7) Nota operativa importante

Per logica partita, mantenere parity PHP/Go:

```bash
bash scripts/check-engine-parity-pre-push.sh
```

Se si cambia formula in `components/MatchEngine.php`, verificare equivalente in `worker-go/engine/match.go`.
