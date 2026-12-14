# Gold Manager v2 Architecture

## Goals

- Modernize the legacy football manager application.
- Move from procedural PHP 7.4 patterns to a layered architecture.
- Separate domain logic from presentation.
- Introduce migrations, testing, APIs, services and reusable UI components.
- Make the platform scalable for multiplayer gameplay and future mobile clients.

## Proposed stack

### Backend

- PHP 8.3
- Yii2
- REST API modules
- Service layer
- Repository pattern
- Queue support
- JWT authentication

### Frontend

- Bootstrap 5
- Responsive admin layout
- Progressive enhancement with AJAX
- Optional future Vue 3 integration

### Infrastructure

- Docker Compose
- Nginx
- PHP-FPM
- MariaDB/MySQL
- Redis

## Application layers

### Presentation layer

Responsible for:

- HTML rendering
- Forms
- Validation feedback
- Client-side interactions

### API layer

Responsible for:

- JSON APIs
- Mobile compatibility
- Internal integrations

### Domain layer

Contains:

- Game rules
- Match calculations
- Economy calculations
- Team management logic
- Ranking updates

### Persistence layer
Contains:
- ActiveRecord models
- Repositories
- Migrations
- Query abstractions

### Real-time Engine Layer (v2.1+)
- **Go Worker**: Handles tick-by-tick simulation in background.
- **SSE Hub**: Broadcasts events to clients without DB polling.
- **Command Channel**: Consumes `match_command` table to apply live manager actions.
- **Traits Engine**: Applies player character modifiers (Grintoso, etc.) in Go.

### Job Scheduling (Go Orchestrator)

All periodic game-engine tasks are scheduled by the Go orchestrator. This is the only source of truth.
The old cron container is legacy only and must not be used for new flows.

- **orchestrator_schedule** table: defines each job (`job_name`, `interval_seconds`, `next_run_at`).
- **runner.go** (`worker-go/orchestrator/`): polls the table, calls internal PHP endpoints via HTTP.
- **OrchestratorController** (`controllers/OrchestratorController.php`): receives HTTP calls from Go, delegates to `OrchestratorTaskBridge`.
- **OrchestratorTaskBridge** (`components/OrchestratorTaskBridge.php`): calls the actual PHP console commands.

Scheduled jobs:

| Job name | Interval | Description |
| --- | --- | --- |
| `economy.pay_wages` | 7d | Pay player and staff wages (weekly) |
| `economy.weekly_recovery` | 7d | Recovery, injury ticks, card resets |
| `economy.daily_training` | 24h | Apply daily training effects |
| `engagement.rebuild_reputation` | daily 18:00 Europe/Rome | Reconcile league-only club/manager rivalries and manager reputation |
| `game.apply_match_rewards` | 5m | Idempotent safety-net for rewards missed by near-real-time `match.rewards` events |
| `game.cup_progress` | 1m | Create cups only in synchronized pre-season, then advance knockout brackets; idempotent, no cron |
| `economy.loan_returns` | 5m | Check and process expired loans |
| `economy.auto_rollover` | 24h | Season rollover when conditions met |
| `economy.expansion_pool` | 24h | Ensure transfer pool is populated |
| `economy.market_refresh` | 4h | Top-up free-agent and staff pools |
| `economy.expire_transfers` | 1h | Expire listings, process CPU seller responses and create CPU transfer/loan offers |
| `economy.apply_cpu_ai_decisions` | 5m | Claim and apply pending CPU AI decisions with bounded retries |
| `economy.flash_refresh` | 4h | Generate new flash opportunities |
| `economy.academy_develop` | 7d | Youth academy weekly development tick |
| `economy.daily_digest` | 24h | Send daily summary digest |
| `game.cpu_formations` | 24h | Refresh CPU formations; weekly-stable module variation biased by head-coach `playing_style` |
| `market.resolve_auctions` | 1m | Resolve expired market auctions |
| `notification.dispatch` | 1m | Dispatch pending notifications |
| `notification.pre_match` | 1m | Send pre-match notifications |
| `scouting.process` | 30m | Process pending scouting jobs |
| `scouting.recommend` | 4h | Generate proactive scouting recommendations |

`economy.pay_wages` genera inoltre un evento isolato `cpu.economy_tick` per ogni squadra
CPU. Il tick settimanale esegue manutenzione rosa/staff e `CpuCoachReviewService`: valuta
il rendimento del capo allenatore e, se necessario, piazza una vera asta staff. L'esito
viene finalizzato da `market.resolve_auctions`; nessun cron o job Go aggiuntivo.

