# Real Local Pitch Route Checks

## Club Match History

`node --env-file=.env tests/browser/club-fixtures.cjs` uses the usual local manager
credentials and Playwright/Chromium variables. `GM_E2E_CLUB_ID` defaults to50;
choose an existing club with fixtures in current and previous seasons to exercise
both. Normal authenticated HTTP at1440/390 checks season/status/type filters,
pagination, club-scoped rows, invalid inputs400, missing club404, public guest
profile without the new history, JavaScript errors and horizontal overflow.
Screenshots: `/tmp/gm-club-fixtures`. No match commands, lineup changes or test DB
records; normal login bookkeeping applies. Loopback only. Unit suite:
`vendor/bin/codecept run Unit Models/ClubFixturesSearchTest --no-colors`.

## Pitch Rendering

`node --env-file=.env tests/browser/stadium-campus.cjs` replaces the old
isolated infrastructure-shapes smoke. Normal manager login checks the unified
`/stadium/view`, legacy redirect, six server facility levels, single canvas,
anonymous denial, CSRF, POST-only mutations and invalid resources. Actual
levels plus controlled min/mid/max scene fixtures are checked at 1440/390 px:
every mesh remains in frame before/after resize, details and dimensions grow,
pixels are nonblank. Screenshots: `/tmp/gm-stadium-campus`.
Tests also require real instanced seats/windows and shadows, with bounded
draw calls/triangles; this is not a physical-device FPS benchmark. Controlled levels
exist only in the browser; no purchase/DB mutation. Construction and completion
with persisted test fixtures are separately covered by `StadiumAmenityCest`.
Both scripts exclude service worker caching in their isolated test contexts so
asset inspection is reliable; production PWA/security settings are unchanged.

`node tests/browser/pitch-loading.cjs` verifies the public replay fallback at
desktop/mobile widths: hidden throughout delayed Three.js loading, visible on
CDN failure/context loss, and available without JavaScript. Uses the same
Playwright/Chromium environment variables described below.

Run `pitch-routes.cjs` against the already running local application. This is a
read-only UI smoke test, not a substitute for persistence, authorization between
teams, live SSE or substitution workflow tests. It does not create matches or
change lineups. Existing controller side effects on page loads still apply.

Prerequisites: Node.js, Playwright and its Chromium browser. No new application
dependency is required. If Playwright is installed elsewhere, set
`GM_PLAYWRIGHT_MODULE` to its module directory. `GM_CHROMIUM_PATH` optionally
selects an existing Chromium executable.

```bash
node tests/browser/pitch-routes.cjs --anonymous-only
```

This checks protected GET/POST routes and the real public replay at desktop and
mobile widths. Canvas screenshots and sampled pixels verify nonblank rendering.
An anonymous redirect proves authentication enforcement, not CSRF validation.

For authenticated checks, supply a dedicated local manager account through
`GM_E2E_USERNAME` and `GM_E2E_PASSWORD`. Do not put credentials in repository
files, command arguments or shared logs. The script logs no credentials or cookies
and does not persist browser sessions.

Also set `GM_E2E_MARKING_FIXTURE_ID` to an eligible scheduled fixture belonging
to that account, and `GM_E2E_REPLAY_FIXTURE_ID` to a finished fixture. Optional
`GM_E2E_LIVE_FIXTURE_ID` enables the live route check. Then run:

```bash
node tests/browser/pitch-routes.cjs
```

Authenticated checks include missing-CSRF rejection on formation/marking POSTs,
actual route rendering at 1440/390 pixels, absence of legacy 2D markup, screenshot
pixel checks, JavaScript errors and horizontal overflow. Requests are not mocked.

For the live layout alone, set `GM_E2E_LIVE_FIXTURE_ID` to a fixture owned by
the account and `GM_E2E_REPLAY_FIXTURE_ID` to a finished fixture, then run:

```bash
node --env-file=.env tests/browser/pitch-routes.cjs --live-layout-only
```

This checks live/replay at 1440, 1280, 768 and 390 pixels, one bench, responsive
panel order and manager bench/back navigation (or the admin form presence).
Mobile checks also verify the bench trigger below the field/before commentary
and return to the canvas below the fixed header, skipping camera controls.
It sends no tactical or simulation commands. A finished fixture verifies layout,
not active-match SSE, substitutions or admin simulation behavior.

`--infrastructure-only` needs only local account credentials and checks
`/stadium/view` and its legacy `/club-infrastructure/index` redirect at
desktop/mobile widths. It checks only actual account levels, not built
silhouettes; use `stadium-campus.cjs` for visual level progression.

