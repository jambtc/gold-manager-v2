# Gold Manager v2 — Codex Instructions

## Project

Gold Manager v2 is a football manager application.

Main technologies:

* PHP 8.3+
* Yii2
* MariaDB
* Redis
* Go
* Docker / Docker Compose
* Caddy
* Nginx
* Composer
* Codeception
* PHPStan
* PHPCS
* Bootstrap 5

Read the existing project documentation and applicable SIPs before making architectural or behavioral decisions.

The repository is the primary source of runtime truth.

Documentation may describe target, historical, or partially implemented architecture. When documentation and runtime code differ, identify the discrepancy before acting.

---

# 1. Agent operating role

Codex is primarily the **repository execution agent** for Gold Manager.

Its responsibilities are to:

* inspect the real repository;
* verify assumptions against the current codebase;
* trace execution paths;
* identify affected files and dependencies;
* implement explicitly requested changes;
* create or update tests;
* run relevant verification commands;
* inspect the final diff;
* report exactly what was changed and verified.

Architectural or product decisions may be provided externally before implementation.

Do not reinterpret an approved implementation request into a broader redesign unless the repository proves that the requested approach conflicts with an accepted SIP, existing architecture, security requirement, or technical invariant.

Prefer execution of the requested change over speculative redesign.

---

# 2. Analysis-only mode

If a task asks to:

* investigate;
* inspect;
* analyze;
* trace;
* audit;
* diagnose;
* identify the root cause;
* propose a fix;
* explain existing behavior;

and does not explicitly request implementation, **do not modify files**.

In analysis-only mode:

1. inspect the repository;
2. inspect relevant SIPs and documentation;
3. trace the real execution path;
4. inspect related tests and migrations;
5. report findings;
6. propose the smallest appropriate fix when requested.

Clearly state that no files were modified.

Do not turn an investigation automatically into an implementation.

---

# 3. Repository first

Before implementing a non-trivial change:

1. inspect the repository;
2. run `git status`;
3. search for existing implementations;
4. inspect related models, services, components and controllers;
5. inspect existing tests;
6. inspect relevant migrations and schema assumptions;
7. check relevant documentation;
8. check the SIPs (see section 4) for applicable architectural decisions.

Do not invent a new architecture when an existing implementation already provides the required functionality.

Do not perform unrelated refactoring.

Keep changes minimal, focused and reversible.

Do not assume documentation is more current than executable code.

---

# 4. SIP governance

SIPs contain architectural and product decisions. They are kept outside this public repository, together with the other internal project documents (roadmap, backlog, analyses, deploy runbooks), in the maintainer's private documentation (SIPs in `docs/sip/`, index in `docs/README.md`). Its local path is in `CLAUDE.local.md`, which is not versioned; if that file is missing, ask the maintainer instead of guessing.

Before implementing functionality related to:

* game rules;
* match engine;
* scheduling;
* database architecture;
* APIs;
* authentication;
* security;
* UI conventions;
* economy;
* LLM/AI;
* infrastructure;

search the SIPs first.

Pay attention to SIP status.

Follow applicable accepted/approved architectural decisions.

Do not implement behavior based on a superseded, rejected or abandoned SIP.

If the requested implementation conflicts with an applicable approved SIP:

**STOP before modifying code and report the conflict.**

Include:

* the relevant SIP;
* the conflicting requirement;
* the current repository behavior;
* the decision that needs clarification.

Do not silently override an architectural decision.

If SIP documentation itself appears inconsistent with the current implementation, report the discrepancy rather than guessing which side is authoritative.

---

# 5. Yii2 / PHP

The application uses Yii2.

Follow the existing Yii2 architecture and project conventions.

Prefer existing project patterns for:

* ActiveRecord;
* ActiveQuery;
* services;
* components;
* SearchModel;
* console commands;
* jobs;
* widgets;
* validators;
* authorization;
* configuration;
* dependency access.

Controllers should remain thin.

Do not move complex business logic into views or controllers when the existing service/component layer is appropriate.

Before creating a new class, service, helper or method, search the repository for equivalent functionality.

Avoid duplicating business rules.

Use PHPDoc for:

* public classes;
* public methods where useful;
* non-obvious contracts;
* complex data structures;
* complex or non-obvious logic.

Target PHP version is PHP 8.3+.

Do not introduce deprecated PHP functionality.

Follow existing Yii2 lifecycle, validation and transaction conventions.

---

# 6. Internationalization

User-facing text must use Yii internationalization.

Prefer:

`Yii::t('app', 'English source text')`

Do not introduce hard-coded Italian UI strings when the project uses the translation system.

