# Gold Manager v2 Testing

> Aggiornato: 2026-12-15

## Test database

Unit tests use a dedicated MariaDB schema.

Default connection:

```php
mysql:host=mariadb;port=3306;dbname=gold_manager_test
```

The connection can be overridden with:

- `DB_HOST_TEST`
- `DB_PORT_TEST`
- `DB_NAME_TEST`
- `DB_USER_TEST`
- `DB_PASSWORD_TEST`

If a fresh environment is created, initialise it with:

```bash
docker compose exec -T mariadb \
  mariadb -uroot -proot_secret -e \
  "CREATE DATABASE IF NOT EXISTS gold_manager_test CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci; GRANT ALL PRIVILEGES ON gold_manager_test.* TO 'gm_user'@'%'; FLUSH PRIVILEGES;"

docker compose exec -T php \
  php tests/Support/bin/yii migrate --interactive=0
```

The application entrypoint does not migrate this schema. Run the `migrate` command again
after pulling or adding migrations: on an outdated schema the tests prove nothing.

## Mock users

Auth-related unit tests seed their own users through
`tests/Support/TestUserSeeder.php`.

Seeded identities:

| ID | Username | Role | Password / token |
|----|----------|------|------------------|
| 100 | `admin` | `admin` | `100-token`, auth key `test100key` |
| 101 | `demo` | `manager` | password `demo`, token `101-token` |

The seeder deletes and recreates only `admin`, `demo`, id `100`, and id `101`.
It does not touch production data because tests point at `gold_manager_test`.

## Commands

Run PHP unit tests:

```bash
docker compose exec -T php \
  vendor/bin/codecept run Unit
```

CI runs the Unit and Functional suites on every pull request to `main`, after applying
every migration to an empty database.

Run Go worker tests locally:

```bash
cd worker-go
go test ./...
```

Optional isolated cache:

```bash
cd worker-go
GOCACHE=/tmp/gold-manager-go-cache go test ./...
```

## Go engine baseline (SIP-0097)

The Go worker now includes real unit tests in addition to package compilation:

```text
worker-go/engine/character_test.go
worker-go/engine/match_test.go
```

Current deterministic coverage includes:

- trait normalization;
- match trait scalar rules;
- legacy trait helpers;
- effort goal modifier;
- effort injury modifier;
- half-time pause configuration bounds;
- kickoff side determinism;
- side inversion helper;
- float clamp helper.

The CI workflow runs `go test ./...` from `worker-go/` when the directory exists.

DB-backed Go engine tests are still planned for a later phase:

- seeded goal-rate simulation;
- set-piece sequence resolution;
- cards and injuries;
- full-time idempotency;
- standings update idempotency;
- live tactical command processing.

## Temporary time travel (SIP-0053)

For local functional QA only, enable manager button `+1 giorno (test)`:

```bash
export GM_TEST_TIME_TRAVEL=1
docker compose up -d --force-recreate php
```

Prerequisites:

- app running in `YII_ENV_DEV`
- authenticated manager/admin session

Behavior:

- `POST /test-time/advance-day`
- shifts all scheduled fixtures by `-86400` seconds
- blocked if live fixtures are currently playing
