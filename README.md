# Gold Manager v2

A multiplayer football manager game. Manage your team, train players, compete in leagues, and negotiate transfers in a living world with AI-driven opponents and live match simulation.

Built with PHP 8.3 / Yii2, a Go match worker, and a Docker-based infrastructure stack.

**Status:** Active development.

## Stack

| Service | Technology |
| --- | --- |
| Web application | PHP 8.3 + Yii2 |
| Live match engine | Go worker (`worker-go/`) |
| Job scheduler | Go orchestrator (`orchestrator_schedule` table) |
| Database | MariaDB 10.11 |
| Cache / queue | Redis 7 |
| Reverse proxy | Caddy + Nginx |
| AI commentary | Configurable LLM provider |
| Queue workers | PHP (x2) |

## Quick start

```bash
cp .env.example .env
# edit .env as needed

docker compose up -d
```

The entrypoint runs `composer install`, migrations, and world seeding automatically on first boot.

Application available at `http://localhost:30203`.

## Development

```bash
# run unit tests
docker compose exec -w /var/www/html php vendor/bin/codecept run Unit

# run Go worker tests
docker compose exec worker-go go test ./...

# check engine parity (PHP match engine vs Go worker)
bash scripts/check-engine-parity-pre-push.sh
```

If you touch `worker-go/engine/match.go`, run `docker compose exec worker-go go test ./...` before push.

Set up the pre-push hook to catch parity violations automatically:

```bash
chmod +x .githooks/pre-push scripts/check-engine-parity-pre-push.sh
git config core.hooksPath .githooks
```

## Documentation

- [`docs/architecture.md`](docs/architecture.md) — system architecture
- [`docs/game-formulas.md`](docs/game-formulas.md) — gameplay formulas
- [`docs/testing.md`](docs/testing.md) — test setup

## License

See [LICENSE](LICENSE) (GPL-3.0-or-later).