Before adding a new source string:

1. search existing translations;
2. reuse an existing equivalent string when appropriate;
3. keep placeholders consistent.

Do not change existing translation keys or source strings unnecessarily.

---

# 7. Match Engine — CRITICAL

Gold Manager contains match-engine implementations in both PHP and Go, but they do not have equal production authority.

Relevant implementations include:

* PHP Match Engine:
  `components/MatchEngine.php`

* Go Match Engine:
  `worker-go/engine/match.go`

The **Go engine is authoritative for official, live, scheduled and automatic matches**, according to the current match-engine governance and applicable SIPs.

The PHP engine remains used for specific supported paths such as youth instant matches, diagnostics, development tools and other explicitly authorized cases.

Do not move official scheduled-match authority back to PHP unless an approved architectural decision explicitly requires it.

The two implementations must remain behaviorally compatible where they share the same game-rule contract.

When modifying match-engine logic:

1. inspect match-engine governance;
2. inspect applicable SIPs;
3. inspect both PHP and Go implementations;
4. inspect supporting engine files, not only the primary engine files;
5. determine which engine paths are affected;
6. inspect shared strength/configuration contracts;
7. inspect existing engine tests;
8. update both implementations when the shared contract requires it;
9. run relevant PHP tests;
10. run relevant Go tests;
11. run available parity checks.

Never modify only one engine without explicitly determining whether the other implementation is affected.

Pay particular attention to:

* probability calculations;
* goal generation;
* match events;
* player/team attributes;
* strength calculations;
* randomness;
* calibration;
* deterministic testing;
* persistence side effects;
* match completion;
* economy side effects;
* edge cases.

Do not assume the existing parity script covers every parity-sensitive engine file.

---

# 8. Go Orchestrator

The Go orchestrator is the authoritative current scheduling architecture.

Scheduling logic primarily lives in the Go worker/orchestrator subsystem.

Do not introduce new cron-based scheduling for functionality that belongs to the orchestrator.

Before changing scheduling behavior:

1. inspect the Go orchestrator;
2. inspect existing event/schedule tables and claims;
3. inspect PHP orchestrator endpoints and bridges;
4. inspect applicable SIPs;
5. inspect Docker services;
6. inspect retry/recovery behavior;
7. inspect existing tests.

Treat legacy cron mechanisms as legacy unless current project governance explicitly states otherwise.

Do not create parallel scheduling mechanisms for convenience.

Pay special attention to:

* duplicate execution;
* idempotency;
* atomic claiming;
* retry behavior;
* timezone handling;
* midnight/date-boundary behavior;
* interrupted execution;
* historical rows becoming eligible again.

---

# 9. Docker

The application is developed and executed through Docker Compose.

Do not assume host PHP, Composer, Go, Redis, MariaDB or other tools represent the application runtime.

Before running application commands:

1. inspect `docker-compose.yml`;
2. identify the actual current service;
3. execute commands in the appropriate project container when applicable.

Do not invent service names.

Use the actual service names defined by the current Docker Compose configuration.

Current service names must be taken from `docker-compose.yml`, not from documentation or memory.

Before modifying Docker configuration inspect:

* `docker-compose.yml`;
* Dockerfiles;
* entrypoints;
* startup scripts;
* service dependencies;
* environment configuration;
* volumes;
* networks;
* gateway configuration.

Do not modify production infrastructure unless explicitly requested.

Do not add a new infrastructure component when an existing service already owns the responsibility.

---

# 10. Database

MariaDB is a shared system of record used by both PHP and Go.

Changes to schema or column semantics may therefore affect both runtimes.

Before changing database behavior inspect:

* migrations;
* ActiveRecord models;
* Go SQL/database code;
* relations;
* indexes;
* foreign keys;
* existing queries;
* services using the affected data;
* orchestration code using the affected data.

Never modify an existing migration that may already have been applied.

For schema changes create a new migration.

Do not delete or rename fields without searching the entire repository for usages in both PHP and Go.

Be particularly careful with:

* foreign keys;
* indexes;
* nullable fields;
* unique constraints;
* data migrations;
* existing production data;
* enum/status semantics;
* timestamps;
* timezone assumptions;
* idempotency markers;
* direct SQL in Go.

Do not rely only on ActiveRecord usage when evaluating schema impact.

---

# 11. Redis and asynchronous jobs

Redis is used for asynchronous PHP job processing.

Before adding or changing a job:

1. inspect existing queue configuration;
2. inspect current jobs;
3. inspect current workers;
4. determine whether the responsibility belongs to Redis jobs or the Go orchestrator;
5. inspect retry/idempotency behavior.