`GM_E2E_URL` defaults to `http://localhost:30203`; only loopback hostnames are
accepted. Screenshots default to `/tmp/gm-pitch-routes`, overridable with
`GM_E2E_OUTPUT`. Screenshots may contain team/player names; do not publish them
without reviewing their contents.
## SIP 283: Hall of Fame

`node --env-file=.env tests/browser/hall-of-fame.cjs` usa credenziali manager,
variabili Playwright e URL loopback dei test precedenti. Richiede migrazione
`m261013_120000_create_competition_honour` e backfill locale verificato.
Nessuna simulazione, mutazione risultati o fixture inventata: legge campioni
da archivi/finali reali. Verifica 1440/1280/390, tre categorie, filtri, accesso
anonimo, input alterati, pixel, inquadratura, rotazione/tastiera/reset,
reduced-motion e fallback senza WebGL. Screenshot `/tmp/gm-hall-of-fame`.

`GM_E2E_CAPTURE_TROPHY=1` rigenera la bitmap locale dal renderer originale;
senza questo flag il test non scrive nel repository. Three.js distribuito
localmente con licenza, nessuna richiesta CDN necessaria.

## Statistiche squadre

`node --env-file=.env tests/browser/team-statistics.cjs` usa account manager
locale e variabili Playwright dei test precedenti. Solo lettura: controlla
Serie B IT stagioni 1/2 a 1440/390 px, rigori segnati/subiti, porte inviolate,
assenza colonne Miglior C/T e accesso anonimo negato. Richiede dati reali
locali con partite concluse e gol su rigore; non crea fixture o account.
Screenshot in `/tmp/gm-team-statistics`, da rivedere prima di pubblicare.

## SIP 284: moduli personali

`node --env-file=.env tests/browser/formation-modules.cjs` usa credenziali
manager locali e variabili Playwright. Richiede migrazione SIP 284 e rosa
senior con almeno 1 GK, 4 DF, 4 MF, 2 FW; non cambia disponibilita dei giocatori.
Solo loopback. Helper CLI richiede `GM_E2E_ALLOW_MODULE_FIXTURES=1` (impostato
dal runner), crea formazione non attiva e template esterno di prova.

UI normale, configurazione client punta solo al formation_id di prova per
mutazioni: CRUD/auto/settings sono POST reali e ranking e GET effettivi.
Test 1440/390 per CSRF/ownership/versioni, duplicati e nomi HTML respinti,
conservazione geometria, senza riscrivere lineup attiva, rosa o snapshot.
Non certifica applicazione/reload della formazione attiva; verificare dopo
deploy. Cleanup limitato al marcatore SIP 284 in finally. Screenshot
`/tmp/gm-formation-modules`, da rivedere prima di pubblicare.

## SIP 285: tre formazioni complete

`GM_E2E_ALLOW_ACTIVE_FORMATION=1 node --env-file=.env tests/browser/formation-presets.cjs`
richiede autorizzazione esplicita: cambia temporaneamente formazione attiva
del manager locale `GM_E2E`, non rosa o snapshot. Account dedicato e nessuna
modifica contemporanea alla sua formazione durante il test. Solo loopback.
Richiede migrazioni 284/285, credenziali e variabili Playwright precedenti,
rosa disponibile con almeno 1 GK, 4 DF, 5 MF, 3 FW.

Tre lineup reali preparate tramite helper CLI opt-in; CRUD/load e autosave
usano HTTP/UI autenticati, senza mock o bypass CSRF. Desktop/mobile 1440/390:
preview, posizioni/ID, ruoli/impostazioni e punteggi reparti dopo reload,
canvas 3D nonblank, overwrite/cancel, versioni concorrenti 200/409, clear,
guest e payload invalidi. Riferimento mancante creato solo nel preset di
prova: nessun giocatore reale venduto, eliminato o reso indisponibile.

Backup attributi/slot/preset e marcature, file container `/tmp` con permessi
0600 e token casuale. Finally ripristina originale e verifica hash snapshot;
non resuscita marcature di partite gia avviate. Runner stampa token recupero:
se processo viene interrotto prima di finally, usare helper CLI `restore`
con stesso account, opt-in e JSON token stampato. Nessun accesso VPS.
Screenshot `/tmp/gm-formation-presets`, da rivedere prima di pubblicare.

## Formazione: trascinamento visibile

`GM_E2E_ALLOW_ACTIVE_FORMATION=1 node --env-file=.env tests/browser/formation-drag.cjs`
usa stesso account locale, variabili Playwright e backup/ripristino dei test
preset; non eseguire contemporaneamente altri test che modificano formazione.
Mouse reale a 1440: immagine/nome seguono cursore, nessuna scrittura durante
trasporto, centro maglia coincidente col cursore entro 1px anche ai bordi
viewport e indipendentemente dal nome; Esc annulla, rilascio salva posizione. Click desktop e tap mobile
390 confermano spostamento e assenza sequenze Unicode letterali nel testo.
Rosa/snapshot invariate; screenshot `/tmp/gm-formation-drag`.
E2E preset verifica inoltre undici badge ruolo con icona condivisa e salva
anteprime desktop/mobile per ispezione visuale.

