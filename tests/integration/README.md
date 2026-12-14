# SIP 286: Isolated MariaDB Checks

Run from the repository root with the local Compose stack available:

```sh
bash tests/integration/sip286-finalization.sh finalization
bash tests/integration/sip286-finalization.sh shootout
bash tests/integration/sip286-finalization.sh scheduler
```

Run these commands serially: fixture advisory locks are shared across databases
on the same MariaDB server. `GO_BIN` can override `/usr/local/go/bin/go`.

Each invocation requires a local Docker Unix socket, creates a dedicated
`gold_manager_sip286_e2e_<digits>` database, copies schema only, applies the
missing timeline and pending-effects migrations there, seeds synthetic CPU
teams, runs race-enabled Go integration tests and removes that database and
its temporary grants on exit.
Application data, the running worker and VPS are not modified. Credentials are
read from existing container configuration and are never printed.

The scheduler matrix uses production dispatch and tick code with 8/64/128/256
fixtures and one/four workers. Fixtures stay in a half-time pause to check
deadline/checkpoint fairness and bounded connections without inventing a
full-match workload. This does not certify kickoff latency, ordinary-action
throughput, CPU/RAM requirements or a VPS SLA.

Finalization injects a checkpoint fault and verifies rollback of score, finance,
standings and statistics before retry. Shootout verifies start, individual
announcements/results, finalization and restart without duplicated effects.

Normal `go test ./...` skips these opt-in database tests when their dedicated
environment variables are absent. Never point these test variables at an
application or VPS database.

`TestTickEffectsMariaDBCrashAndCursorRollback`, `TestOrdinaryTickMariaDB` and
`TestSetPieceTimelineMariaDB` instead use `GM_TEST_MYSQL_DSN`, restricted by
their helper to local `gold_manager_test`. They create TEMPORARY tables only,
on a pinned connection. The effects test injects a cursor constraint failure,
checks rollback, restarts the engine between cards and verifies that pending
effects cannot be overwritten, including by actions without a new card plan.
These tests do not require migrating the application database.

`TestInjuryEffectsMariaDBCrashAndCursorRollback` uses the same local temporary
table restriction. It checkpoints a version-2 plan containing two cards and
two injuries, injects event/cursor failures, then resumes with new engines.
Assertions cover injury/condition rollback, marking cleanup, preservation of
snapshot/inactive/other-team slots, no duplicate events and unchanged timeline.
Version-1 card plans remain covered by the existing effects test.

`TestSetPieceAwardRecoveryMariaDB` and `TestSetPieceAwardPlannerMariaDB` share
the same local TEMPORARY-table restriction. Version-3 corner/free-kick/penalty
awards are checkpointed before event/cursor fault injection, resumed with a new
engine, then resolved once. Assertions cover final event order after a command,
45'+2 clock, unchanged calendar/deadline during award consumption, selection
excluding planned reds/injuries and replacement of an unavailable kick taker.
Version-2 injury recovery remains explicitly covered by its database test.

# Stream Session Authorization

```sh
bash tests/integration/stream-access.sh
```

Requires the local Docker stack and valid local `GM_E2E_USERNAME` and
`GM_E2E_PASSWORD` in `.env`. Uses `GM_E2E_LIVE_FIXTURE_ID` when present (a
finished fixture is also valid); otherwise selects a fixture from the calendar.
The script uses the real login form and CSRF token, without bypassing login.
It verifies guest denial, public homepage/replay access and the server-selected
public fixture scope even when a different ID is supplied.

A disposable Go test container mounts the updated stream source read-only,
never starts another match worker, and checks the real PHP session against an
isolated HTTP hub. Guest/forged sessions, missing/malformed IDs and authenticated
SSE are tested. Credentials are not printed; an isolated 0600 session file is
removed on exit. Login can update normal account activity/access logs; fixture,
roster and gameplay data are not changed. No application migrations, active
worker restarts or VPS access are performed. This does not certify a deployed
gateway/worker: rebuild and deploy the Go worker separately.

# Web Production Profile and Cookies

```sh
docker compose exec -T php php tests/integration/web-security.php
```

Starts short-lived PHP servers bound only to container loopback, with random
test signing keys. Checks actual session/CSRF Set-Cookie attributes in prod
and dev, rejects prod+debug and invalid profiles with generic 503 responses,
and confirms Debug/Gii routes are absent in production. Servers are stopped
in finally blocks. No active service restart, migration or VPS access occurs.
The test verifies HTTP attributes, not the public TLS proxy/certificate chain.
For public deployment use `YII_ENV=prod`, `YII_DEBUG=false` and HTTPS; private
local HTTP development may explicitly use `YII_ENV=dev`. Production cookies
are always Secure; dev/test add Secure when Yii detects trusted HTTPS.