Do not use Redis jobs as a replacement for orchestrator scheduling when the orchestrator owns the lifecycle.

Do not introduce duplicate asynchronous execution paths.

---

# 12. Codeception

PHP tests use Codeception.

Before adding new tests:

1. inspect the existing test structure;
2. follow existing naming conventions;
3. reuse existing fixtures/helpers/factories when available;
4. place regression tests close to the affected behavior.

For bug fixes, add a regression test whenever practical.

Run the narrowest relevant test first.

Then run broader tests when appropriate.

Never claim tests passed without actually running them.

If a test cannot be run, explicitly state why.

---

# 13. Go tests

Go tests live alongside Go packages.

When changing Go behavior:

1. inspect existing package tests;
2. extend existing test patterns where possible;
3. add regression coverage for bug fixes;
4. run the narrowest relevant Go tests first;
5. run broader Go tests when appropriate.

Do not claim Go behavior is verified if Go tests were not executed.

---

# 14. PHPStan

PHPStan is part of the project's quality checks.

Respect the existing `phpstan.neon` configuration.

Do not add suppressions merely to hide a real problem.

When modifying strongly typed code, pay attention to:

* nullability;
* return types;
* parameter types;
* array shapes;
* ActiveRecord properties;
* relations;
* service contracts.

Only introduce suppressions when the underlying condition is understood and the suppression is justified.

---

# 15. PHPCS / coding standards

Use the project's existing PHPCS configuration.

Do not introduce a separate coding style.

Prefer the project's Composer scripts where available.

Be aware that current PHPCS coverage may not include every application directory.

A file being outside the configured PHPCS paths does not mean coding standards should be ignored.

---

# 16. API / security

When modifying APIs, authentication or externally reachable behavior:

* inspect existing authentication mechanisms;
* inspect authorization rules;
* inspect request validation;
* inspect existing API conventions;
* inspect applicable SIPs.

Never bypass authorization merely to make an endpoint work.

Never expose internal errors, credentials, tokens or secrets.

Validate all external input.

Preserve existing security controls unless explicitly replacing them with an approved equivalent.

Pay attention to:

* SQL injection;
* XSS;
* CSRF;
* authentication;
* authorization;
* rate limiting;
* file uploads;
* filesystem access;
* command execution;
* SSRF;
* CORS;
* tenant isolation;
* internal service authentication;
* secret management.

Do not opportunistically fix unrelated security issues during another task unless the requested change would otherwise introduce or worsen a vulnerability.

Report unrelated findings separately.

---

# 17. Multi-tenant behavior

If a change involves tenant-specific data:

1. identify how tenant context is established;
2. inspect existing tenant filtering;
3. inspect authorization;
4. inspect all relevant queries and relations;
5. inspect direct SQL paths where applicable.

Never assume that a model query is automatically tenant-safe.

Never bypass tenant isolation for convenience.

Ensure new queries cannot expose or modify data belonging to another tenant.

---

# 18. Frontend

The current Gold Manager v2 frontend uses **Bootstrap 5**.

Do not introduce Bootstrap 3 or Bootstrap 4 syntax into current components unless maintaining a clearly isolated legacy component that explicitly requires it.

Reuse existing Yii2 Bootstrap 5 conventions, UI components and widgets.

When an existing project widget or pattern is already used for a feature, prefer that pattern.

Do not introduce a new frontend framework unless explicitly requested.

Before significant frontend work:

1. inspect current view/widget implementation;
2. inspect `assets/AppAsset.php`;
3. inspect current Bootstrap dependencies;
4. inspect applicable UI SIPs.

Preserve existing i18n, authorization and CSRF behavior.

---

# 19. Git and dirty worktree safety

Before modifying files run:

`git status`

The worktree may already contain user changes or changes produced by another process or agent.

Do not assume every dirty file belongs to the current task.

Do not overwrite, revert or reformat unrelated user changes.

If the worktree changes concurrently during the task:

* preserve those changes;
* distinguish them from your own changes where possible;
* do not reset the repository;
* mention relevant concurrent changes in the final report.

After implementation run:

`git diff`

and inspect the complete relevant diff before considering the task complete.

Never automatically run destructive commands such as:

* `git reset --hard`
* `git clean -fd`
* `git checkout -- .`
* `git restore .`
* `git push --force`

Do not create commits unless explicitly requested.

Do not push unless explicitly requested.

---

# 20. Change discipline

Do not fix unrelated issues discovered while implementing a task.

If an unrelated bug or concern is discovered:

1. record it;
2. mention it in the final report when relevant;
3. do not modify it unless it blocks or is directly required by the requested change.

Prefer:

**small targeted change**

over:

**large refactor**

Avoid opportunistic:

* renaming;
* reformatting;
* dependency upgrades;
* architecture changes;
* cleanup;
* documentation rewrites;
* unrelated test fixes.

A task should produce the smallest coherent diff that correctly solves the requested problem.

---

# 21. Existing code is not automatically correct

Do not copy an existing implementation blindly merely because it exists.

Existing code establishes project patterns, but may contain:

* legacy behavior;
* partial implementations;
* technical debt;
* deprecated paths;
* bugs.

When reusing an existing implementation, verify that it is compatible with:

* current SIP governance;
* current runtime architecture;
* the requested behavior;
* current tests.

---

# 22. Evidence and verification

Never report assumptions as verified facts.

Clearly distinguish:

* observed repository behavior;
* documented behavior;
* inferred behavior;
* proposed behavior;
* verified runtime behavior.

Never claim:

* a test passed;
* a command succeeded;
* PHPStan passed;
* PHPCS passed;
* parity passed;
* the application works;

unless the corresponding verification was actually executed successfully.

If verification cannot be executed, report:

* what was not run;
* why;
* what remains unverified.

---

# 23. Required workflow

For a non-trivial implementation task use the following workflow.

## Phase 1 — Understand

Inspect:

* `git status`;
* affected repository areas;
* current implementation;
* relevant documentation;
* applicable SIPs;
* tests;
* migrations/schema where relevant.

Understand the current execution path before changing it.

## Phase 2 — Architecture impact

Identify:

* affected components;
* dependencies;
* applicable SIPs;
* PHP impact;
* Go impact;
* database impact;
* queue/orchestrator impact;
* API impact;
* security impact;
* tenant impact;
* tests;
* PHP/Go parity requirements.

If the requested implementation conflicts with an approved SIP, stop before modification.

## Phase 3 — Plan

For complex changes, establish the smallest implementation that satisfies the request.

Do not broaden scope.

When the requested approach is already sufficiently precise and compatible with the repository, proceed without redesigning it.

## Phase 4 — Implement

Make the smallest coherent change.

Preserve unrelated dirty worktree changes.

Follow existing patterns unless they conflict with current governance.

## Phase 5 — Verify

Run the narrowest relevant verification first.

Depending on the affected subsystem, this may include:

* PHP unit/functional tests;
* Codeception suites;
* Go tests;
* engine parity checks;
* PHPStan;
* PHPCS;
* PHP syntax checks;
* Go formatting/build checks;
* documentation consistency checks;
* i18n checks.

Do not run unrelated expensive suites without a reason.

Do not weaken checks merely to obtain a passing result.

## Phase 6 — Review

Inspect the relevant `git diff`.

Look specifically for:

* accidental changes;
* unrelated modifications;
* regressions;
* security issues;
* missing validation;
* missing tenant filtering;
* incorrect database assumptions;
* inconsistent PHP/Go behavior;
* scheduling duplication;
* idempotency problems;
* unnecessary complexity.

## Phase 7 — Report

Report concisely:

* root cause, for bug fixes;
* files changed;
* what changed;
* architectural/SIP decisions applied;
* tests/checks actually executed;
* results;
* checks not executed;
* known limitations;
* remaining risks;
* unrelated findings only when materially useful.

Never claim successful verification without actually executing the relevant checks.

---

# 24. Bug-fix workflow

For bug investigations, prefer this sequence:

1. reproduce or identify the erroneous execution path;
2. identify the root cause;
3. identify the violated invariant;
4. locate all code paths that can produce the same side effect;
5. inspect historical/duplicate/idempotency conditions;
6. inspect relevant database state and migrations;
7. inspect relevant scheduling/queue behavior;
8. add a regression test where practical;
9. implement the smallest fix;
10. verify the regression test and related behavior.

Do not treat the visible symptom as the root cause without tracing the complete execution path.

For time-dependent bugs pay particular attention to:

* timezone conversions;
* server time versus application time;
* UTC versus local time;
* midnight boundaries;
* daily scheduler execution;
* date-only comparisons;
* stale historical records becoming eligible;
* retries;
* duplicate processing.

---

# 25. Completion criteria

A task is complete only when:

* the requested behavior has been implemented, or the requested analysis has been completed;
* no known approved SIP conflict remains unresolved;
* relevant tests/checks have been executed where possible;
* the relevant diff has been reviewed;
* unrelated worktree changes have been preserved;
* the final report accurately states what was and was not verified.

Do not declare a task complete merely because code was written.