## Tabellone giornata - SIP 286

`node tests/browser/fixture-matchday.cjs` usa le consuete variabili
`GM_PLAYWRIGHT_MODULE` e `GM_CHROMIUM_PATH`. Test browser isolato con HTML
minimo e risposte API simulate: non richiede login/DB, non e' smoke E2E reale.
Carica asset di produzione, verifica desktop 1440/mobile 390, goal/riga,
clock, snapshot obsolete/errori, pausa/ripresa visibilita', link finali,
stop polling, richieste seriali e reduced motion.
Screenshot `/tmp/gm-fixture-matchday`. Per chiudere SIP servono anche suite
PHP `Controllers/FixtureSeasonScopeTest`, migrazione ed E2E autenticata locale.

`node --env-file=.env tests/browser/fixture-matchday-live.cjs` esegue smoke
autenticata reale sul solo localhost: credenziali manager/admin GM_E2E usuali,
desktop/mobile 1440/390, score/clock/link e polling aggregato HTTP senza mock,
scope, parametri alterati, JSON errori, GET-only e guest negato.
Solo letture: nessuna modifica fixture, rosa o formazione. Screenshot in
`/tmp/gm-fixture-matchday-live`. Non simula un goal del motore: movimento
punteggio e animazioni sono coperti dal test browser isolato precedente.

## Giovanili: rapporto senza replay

`node --env-file=.env tests/browser/youth-report.cjs` usa account e variabili
Playwright usuali, solo localhost. Cerca fixture concluse esistenti tramite
letture DB locale, senza creare partite. Verifica redirect replay youth al
rapporto, cronaca e assenza pulsanti replay a 1440/390; replay amichevole
senior resta HTTP 200. Calendario Academy verificato se account ha storico
youth proprio, altrimenti coperto dal test vista
`Controllers/PostMatchAnalysisYouthGuardTest`. Screenshot `/tmp/gm-youth-report`.

## Header Notifications - DEP-01 / SIP 288

`node --env-file=.env tests/browser/header-notifications.cjs` uses the usual
`GM_PLAYWRIGHT_MODULE`, `GM_CHROMIUM_PATH`, `GM_E2E_USERNAME` and
`GM_E2E_PASSWORD` variables. Loopback URLs only. The first section tests production
JavaScript with simulated EventSource/polling at desktop1440 and mobile390:
badge updates, mark-read, malformed packets, error retention, fallback, cursor
reconnection and recovery. These client scenarios are not actual database events.

The second section uses a normal local login and actual HTTP: guest denial for
poll/stream, manager JSON polling, initial SSE snapshot even with a future cursor,
and Last-Event-ID precedence. No news, team or fixture is created or changed;
normal login bookkeeping still applies. PHP streams can remain alive for their
existing25-second lifetime after the browser disconnects. This test does not
measure concurrent PHP-FPM occupancy or simulate account revocation mid-stream.

Database regressions: `vendor/bin/codecept run Unit Components/NewsSnapshotTest`.
Temporary users/news use a transaction rolled back after every test.

## Account Revocation - DEP-02 / SIP 288

`GM_E2E_ALLOW_TEMP_ACCOUNT=1 node tests/browser/account-access.cjs` uses the usual
Playwright module/Chromium variables and local Docker Compose PHP/DB. Loopback
URLs only. No existing manager/admin credentials needed: creates a randomly named
temporary manager, logs in through the normal form with remember-me, and removes
the account and cascading access records in finally. Secrets travel on subprocess
stdin, not command arguments or output. Do not interrupt cleanup; any orphan has
the `e2e-account-` prefix and must be inspected before manual removal.

Actual HTTP/browser checks: active status API; pending/error private403; setup
status API and pending/error page; error UI becomes visible without redirect loop;
fresh valid sessions revoked after ban/deletion; cookie-only remembered identity
also rejected; public privacy remains accessible. Pending logout rejects missing
CSRF then succeeds with the actual token. No fixture, team or existing account
is mutated. Revocation of an already-open SSE stream is not tested or implemented
by this block; authorization applies at the next request.

`vendor/bin/codecept run Unit Components/AccountAccessTest --no-colors` covers
identity/token/readiness rules, revoked login, exact route allowlist, unknown
role/status rejection, active manager/admin and pending/error access, guest
delegation, home redirect and bankruptcy filter ordering. Data is rolled back.