The cron container (`docker/cron-entry.sh`) is deprecated and must be treated as legacy reference only.
`GM_ORCHESTRATOR_ENABLED=1` in `.env` activates the orchestrator loop and is the runtime source of truth.

Cup scheduling belongs exclusively to `game.cup_progress`. `CupCompetitionService` creates one
national cup per country/season for Serie A/B/C only after the new league calendars exist and all
standings are still at zero. It creates the international Champions Cup in the same synchronized
pre-season window, using the previous season's `standing_archive` for qualification. Deploying
the feature during an active season therefore creates no retroactive cup. Both cups use
single-match knockout ties, extra time and penalties; cup fixtures never update league standings.

### Admin Activity Monitor

`/admin/activity` is the read-only operational monitor defined by SIP-0220. It merges existing
canonical sources instead of duplicating domain events:

- `match_event` for significant live match transitions;
- `team_transaction` for economy, market, staff, stadium and infrastructure;
- `news_item` for application notifications, excluding private messages;
- `training_snapshot` and `formation` for squad management;
- `orchestrator_run` for scheduled job execution;
- `admin_activity_log` only for formation and training actions without another durable history.

The browser polls `/admin/activity-feed` every three seconds. This polling is UI refresh, not
game scheduling: no cron is involved and orchestrator remains the only scheduling point of truth.
`match_event.created_at` has a database default so direct Go worker inserts and PHP inserts share
the same activity timeline.

`/admin/orchestrator` also exposes application-level runtime health. A schedule is healthy only
when it has a successful run within two windows of its own frequency and its response represents
successful domain work. The page also checks failed/overdue events, unreconciled human match
revenue and rewards, current manager reputation/rivalry projections, and latest CPU AI decision
application. `GM_ORCHESTRATOR_HEALTH_FAILED_THRESHOLD` controls the 24-hour failed-event alert
threshold (default `5`). These checks are read-only and never replace orchestrator processing.

### CPU transfer offer flow

- Listed-player sales and loans use real `transfer_offer` rows. CPU clubs do not acquire listed players directly.
- Each hourly cycle evaluates every active listing once and creates at most one CPU offer per listing.
- One CPU club can submit at most one offer per cycle and cannot submit twice for the same listing.
- Human-manager listings are evaluated before CPU-owned listings, preventing starvation in large worlds.
- A CPU club can keep at most `GM_CPU_TRANSFER_ACTIVE_LISTING_MAX` active sale listings (default `3`).
- Lifetime CPU offer cap follows `transfer.interested_clubs`; interest uses natural-role OVR, not `general_skill`.
- CPU sellers process existing offers before new CPU offers are generated. A new offer therefore remains visible for at least one cycle.
- Sales respect `TransferWindowService`; loans remain available throughout the season.
- `GM_CPU_TRANSFER_OFFER_CHANCE` controls hourly probability (default `15`), while urgency raises it for old or expiring listings.
- `GM_CPU_TRANSFER_ROSTER_MAX` limits CPU buyer roster size (default `26`).
- Seller receives the standard market notification for every real CPU offer.
- `transfer.interested_clubs` is only an interest estimate. The manager opens the owned listing detail and can accept only concrete pending `transfer_offer` rows; acceptance immediately completes the sale/loan and rejects competing offers.
- Every offer is checked against the buyer's current budget when created, displayed, processed by `economy.expire_transfers`, and accepted. Acceptance locks the buyer row, preventing concurrent purchases from overspending the same budget.
- If the budget later falls below a pending offer, a CPU bid may be reduced by at most 20%; a larger shortfall withdraws it. Human bids are always withdrawn rather than changed without manager consent.
- Buyer-side pending offers compare `transfer_offer.offered_fee` with `transfer.rival_bid_amount`. A lower offer is highlighted as outbid in **My bids** and can be raised directly; updates must exceed the current rival amount.

### World Persistence & Expansion
- **Hierarchical Leagues**: Tiers (A/B/C) and Groups (1, 2, 3...) for infinite scaling.
- **Dynamic Seeder**: Automatically generates new league groups on demand.

## Domain modules
... (omitted) ...

## Long term goals
- Multiplayer support (Shared World)
- Advanced AI-controlled teams
- Mobile application
- Native WebSocket support (as alternative to SSE)