# Swagger Access

```sh
docker exec --env-file .env gold-manager-v2-php php /var/www/html/tests/integration/swagger-access.php
```

Uses local manager and admin E2E credentials through the real login/CSRF flow.
Checks guest/manager denial, admin reads, GET export denial, missing CSRF and
successful POST export. Restores any existing runtime export in a finally block.
Normal login activity may be recorded; no gameplay changes or VPS access.

# Live Command Authorization

```sh
docker exec --env-file .env gold-manager-v2-php php /var/www/html/tests/integration/live-command-access.php
```

Uses a real active manager login and a finished, foreign fixture selected locally.
Checks guest denial, private roster denial, tactic/effort POST and CSRF validation,
and refusal of valid-CSRF commands from non-participants. Cross-team event viewing
must still return 200. Verifies state and command counts are unchanged. No live
fixture is targeted. Positive home/away and pre-kickoff mutation cases are tested
separately in LiveCommandAccessTest with temporary data rolled back after each case.
Login activity may be recorded; no migrations, worker restart or VPS access.

# Infrastructure Upgrade Concurrency - DEP-06

```sh
docker compose exec -T \
  -e GM_E2E_ALLOW_TEMP_INFRASTRUCTURE=1 \
  -e GM_E2E_URL=http://localhost:30203 \
  php php tests/integration/infrastructure-upgrades.php
```

Uses the local application DB with disposable inactive CPU teams without managers,
fixtures or players; explicit opt-in and loopback URL required. Run serially with
other data-mutating tests. Each scenario starts two independent PHP processes and
DB connections, loads asset/team snapshots inside transactions, then releases a
pipe barrier so both attempt construction. Nested production transactions and
locking reads must remain correct even with an earlier consistent-read snapshot.

Checks different facilities, duplicate asset, insufficient combined budget,
one remaining seasonal slot and stadium/amenity cross-group updates. Reconciles
budget, ledger, group counters and running construction. Finally terminates any
remaining children, deletes only marker-matched temporary teams, and verifies
absence; related buildings, stadium and ledger cascade. No real club, worker,
schema or VPS is modified. Interrupted runs may leave `infra-race-` records:
inspect ownership before removing anything manually.

This is actual DB concurrency, not HTTP/browser authorization or a throughput
benchmark. Existing repairs, completion, demolition/refunds, rename, legacy instant
upgrade and other wallet writers require separate atomicity work.

DEP-06C extends this runner to13 scenarios: adds same-building/same-stadium repair,
different repairs sharing a wallet, insufficient combined repair budget, repair
versus construction start, and duplicate/mixed building/stadium completions.
Repairs must reconcile one charge per successful operation; completions apply
stored level/capacity/cost deltas once without new charges or seasonal slots.
The original five start scenarios remain in the same run. CPU fixtures do not
exercise mission payouts. `InfrastructureLifecycleAtomicityTest` adds rollback,
foreign-wallet rejection, stale costs/timers, exact budget and mission retry checks.
Mission dispatch remains best effort after completion, not a durable outbox.

Regression tests: `vendor/bin/codecept run Unit Components/InfrastructureUpgradeAtomicityTest`.
Those use transaction rollback and include rejected wallet/ledger/asset persistence
hooks, stale snapshots, budget/cap boundaries, season resets and pending work.

# Stadium Mutation HTTP Boundary - DEP-06B

```sh
docker exec --env-file .env gold-manager-v2-php php /var/www/html/tests/integration/stadium-access.php
```

Requires an active local GM_E2E manager with an existing stadium. Loopback-only
URL configuration; real login/CSRF, internal local Nginx transport. Checks guest
denial, GET405 for upgrade/prices/rename/repair, missing/invalid CSRF400, malformed
price/name400 and valid-CSRF empty-name validation302. Does not perform a paid
operation or change prices; verifies team/stadium/ledger snapshots unchanged.
Normal login/activity bookkeeping and session flashes may change. It deliberately
avoids stadium/view, whose legacy GET still auto-completes elapsed construction.
No worker restart, schema change or VPS access. Use a quiet local account so
unrelated concurrent game events do not alter the compared wallet snapshot.

`vendor/bin/codecept run Unit Controllers/StadiumMutationAccessTest --no-colors`
adds rolled-back positive cases for all four commands, forged foreign resource
IDs, five rejected HTTP methods, CSRF, guest denial, malformed/overflow prices,
unchanged integer-price clamps and rejected price-save behavior. This does not
certify concurrent repair/rename or completion idempotency.
