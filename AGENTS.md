# AGENTS.md — tracker-lp-bits

## Project overview

Private BitTorrent tracker built on NexusPHP, modernised with Laravel 13 + Filament 5.
PHP 8.4+, MySQL, Redis, MeiliSearch. Docker Compose stack for local development.

## Tech stack

- **Backend:** Laravel 13, PHP 8.4, Filament 5
- **Database:** MySQL 9 (Docker), Redis 7
- **Search:** MeiliSearch
- **Queue:** Redis (default)
- **Frontend:** Blade templates, legacy NexusPHP themes; Filament ships its
  own assets — there is no Node/Vite build step (removed in step 1.1)
- **Tailwind layer:** converted Blade components use utility classes from
  `public/css/nxt.css`, compiled by `scripts/build-css.sh` (standalone
  Tailwind CLI — still no Node). `make css` builds it, `make css-watch`
  rebuilds on change; the output is gitignored and built inside
  `Dockerfile.prod`. Utilities only — no preflight, legacy markup is
  unaffected. Semantic tokens map via `@theme inline` in
  `resources/css/nxt.css` (`border-nxm-border`, `bg-nxm-surface`, …)
- **Interactivity:** Livewire 4 components on public pages (`wire:*`
  directives do not eval). Plain Alpine `x-data` needs `unsafe-eval`,
  which the strict public CSP does not allow — do not add `x-data` to
  legacy-chrome pages; Filament routes already run the relaxed policy

## Key directories

- `app/Http/Controllers/` — controllers (legacy + modern)
- `app/Services/` — service classes (PageService, domain services)
- `app/Repositories/` — data access layer
- `app/Support/` — helper classes (Cache, Logger, Auth, HTML, etc.)
- `app/Models/` — Eloquent models
- `app/Filament/` — Filament admin resources
- `app/Services/Installer/` — install/upgrade services backing `app:install`/`app:upgrade`
- `routes/legacy/` — legacy route mappings (PHP file routes)
- `config/` — Laravel configuration
- `database/migrations/` — migrations
- `tests/` — PHPUnit test suites (Unit + Feature + Architecture)
- `.agents/skills/` — E2E testing playbooks; architecture decisions are recorded in this file (see "Architecture Decision Records")

Directory and test counts are intentionally not hard-coded here — they
drifted repeatedly. See `DocsConsistencyTest` for the automated checks
that keep this file in sync.

## Build & run commands

```bash
# Docker stack
docker compose up -d --build
docker compose exec php composer install
docker compose exec php php artisan migrate:fresh --seed --force
docker compose exec php php artisan meilisearch:import

# Create admin user
docker compose exec php php artisan user:reset_id_auto_increment \
  --auto_increment=10001 --admin=sysop --password=TestPass2026 --email=sysop@example.com
```

## Verification commands

```bash
# One-command test runner (W0-06): uses docker-compose.test.yml overlay
# with isolated DB_DATABASE=nexusphp_testing and REDIS_PREFIX=test_
make test              # all suites (migrate:fresh + phpunit; Feature runs last under NEXUS_LEGACY_CONTEXT=1)
make test-unit         # unit only (no DB/Redis needed, fast)
make test-integration  # service/repository layer on a live test DB
make test-feature      # feature only (IN_NEXUS=true via NEXUS_LEGACY_CONTEXT=1)
make test-architecture # architecture ratchets only
make test-performance  # EXPLAIN/query-plan regression tests
make test-lint         # Pint + PHPStan

# Or via composer (inside the php container)
docker compose exec -T php composer test
docker compose exec -T php composer test:unit
docker compose exec -T php composer test:integration
docker compose exec -T php composer test:lint

# Manual (legacy approach)
docker compose exec -T php vendor/bin/pint --test
docker compose exec -T php vendor/bin/phpstan analyse --no-progress --memory-limit=2G
docker compose exec -T redis redis-cli -a "${REDIS_PASSWORD}" FLUSHDB
DB_DATABASE=nexusphp_testing docker compose exec -T -e DB_DATABASE=nexusphp_testing php vendor/bin/phpunit --no-coverage

# Architecture ratchet tests only
DB_DATABASE=nexusphp_testing docker compose exec -T -e DB_DATABASE=nexusphp_testing php vendor/bin/phpunit --testsuite Architecture --no-coverage

# Security audit
docker compose exec -T php composer audit
```

## Coding conventions

- **PHPStan:** level 8 must pass — all code is strictly typed
- **Pint:** Laravel preset — run `vendor/bin/pint --test` before pushing
- **Return types:** all public methods should have return type declarations
- **Class cohesion:** `RepositorySizeTest` gates `app/Repositories` and `app/Services` by `MAX_PUBLIC_METHODS = 20` and `MAX_CONSTRUCTOR_DEPS = 8` — file length is intentionally not gated (a cohesive class may be long); don't split classes just to satisfy a line counter
- **DI:** use constructor injection or `app()` — avoid `new Repository()` in services
- **Facades:** `DB::`, `Cache::`, `Redis::`, `Auth::` — `NexusDB` no longer exists (removed with the legacy installer); never reintroduce a parallel DB layer
- **NexusContext:** per-request context — use `NexusContext::instance()` or the wrapper classes (CurrentUser, PageState, UserUpdateBatch); no static facade
- **Current actor:** domain code (Repositories/Services/Livewire) reads the
  actor exclusively through `ActorContext` — inject it or call
  `ActorContext::current()`; `Auth::user()`, `Auth::id()`,
  `$request->user()`, and `CurrentUser` reads are banned there by
  `CurrentUserReadRatchetTest`. `CurrentUser` survives only as the
  write-side bridge (`promote()`/`set()` after out-of-band auth — passkey
  announce, SiteAccess); `ActorContext` hydrates from it. Controllers,
  middleware, and Filament resolve the guard directly — that is the
  boundary. Permissions go through `Permission::can(PermissionEnum::X)`,
  `ActorContext::can()`, or `PermissionChecker::userCan(PermissionEnum::X->value)`
  — never raw strings (`TypedPermissionRatchetTest`)
- **Blade escaping:** `SafeHtml::fromTrustedHtml()` performs NO sanitisation — `@safeHtml(SafeHtml::fromTrustedHtml($x))` is `{!! $x !!}` under another name. New `fromTrustedHtml` uses require justification in the PR; counts are ratcheted by `LegacyViewSurfaceTest` (plain text → `{{ }}`, attributes → context-specific escaping)
- **`View` in view data:** `View::gatherData()` eagerly `render()`s any `Renderable` placed as a top-level element of a `view(...)`/`@include`/`->with()` data array — the inner view reaches the template as a plain string and `{{ }}`/`@safeHtml` escapes it. Values destined for view data must be `SafeHtml`/`HtmlString` (Htmlable, not Renderable) or raw strings; `View` objects are safe only as properties on a DTO consumed via `{{ $vm->prop }}`, array elements nested inside a data array, or top-level returns (`render(): View`)
- **Comments:** do not add/remove comments unless asked
- **PHPStan stubs:** `tests/phpstan/globals.stub.php` is generated by
  `scripts/generate_globals_stub.py` from legacy global variables —
  keep the script, regenerate the stub when globals change
- **Git push/PR auth:** HTTPS remote, `credential.helper store` with a
  fine-grained PAT in `/root/.git-credentials` (outside the repo — never
  commit it). No `gh` CLI installed; create PRs via
  `POST https://api.github.com/repos/maximuml/tracker-lp-bits/pulls`.
  Full-repo `phpstan analyse` exceeds the default 600 s parallel-worker
  timeout on this box — run it scoped to touched paths.

## Architecture notes

- **Install/upgrade:** `php artisan app:install` (fresh) / `php artisan app:upgrade` (post-pull housekeeping) — both plain `DB::`/`Schema::`; the legacy web installer and its `NexusDB` layer were removed
- **PageServices:** `IndexPageService`, `UsercpPageService`, `MessagePageService`, etc. — render legacy pages via Blade
- **Legacy i18n:** the old `lang/en/lang_*.php` files are gone — the same arrays live in `resources/lang/en/<group>.php` at root namespace and resolve via `trans('<group>[.key]')`/`__()`
- **Events:** `App\Support\ModelEvent` enum + `ModelEventPublisher::publish()` for legacy-named channel events; Laravel `event()` listeners elsewhere
- **Settings:** `settings` table → `App\Support\Settings` → typed `SiteConfig` (cached in Redis); per-request page state (language folder, menu, key shortcuts) lives in `PageState`
- **Auth:** custom `NexusWebGuard` + challenge-response authentication + HMAC passkey login
- **Cache:** `NexusCache` (phpredis via the default Redis connection) with `allowed_classes: false` (Sprint 19 hardening)

## Architecture Decision Records

Condensed from the former `docs/adr/` directory (Nygard format: Context →
Decision → Consequences). Add new ADRs here as numbered subsections.

### ADR 0001: NexusWebGuard for cookie-based auth (Accepted, Sprint 0)

- **Context:** NexusPHP authenticates via a signed `c_secure_pass` cookie
  (user ID + expiry + `users.auth_version`, encrypted with the app key, or
  HMAC-signed with the per-user `auth_key` in the legacy format). The
  standard `session` guard could not accept existing cookies without
  forcing re-login, and BitTorrent clients authenticate via passkey, not
  sessions.
- **Decision:** Custom `NexusWebGuard` (`StatefulGuard`) reads the cookie via
  `AuthCookie::verifyToken()`, resolves the `User` via
  `NexusWebUserProvider`, and is registered as the `nexus-web` guard in
  `config/auth.php`. Cookie payloads must carry the current
  `users.auth_version`; password changes, password resets, auth-key
  rotation, hash upgrades, and logout-all increment it. Cookies without a
  version are rejected. A separate `passkey` guard handles tracker
  clients; Sanctum handles the API.
- **Consequences:** Sessions survive the migration; clear web/API/tracker
  separation, and password/reset flows revoke previously issued web cookies.
  Cost: custom guard needs its own security review and manual implementation
  of standard auth features. The legacy HMAC fallback (`users.auth_key`)
  was removed in W1-04 (commit 7fe8f4a) — only APP_KEY-encrypted tokens are
  accepted; stale HMAC cookies now fail verification like any invalid
  token.

### ADR 0002: NexusRequestMiddleware for URL rewriting (Accepted, Sprint 17; worker-safe since T-11)

- **Context:** Legacy URLs (`/details.php?id=5`, `/torrents.php`, …) must
  keep working for bookmarks, search engines and announce URLs embedded in
  `.torrent` files. Web-server rewrite rules are untestable and differ per
  server; explicit routes per script would need hundreds of entries.
- **Decision:** Global `NexusRequestMiddleware` detects the script name
  from `SCRIPT_FILENAME`/`SCRIPT_NAME`, rewrites `/foo.php?id=5` to `/foo?id=5`
  (or `/foo/5`), skips Laravel-only prefixes (`api/`, `livewire/`,
  `filament/`, `horizon/`, `nexusphp/`, `web/`) and boots the request
  context (`NexusContext`).
- **Consequences:** All legacy URLs work without web-server config; tested
  by `LegacySmokeTest` / `LegacyHeaderIsolationTest`; per-request reset via
  `CurrentUser::reset()`. Cost: ~0.1 ms regex per request and a 200+ line
  middleware with many edge cases. W2-11 proposes moving rewriting to
  `RouteServiceProvider` or OpenResty, leaving only context bootstrap.

### ADR 0003: SiteConfig typed configuration (Accepted, Sprint 20)

- **Context:** Site settings live in the `settings` table as dot-prefixed
  key/value pairs (`main.sitename`, `security.iv`, …). `Globals::get()`
  returned `mixed`, causing PHPStan level 8 violations, `'yes'` vs `true`
  bugs, and no autocompletion or validation.
- **Decision:** `App\Support\Config\SiteConfig::current()` returns a cached
  `MainConfig`; each prefix has a typed config class (`BasicConfig`,
  `TorrentConfig`, `SecurityConfig`, `BonusConfig`, …) whose accessors cast
  to `bool`/`int`/`string`/enum (e.g. `SecurityConfig::loginType()` returns
  `LoginType`), backed by the table + Redis cache.
- **Consequences:** Type-safe, IDE-friendly configuration access. Cost:
  each new setting needs a method in the right config class; the untyped
  `Globals` store was later removed — per-request page state lives in
  `PageState`, view-shared settings in `LegacyViewVariables`.

### ADR 0004: Stateless AnnounceService with AnnounceContext (Accepted, T-18, PR #616)

- **Context:** `/announce` is the hottest path (every client every
  30–90 s). The original service kept mutable per-request state on
  properties (`$this->user`, `$this->torrent`, …), making it untestable in
  isolation and prone to cross-request contamination.
- **Decision:** All state flows through an immutable readonly
  `AnnounceContext` DTO with `with*()` methods (`withUser()`,
  `withTorrent()`, `withTraffic()`, …). Each pipeline step
  (`authenticateUser`, `checkClient`, `loadTorrent`, …) takes a context and
  returns a new one. `lockRowsForUpdate` runs inside `DB::transaction()`
  with the context captured. Sub-components (`TrafficAccountant`,
  `CheaterDetector`, `HitAndRunHandler`, `RateLimiter`, `PeerLifecycle`)
  are stateless and constructor-injected.
- **Consequences:** Worker-safe, each step independently testable, explicit
  data flow, PHPStan level 8 clean. Cost: `AnnounceContext` is ~400 lines
  of `with*()` boilerplate, and the carried `ResponseBuilder` is still
  mutable (candidate for a future immutable refinement).

### ADR 0005: Architecture ratchet tests (Accepted, W0)

- **Context:** Measurable debt (`{!! !!}`, `@php`, `<table>` layouts,
  >500-line repositories, superglobals, GET+POST mixed routes) regressed
  silently because the three existing architecture tests were not in any
  PHPUnit suite and never ran in CI.
- **Decision:** (1) `Architecture` testsuite in `phpunit.xml`; (2) run it
  in CI on every push/PR; (3) new ratchets with baselines captured at the
  time — `LegacyViewSurfaceTest`, `RepositorySizeTest`, `NoSuperglobalsTest`;
  (4) `MAX_ALLOWED_ENTRIES` countdown on `MixedRouteAllowListTest`;
  (5) semantics `assertLessThanOrEqual(baseline, current)` — baselines may
  only be lowered, never raised.
- **Consequences:** Any PR adding a new `{!! !!}` or a 600-line repository
  fails CI; existing ratchets are enforced for the first time. Cost:
  developers must lower baseline constants when reducing counts, and
  `RepositorySizeTest` flags renamed/removed baseline files.

### ADR 0006: Repository contracts for the most-injected repositories (Accepted, step 3.1)

- **Context:** Repositories are injected by concrete class everywhere,
  which blocked unit tests: the hot classes are (or were) `final` and
  Mockery cannot mock final classes, so controllers/services depending on
  e.g. `UserRepository` could only be tested against a real database.
- **Decision:** The ten most-injected repositories expose a contract in
  `App\Contracts\Repositories\<Name>RepositoryInterface`, implemented by
  the concrete class and bound in `AppServiceProvider` (`bind`, not
  `singleton` — repositories are stateless per call site). Consumers
  type-hint the interface in constructors/properties; call sites that only
  need constants or static data keep the concrete import.
- **Consequences:** `Mockery::mock(XInterface::class)` +
  `app()->instance()` works for every covered dependency; verified by
  `RepositoryContractTest` (binding + swap) and
  `RepositoryInterfaceInjectionTest` (controller receives the mock). Cost:
  interface and implementation signatures must be kept in sync; new public
  methods on a covered repository must be added to its interface.

### ADR 0007: RedisGuard fail-open circuit breaker (Accepted, W5-04)

- **Context:** `/announce` and `/scrape` touch Redis in ~10 places (cache,
  rate limiting, tracker-URL lookup, metrics, IP log, purchase flow). A
  stopped Redis made every request pay ~5–10 s of `getaddrinfo` stalls and
  then 500 — under real announce load PHP-FPM workers pile up within
  seconds. `getaddrinfo` cost is not boundable by the socket timeout, so
  per-call timeouts cannot fix it.
- **Decision:** `App\Support\RedisGuard` — `attempt(callable, $fallback)`
  catches `RedisException`/`RedisClusterException`, marks Redis down via a
  shared flag file (redis-down under `storage/framework/cache/`, visible to all
  FPM workers), and returns a fallback. While flagged (30 s TTL) every call
  site fails fast; on expiry exactly one request becomes the prober
  (half-open, via `flock`-guarded probe window) instead of a stampede.
  Noncritical Redis touches are wrapped: `TrackerThrottle` (bypasses the
  limiter), `TrackerUrl` (reads the table directly), `Setting::get`,
  `AgentAllowRepository`, `NexusCache`, announce/scrape internals,
  metrics, IP log, purchase flow. Domain exceptions still propagate.
- **Consequences:** With Redis stopped, announce/scrape keep answering
  HTTP 200 in ~100–150 ms from the database path (measured by the k6
  `redis-degradation` scenario: p95 < 3 s, success > 80%). Cost: up to
  30 s of degraded (uncached, unthrottled) mode after Redis returns, and
  every new Redis call site on hot paths should go through `attempt()`.

### ADR 0008: MetricsCollector registry for /metrics (Accepted, W6-01)

- **Context:** `MetricsController` was a 491-line god file mixing ten
  metric domains (HTTP, DB, Redis, cache, scheduler, Horizon, tracker,
  MeiliSearch, outbox, app info) with Prometheus text formatting. Any new
  metric family grew the controller and had no isolated test seam.
- **Decision:** Each domain is a `MetricsCollector`
  (`App\Support\Metrics\Collectors\*`) emitting `list<string>` exposition
  lines; shared label/bucket/escaping logic lives in
  `PrometheusFormatter`; `MetricsRegistry` (bound in
  `AppServiceProvider`) holds the ordered collector list and injects
  `JobRepository` into `QueueMetricsCollector` only when the Horizon
  binding exists. The controller iterates the registry behind per-
  collector try/catch so one broken dependency cannot 500 the endpoint.
- **Consequences:** Controller is ~55 lines of orchestration; every
  collector has a unit test; new metric families add one collector +
  registry line instead of growing the controller. Cost: eleven more
  classes under `app/Support/Metrics/`.

### ADR 0009: GHCR publish + keyless cosign signing (Accepted, W8-05)

- **Context:** Production images were built locally on each deploy host
  and never published; the earlier cosign job was removed (PR #722)
  because signing local-only images is unverifiable. Without a registry
  there is no artifact identity to attest, and deploys can't prove the
  bytes they run match what CI tested.
- **Decision:** The `publish-images` job runs after the three prod gates
  on merge pushes to `php8`: it builds `Dockerfile.prod` + openresty,
  pushes `ghcr.io/<repo>/{php,openresty}` as `sha-<short>` + `latest`,
  signs both digests with cosign keyless (workflow OIDC identity, no
  private key to leak), attaches SLSA build-provenance attestations, then
  verifies the round-trip with `scripts/verify-image.sh` — the same
  script operators run. `deploy.sh --image` pulls the *verified digest*.
  `check-supply-chain-pins.sh` ratchets pins (SHA actions, digest base
  images, versioned tools, no runtime downloads).
- **Consequences:** Deploys can verify image provenance; rollback by
  digest is trivial. Cost: GHCR packages are private (repo is private)
  so deploy hosts need `docker login`; `latest` is a convenience tag —
  deploys should use `sha-*` tags or digests. Keyless signatures depend
  on Fulcio/Rekor availability at verify time.

### ADR 0010: Schema snapshot + upgrade-parity job for migrations (Accepted, W8-02)

- **Context:** Old migrations are not replayable under current code —
  enum constants moved (`Exam::TYPE_EXAM`), the `NexusDB` namespace was
  drained, and the `activitylog.table_name` config key shifted. A fresh
  `migrate` on an empty DB is therefore not proof that a *real*
  production database upgrades cleanly; edited-in-place historical
  migrations had already produced schema drift (`activity_log` missing
  `attribute_changes`, vestigial `batch_uuid`).
- **Decision:** Commit a per-release schema snapshot
  (`database/schema/v2.0.1.mysql.sql`, mysqldump including `migrations`
  rows) as the single correct "previous release" state. The push-only
  `migrations` CI job loads the snapshot, applies a production-like
  fixture (`scripts/ci/migration-upgrade-fixture.sql` — sentinel rows
  exercising enum transforms plus bulk users/peers/iplog), runs
  `migrate --force` with timing, then `scripts/ci/verify-migration-upgrade.sh`
  asserts all migrations Ran, sentinel transforms landed, and the
  upgraded schema matches a fresh install order-insensitively
  (columns/indexes/FK/table set). Migrations are immutable once
  released; `PREVIOUS_RELEASE` moves with each tag.
- **Consequences:** The real upgrade path (snapshot → migrate → parity)
  is proven every merge-push, and it already caught two live bugs
  (activity_log drift, NULL-update ordering in
  `normalize_column_types_for_foreign_keys`). Cost: one snapshot file
  per release and a fixture to maintain; historical migrations must
  never be edited — parity fixes go in new idempotent migrations.

### ADR 0011: Health endpoint model — live / ready / diag (Accepted, W6-03)

- **Context:** A single health endpoint cannot serve both load-balancer
  liveness (must be cheap and never auth-gated) and deploy readiness
  (must verify DB/Redis/MeiliSearch/Horizon/scheduler) — and operators
  need diagnostics without exposing internals to the internet.
- **Decision:** Three endpoints in `HealthController`: `/health/live`
  (always 200 if PHP responds — liveness only), `/health/ready`
  (dependency pings; DB/Redis failures → 503, MeiliSearch/Horizon/
  scheduler degradations → warnings, no exception messages in the
  response), `/health/diag` (authenticated via `auth.nexus:nexus-web`
  + sysop class: php/laravel/env, ping latencies, heartbeat age,
  horizon masters, disk/memory). `NexusUrlRewriter` was extended with
  `LARAVEL_PATH_PREFIXES` so `/health/*` and `/metrics` are not
  collapsed into the legacy first-segment rewrite.
- **Consequences:** Deploy scripts gate on `/health/ready`; staff get
  real diagnostics without a public info leak. Cost: three endpoints to
  keep honest — a probe that lies (200 while DB is down) is worse than
  none, so dependency pings must stay cheap and truthful.

### ADR 0012: Graceful deployment signal model (Accepted, W8-04)

- **Context:** Docker's default stop is SIGTERM + 10 s then SIGKILL.
  Horizon's longest timeout is 600 s (`maintenance` supervisor), so the
  default truncated jobs; worse, the php:fpm base image carries
  `STOPSIGNAL SIGQUIT`, which Horizon does not handle — the container
  idled out the grace window and was SIGKILLed anyway. The entrypoint
  shell wrappers (`while: artisan` under `sh` as PID 1) also swallowed
  signals because a PID-1 shell does not forward them.
- **Decision:** Explicit `stop_signal`/`stop_grace_period` per service:
  queue `SIGTERM` + 125 s, scheduler `SIGTERM` + 70 s (both override the
  inherited SIGQUIT so Horizon/`schedule:work` actually drain), php
  `SIGQUIT` + 60 s (FPM graceful), openresty `SIGQUIT` + 30 s.
  Entrypoints `exec` artisan so it is PID 1 and receives the signal.
  `scripts/deploy.sh` encodes the order: drain queue + scheduler →
  `assets-init` → recreate php → `migrate --force` → recreate
  openresty → `/health/ready` must return 200 → restart workers.
  `scripts/ci/verify-graceful-deploy.sh` (push-only `deploy-graceful`
  job) proves drain end-to-end with a signal-resilient probe job.
- **Consequences:** In-flight jobs up to ~2 min survive deploys; the
  readiness gate prevents serving traffic on a half-migrated stack.
  Cost: the single-PHP topology still has a brief 502 window during
  php recreate (documented in `release-notes.md`); zero-downtime needs
  ≥2 php containers behind the LB — future work.

### ADR 0013: Keep URL rewriting in NexusRequestMiddleware (Deferred, W2-11)

- **Context:** W2-11 proposed moving the legacy `/foo.php` rewrite logic
  out of `NexusRequestMiddleware` into `RouteServiceProvider` or
  OpenResty config, leaving the middleware to only boot the legacy
  context.
- **Decision:** Deferred. The middleware is the one place where
  rewriting and legacy-context bootstrap are tested together
  (`LegacySmokeTest`, `LegacyHeaderIsolationTest`); splitting them moves
  half the contract into untestable web-server config. The measured cost
  is ~0.1 ms regex per request — not a hot-path concern next to
  announce. Revisit only if long-running mode or a dedicated
  edge tier makes the middleware the bottleneck.
- **Consequences:** `NexusRequestMiddleware` stays the single source of
  truth for URL rewriting; `LARAVEL_PATH_PREFIXES` (ADR 0011) is the
  extension point for new Laravel-only prefixes. Risk accepted: a
  ~200-line middleware with edge cases remains, but its behaviour is
  pinned by tests.

### ADR 0014: Variant A — modernize key pages, freeze the rest (Accepted, step 2.1)

- **Context:** The old W7 plan preserved legacy HTML byte-for-byte:
  ~157 exact-markup assertions in ~28 test files pin even documented
  rendering quirks (`Frame.php` trailing-space bugs), so the markup can
  never actually change — while PRs kept paying to *move* that HTML
  between layers. The project carried both costs and got neither
  benefit.
- **Decision:** Split the page surface in two.
  - **Pages A (modernize for real):** `index`, `torrents`, `details`,
    `forums`, `usercp`, `login`, `signup` — the ~10 pages that carry
    ~90% of traffic. They migrate to `layouts/modern` (semantic HTML5
    chrome: `role=banner/main/contentinfo`, skip link, `aria-current`)
    + `public/css/modern.css`. Page bodies stop using `Frame::`,
    `TorrentTable::` and `SearchBox::`; exact-HTML assertions for these
    pages are replaced by structural ones (`assertSee`, `data-*`
    markers, landmark roles). Intentional visual differences from the
    legacy layout are accepted — that is the goal, not a regression.
    `login`/`signup` already render through the standalone modern
    `layouts/auth` shell and stay there.
  - **Pages B (freeze):** all remaining legacy pages (`staff*`,
    `mod*`, `faq*`, reports, logs, ~110 total) keep the legacy chrome
    via `PageLayout`/`Frame::`; their markup is only touched when a
    functional change requires it. Their ratchet baselines are not
    lowered further — no PRs spent on moving their HTML between
    layers. Long-term, some close via redirects to Filament (the
    proven path — 29 of 152 legacy routes already do this).
- **Consequences:** `SiteChromeViewModel` + `SiteChromeComposer`
  supply chrome data without `app()` service location; trusted markup
  is wrapped in `SafeHtml` on the PHP side so the
  `fromTrustedHtml` baseline stays flat. `index` is the first migrated
  page (`resources/views/index/index.blade.php`); `torrents`,
  `details`, `forums`, `usercp` follow as separate PRs, each lowering
  the relevant `LegacyViewSurfaceTest` baselines. Cost: two chrome
  systems coexist until Pages A are done, and a11y/E2E playbooks need
  updated expectations for the modern markup.

### ADR 0015: ALGO_MD5 retirement schedule (Accepted, step 3.2)

- **Context:** `PasswordHasher::ALGO_MD5` (`md5(secret+password+secret)`)
  is still a live verification branch in `WebAuthService::validatePassword`
  for very old accounts (`passhash_algo='md5'` AND empty `auth_key`).
  Successful md5 logins already upgrade to argon2id and flag
  `must_change_password`; `users:legacy-hash-report` measures the
  remaining population and `users:force-reset-legacy` flags stragglers.
- **Decision:** Retire by schedule, not by guess — production numbers
  decide the cut. Deadline **2027-04-17**:
  1. Ops runs `php artisan users:legacy-hash-report` on production and
     records the md5 count in `release-notes.md`.
  2. If md5 users are ≤1% of total **or** none logged in for 6+ months:
     `php artisan users:force-reset-legacy --apply` (flagged users must
     set a new password via `RequirePasswordChange`), then the md5
     branch in `WebAuthService`/`PasswordHasher::verifyMd5` is removed
     in the following release.
  3. If the share is larger, the deadline may only move again through a
     recorded amendment backed by fresh measurements — the branch is
     not kept indefinitely.
  After removal, md5-only accounts authenticate exclusively through the
  password-reset flow. Semgrep `md5-for-security` floor drops to 13.
- **Amendment (2026-11-29):** the original deadline **2026-10-17**
  passed without the production measurement being taken. The maintainer
  extended the deadline by six months to **2027-04-17**, superseding the
  one-time 30-day extension clause. The measurement step is unchanged
  and not gated on the deadline: `users:legacy-hash-report` should still
  be run on production and recorded in `release-notes.md` as early as
  practical — a near-zero count allows immediate retirement well ahead
  of the deadline.
- **Consequences:** md5 verification can never be re-enabled silently —
  removing the branch is a one-way door guarded by the dated deadline.
  Local/dev databases are fixture-seeded (≈98% md5) and are not a
  decision source; only the production report counts.

### ADR 0016: Playwright browser smoke suite (Accepted, stage 1.4)

- **Context:** The Stage-0 escaping bugs (`&lt;script` shown to users,
  double-encoded entities) and CSP/a11y/mobile regressions are invisible
  to PHPUnit: no test rendered a real page. `a11y.yml` ran the axe CLI
  on seven unauthenticated pages only. There is deliberately no Node
  build step, so browser tooling must stay test-only.
- **Decision:** `tests/browser/` — Playwright + axe-core, pinned in
  `package-lock.json`, running against the seeded docker stack in the
  blocking `browser-smoke` CI job. One real login in `globalSetup`
  persists `c_secure_pass` via `storageState` (`/login` is throttled
  10 req/min — per-test logins would 429). Specs: `login` (real form
  submit + wrong-password), `signup` (form → confirm.php auto-login →
  logout → re-login), `pages` (10 authenticated routes + forum
  navigation: status <400, no `pageerror`, no failed resources, no
  escaped-markup in `innerText`), `csp` (per-page violation-directive
  baseline — new directive types fail), `a11y` (axe rule-id baseline per
  page in `a11y-baseline.json`, public + authenticated), `mobile`
  (390×844, no horizontal scroll on modern-layout pages). Node is used
  for tests only — no Node/Vite build step is reintroduced.
- **Consequences:** `a11y.yml` is removed — `a11y.spec` covers its seven
  public pages plus authenticated ones. Baselines are ratchets: they may
  only shrink (same rule as `LegacyViewSurfaceTest`). Test env needs
  `security.maxip` raised and `basic.baseUrl` matching the test origin —
  `confirm.php` redirects to baseUrl and Chromium applies `form-action`
  to post-submit redirects, so a mismatched baseUrl silently blocks
  signup confirmation in Chrome-family browsers.

### ADR 0017: LegacyRuntime replaces entry-point constants (Accepted, stage 1.2)

- **Context:** `IN_NEXUS` / `IN_TRACKER` are process-global PHP constants
  defined in `public/index.php` (web entry) and `bootstrap/app.php` /
  `config/nexus_constants.php` (console/test defaults). A long-lived
  worker defines them once at boot: `IN_NEXUS` can never be true for a
  web request and `IN_TRACKER` can never differ between announce and
  page requests — request-scoped semantics a constant cannot express.
  ~15 call sites branched on `defined(...) && CONST`, and tests could
  only flip the flag by defining the constant once per process (hence
  `@runInSeparateProcess` suites and the `NEXUS_LEGACY_CONTEXT` bootstrap
  define).
- **Decision:** `App\Support\LegacyRuntime` — a small mutable object
  holding `isLegacy()` / `isTracker()`. `bootstrap/app.php` binds the
  entry-seeded `instance()` before providers register (seeding from the
  deprecated constants is the last allowed read; `AppServiceProvider`
  only registers a `bound()`-guarded fallback). Per request,
  `NexusRequestMiddleware` calls `markLegacy()` and `markTracker()`
  (announce/scrape URI match, same regex as `public/index.php`);
  `TrackerThrottle` marks tracker again on its route group.
  `ResetNexus::handle()` calls `reset()` on queue-worker events,
  restoring entry defaults between worker requests. All `app/` reads
  migrated to the runtime (`grep IN_NEXUS app/` → 0); repositories take
  it via constructor injection per the `AppCallByNamespaceRatchetTest`
  baseline. `NEXUS_LEGACY_CONTEXT=1` → `TestCase::setUp()` calls
  `bootEntry(true)` — entry defaults so `reset()` keeps the flag when a
  test fires `JobProcessing` events (a factory-created user
  dispatches the outbox job). The Integration files that carried dead
  `define('IN_NEXUS', true)` calls — never executed on CI because
  `bootstrap/app.php` defines the constant on the first `createApplication`
  — simply dropped them; they test the non-legacy paths. Only suites
  written for the legacy branch opt in (`TimeLegacyFormatTest`).
- **Consequences:** Request-scoped legacy/tracker state is
  worker-safe; tests no longer need process isolation for the flag
  (`TIMENOW` still forces `TimeLegacyFormatTest` into separate
  processes). `markLegacy()` in global middleware gives FPM semantics
  (`IN_NEXUS=true` for every web request). The constants
  remain as deprecated aliases in the three entry/compat files for one
  release — they will be removed together with `dynamicConstantNames`
  in `phpstan.neon` once downstream reads are confirmed gone.

### ADR 0018: Unified modern chrome for legacy pages (Accepted, stage 2.1)

- **Context:** Variant A (ADR 0014) gave migrated pages a semantic HTML5
  shell (`layouts.modern`), but the ~73 views on `layouts.legacy*` still
  rendered the XHTML-era header: `<base href>`, `xmlns`, `http-equiv`,
  `<font>` tags and a table-built menu — plus a parallel implementation
  in `PageLayout::renderHeader()` that duplicated user-bar, search,
  staff-icon, alert and footer logic as HTML strings passed to the
  legacy header view (removed with this change). The modern shell also
  lacked the functional blocks legacy users rely on (global search with
  area select, staff icons, attendance/medal/task/management links, H&R
  status, connectable/slots, message alerts, offline banner, donation,
  footer page stats).
- **Decision:** One set of chrome partials —
  `resources/views/layouts/partials/head-assets.blade.php`,
  `resources/views/layouts/partials/header.blade.php`,
  `resources/views/layouts/partials/footer.blade.php` — shared by
  `layouts.modern` (a thin
  `@include`/`@yield` wrapper) and by `PageLayout::headerHtml()` /
  `footerHtml()`, which stays the compatibility adapter for
  `stdhead()`/`stdfoot()` callers and `layouts.legacy*` views.
  `SiteChromeViewModel::load()` gathers every chrome field as data
  (`variant` = `modern`|`legacy`; `skipUserData` for the cheap footer
  re-load that keeps page stats accurate), including the formerly
  HTML-built blocks — `alerts` render as `.nxm-alert-*` divs instead of
  `Html::messageAlert` tables, the search area select is a labelled
  `<select>`, staff icons/H&R/slots/attendance are plain fields.
  `SiteChromeComposer` covers `layouts.modern` and all three partials
  but skips injection when `chrome` is already in view data (no double
  load when `PageLayout` passes its legacy-variant model). The XHTML
  doctype, `xmlns`, `<base href>`, `http-equiv` meta and `<font>` tags
  are gone from the chrome; `public/css/modern.css` loads on every page;
  `<main id="main-content">` wraps the body and `Frame::mainOpen()`
  keeps the legacy table frame inside it until stage 3. The legacy
  variant keeps its theme stylesheets (font/forumsprites/theme/DomTT/
  nexus) and head-loaded scripts (legacy bodies may reference them
  during parse); the modern variant keeps deferred footer scripts.
  `LegacyFontTagTest` ratchets remaining `<font` files in `app/` and
  `resources/views/`.
- **Consequences:** `/index.php`, `/topten.php`, `/staffpanel.php`,
  `/upload.php` render the same header. Legacy page bodies are
  unchanged inside the new shell (theme.css still styles them).
  `a11y.spec` stays green — the alert banner and labelled select fix
  would have been new `color-contrast`/`select-name` violations.
  Alert markup emitted inside page bodies goes through `ChromeAlerts`
  (the `Html::messageAlert`/`MsgAlert::render` path was removed as dead
  code — PR #1313). Page-HTML caches (`topten`, `faq`, `rules`) may serve the old
  chrome until their TTL expires. The static `PageLayout::$context`
  stays per-request state set by `headerHtml()`/`Html::stdhead()`.

### ADR 0019: Design tokens, dark theme, retirement of five legacy themes (Accepted, stage 2.2)

- **Context:** The site shipped five full clone themes under
  `public/styles/` (BlueGene, BlasphemyOrange, BambooGreen,
  DarkPassion, Classic) selected by `users.stylesheet`, plus three
  global font-size stylesheets (smallfont/mediumfont/largefont.css)
  selected by `users.fontsize`. Each theme re-skinned the same legacy
  class set (`.colhead`, `.rowhead`, `.embedded`, `.main`, `.text`,
  `.striking`, `.new`, …) with hardcoded colours, so the chrome and
  every legacy body diverged visually, dark mode did not exist, and
  contrast was unverifiable.
- **Decision:** `public/css/modern.css` now owns a semantic token
  layer — `--nxm-bg`, `--nxm-surface`, `--nxm-surface-alt`,
  `--nxm-text`, `--nxm-text-dim`, `--nxm-accent`, `--nxm-accent-hover`,
  `--nxm-on-accent`, `--nxm-success`, `--nxm-danger`, `--nxm-warning`,
  plus spacing/radius/shadow tokens — with a light default on `:root`,
  a dark override under `@media (prefers-color-scheme: dark)` for
  `html:not([data-theme])`/`html[data-theme="auto"]`, and the same
  override for explicit `html[data-theme="dark"]`. Font size moved to
  `html[data-fontsize="small|medium|large"]` + `--nxm-font-size`; the
  three global font stylesheets are deleted. The legacy content
  classes are re-skinned in `modern.css` via the tokens, so legacy
  bodies follow the scheme before their stage-3 Blade migration.
  `users.theme` (`auto`|`light`|`dark`, default `auto`, dual-written
  to `user_preferences` by `UserPartitionObserver`) replaces the
  stylesheet picker: the usercp tracker form renders a theme select,
  `TrackerSettingsDto`/`UpdateTrackerSettingsRequest` validate it, and
  the migration deletes the four removed theme rows, repoints
  `main.defstylesheet` at Classic and defaults every account to
  `auto`. A `.nxm-theme-toggle` button in the userbar (and in the
  anonymous nav) cycles auto → light → dark without reload via the
  theme-toggle section of `public/js/site.js` (vanilla JS, no new
  dependencies):
  `localStorage["nxm-theme"]` stores the choice for anonymous pages,
  and authenticated clicks POST to `/web/usercp/theme` (a
  `LARAVEL_ONLY_PREFIXES` path so `NexusUrlRewriter` does not
  collapse it into `/usercp`). `PageLayoutContext::userTheme()` and
  `userFontSize()` feed `data-theme`/`data-fontsize` on `<html>` in
  `resources/views/layouts/partials/head-assets.blade.php`.
- **Consequences:** One light/dark pair replaces five themes; the
  Classic row stays in `stylesheets` while its remaining legacy rules
  were merged into `public/css/modern.css` (Classic ships no separate
  pack stylesheet).
  `stylesheets` is now a single-row fallback table —
  `UsercpLookupRepository::getStylesheetOptions()` and
  `Style::fontCssUri*()` were removed with their only callers. Axe
  `color-contrast` is verified clean in both schemes by
  `tests/browser/specs/theme.spec.ts`. The `stylesheet` user column is
  vestigial (always resolves to Classic) and is removed in stage 3.

### ADR 0020: Auth pages on the shared chrome (Accepted, stage 2.3)

- **Context:** `layouts/auth` (login/signup/recover/confirm_resend) was
  a standalone shell: its own XHTML doctype, a nonce'd inline `<style>`
  block duplicating `.nx-fgrid`/form rules, hardcoded light colours, no
  site header/footer, and field `style="…"` attributes that the
  nonce-strict `style-src` CSP silently blocked.
- **Decision:** `layouts/auth` is now a thin wrapper over the ADR 0018
  partials (`head-assets`/`header`/`footer`) with the content in a
  `.nx-auth` card. `SiteChromeComposer` is registered on `layouts.auth`
  and selects `variant = 'auth'` by view name, so the view model is
  built once and inherited by the partials. The variant keeps
  `sprites.css`/`nexus.css`/`modern.css` but ships a minimal script set
  (`csrf.js`, `auth.js`, `medium-zoom`, `theme-toggle`) — layer.js and
  `window.nexusLayerOptions` are skipped (auth-form.js uses plain
  `alert()`; `LegacySmokeTest` pins this). Forms use the
  `x-form-field`/`x-button` components; their `.nx-field`/`.nx-btn`
  rules are tokenised in `modern.css` (nexus.css keeps the light-only
  originals for hosts without it). The captcha `'grid'` row template
  (`nx-fhead`/`nx-fcell` pairs) is re-skinned into stacked fields via
  `.nx-auth` CSS, and all captcha/passkey/signup inline `style=`
  attributes were replaced by classes or HTML attributes.
- **Consequences:** Auth pages get the site header (logo, login/signup
  links, theme toggle), footer, `data-theme`/`data-fontsize`, dark
  scheme support and the shared CSP/a11y surface for free; no inline
  styles or styles remain on these pages. The four auth views keep
  their form-field names/classes so `auth-form.js`, `passkey.js` and
  the browser specs are unchanged in behaviour.

### ADR 0021: Forum index view model + components (Accepted, stage 3.1)

- **Context:** `ForumIndexService::buildForumsIndex()` rendered the
  forums index into `ob_start()`/`echo` (`<table border="1">` layout,
  nested embedded tables, `<font>` tags, an inline `style=`
  that CSP already blocked) and returned `array{html: SafeHtml}` — the
  `resources/views/forum/sections/forums.blade.php` section was just
  `{{ $forums['html'] }}`. Same pattern across the other forum
  sections (viewforum/viewunread/search/viewtopic/compose).
- **Decision:** Forum pages get typed view models under
  `App\ViewModels\Forum\`: `ForumIndexViewModel` (site name, manage
  flag, sections, stats), `OverforumGroup`, `ForumRow`, `LastPostRef`
  and `ForumStatsViewModel` — data only, no markup. Rendering moves to
  `resources/views/components/forum/{index-table,forum-row,last-post,stats}.blade.php`
  and the section template. The service keeps the caching behaviour
  (overforums/forums lists, last-topic and today-count cache keys,
  `updateUserForumAccess` side effect) and returns
  `ForumIndexViewModel`; `ForumPageViewModel::$forums` is typed
  accordingly. The only `SafeHtml` fields are `LastPostRef::$poster`
  and `ForumRow::$moderators` — both are `UserDisplay::username()`
  output (icons, medals, class colours), the same justification as the
  post body in the plan. Topic highlight colours move from
  `<font color>` to `.nx-hl-1`…`.nx-hl-40` classes generated from
  `Palette::HIGHLIGHT_PALETTE`, with `color-mix` lifts under the dark
  scheme. Lang strings that embed `&nbsp;` were switched to literal
  NBSP characters so `{{ }}` escaping stays correct (raw NBSP renders
  identically through the remaining PHP `echo` sites). `getTopicImage`,
  `highlightTopic`, `highlightColorOptions`, `getForumRow`,
  `getLastReadPostId` stay public until the listing/topic/compose PRs
  migrate their callers; `forumStats()` is now `loadStats()` returning
  the stats VM.
- **Consequences:** The index loses its echo/`ob_start`/table-literal
  weight: ratchet baselines `echo` 199→189, `ob_start` 33→31,
  `<table` literals 44→43, HTML literal lines 1194→1179. Integration
  tests assert VM data, not markup; rendering is covered by the
  browser suite (forums index + forum navigation specs) and one
  component render assertion. `HtmlInPhpRatchetTest` must not go back
  up when the remaining forum services migrate — the same pattern
  applies.

### ADR 0022: Forum listing sections view models (Accepted, stage 3.1b)

- **Context:** `ForumListingService` rendered viewforum / viewunread /
  search into `ob_start()`/`echo` (~45 echo, 3 `ob_start`) — nested
  embedded tables, `<font>` markup, inline `style=`, and a raw PHP/HTML
  block for the search form — returning `array{html: SafeHtml}`; the
  section templates were `{{ $viewforum['html'] }}` pass-throughs.
- **Decision:** The three sections return typed view models under
  `App\ViewModels\Forum\`: `TopicListViewModel` + `TopicRow`
  (viewforum), `UnreadTopicsViewModel` + `UnreadTopicRow` (viewunread),
  `ForumSearchViewModel` + `SearchResultRow` (search). Rendering moves
  to `components/forum/{topic-table,topic-row,unread-table,search-box,pager}.blade.php`.
  All permissions, sort modes, fast-search, caching
  (`topic_N_post_count`), multipage quick links, tooltip content and
  the catch-up/show-more forms are preserved. `x-forum.pager` renders
  the semantic `nx-pagination` markup but keeps the **0-based**
  `page=` query semantics — unlike `x-pagination` (1-based) — so
  existing bookmarks and `viewtopic` paging stay consistent; the
  display window comes from `Pagination::window()` via the VM.
  Trusted HTML is limited to `UserDisplay::username()` names,
  `Format::highlight()` needles and `formatComment()` tooltip
  previews — documented SafeHtml fields on the row DTOs. Search
  keywords are stored raw on the VM (the service escapes once for the
  repo call, matching legacy behaviour; the legacy pager's
  progressively double-escaped `keywords=` URL was not replicated).
- **Consequences:** Ratchet baselines drop again: `echo` 189→144,
  `ob_start` 31→28, `<table` literals 43→38, HTML literal lines
  1179→1135, `<font>` app files 33→32. Integration tests assert VM
  data (`ForumListingServiceTest`); `ForumHttpTest` gained three
  section render tests asserting `nx-forum-table`/`data-nx="data"`
  markers; browser navigation coverage stays in `pages.spec.ts`.
  `viewtopic` + `compose` remain on the old echo pattern until 3.1c/d.

## Testing

- **Unit tests:** `tests/Unit/` — pure unit only, no DB/Redis/MeiliSearch (enforced by `UnitSuiteIsolationTest` and the `unit-tests-fast` CI job, which runs the suite with no service containers)
- **Integration tests:** `tests/Integration/` — services/repositories on a live test DB and Redis
- **Feature tests:** `tests/Feature/` — CriticalPathTest, LegacySmokeTest, SecurityHeadersTest
- **E2E:** Docker stack + curl smoke tests (see skills in `.agents/skills/`)
- **Browser tests:** `tests/browser/` — Playwright smoke suite (login/signup,
  authenticated pages, CSP/a11y/mobile ratchets, ADR 0016); run
  `npx playwright test` there against the docker stack
- **Login for E2E:** CSRF token from `/login` → POST `/login` with
  `_token`, `username`, `password` (the login form posts plain password;
  challenge-response is only the usercp security-confirm flow)
- **Captcha:** disable with `UPDATE settings SET value='no' WHERE name='security.iv'` + flush Redis settings cache

### Database isolation (T-05)

Tests must never run against the dev/production database. Three isolated
databases are used:

| Database | Suite | CI job |
|---|---|---|
| `nexusphp_unit_testing` | Unit + Integration | `unit-tests`, `coverage` |
| `nexusphp_feature_testing` | Feature (no OpenResty) | `coverage` |
| `nexusphp_e2e_testing` | Feature + OpenResty (CriticalPathTest) | `smoke-test`, `browser-smoke`, `perf-budget` |

`DestructiveEnvironmentGuard` (`app/Support/DestructiveEnvironmentGuard.php`)
is invoked from `Tests\TestCase::setUp()` and from a `CommandStarting` listener
in `AppServiceProvider` (for `migrate:fresh`/`migrate:refresh`/`migrate:reset`/
`db:wipe`). When `APP_ENV=testing`, it refuses to run if the database name does
not contain `test`, `testing` or `e2e`, or if the Redis prefix does not contain
`test`. This prevents accidental data loss from misconfigured `DB_DATABASE`.

`phpunit.xml` sets `DB_DATABASE=nexusphp_testing` as the default; CI overrides
it per-suite. The E2E stack (smoke-test, a11y, perf-budget) sets
`DB_DATABASE=nexusphp_e2e_testing` in `.env` so the Docker containers
(PHP-FPM, OpenResty) use the same isolated database as the test suite.
`CriticalPathTest` reads `E2E_DB_DATABASE` (default `nexusphp_e2e_testing`) to
match the connection used by HTTP requests through OpenResty.

## Modernisation status

- **Sprints T-01 — T-24:** build/test/CI and observability hardening.
- **Sprints 0–55:** core-to-Laravel migration, test seeding and DI cleanup.
- **Waves W0–W4:** architecture ratchets, HTTP contract tests, DI reduction,
  domain decomposition (torrent, user, forum, messages, bonus/exam/cleanup).
  PRs #648–#670.
- **W5 — SQL & performance:** done. Raw-SQL registry + `RawQueriesRegistryTest`,
  `tests/Performance` EXPLAIN/budget suite, blocking k6 tracker load gate
  (`.github/workflows/perf-budget.yml`), `RedisGuard` fail-open circuit
  breaker (ADR 0007).
- **W6 — Observability:** done. `MetricsController` decomposed into
  collector registry (ADR 0008), semantic metric families fixed,
  `/health/live`+`/health/ready`+`/health/diag` (ADR 0011), `/metrics`
  Bearer-token fail-closed in production (`METRICS_TOKEN`).
- **W8 — Production readiness:** done. Exact prod Compose smoke,
  schema-snapshot migration-upgrade gate (ADR 0010), backup/restore
  drill, graceful deployment (ADR 0012), GHCR publish + cosign keyless
  signing + pin ratchet (ADR 0009). PRs #721–#730.

### Next work (W7, W9)

1. **W7 — Legacy UI & a11y (closing):** the page migration is complete —
   every page renders on the shared `x-page` shell (batches A–D, forum,
   auth, staff/admin and the remaining legacy shells), the legacy chrome
   variant and the vendored layui/DataTables assets were removed in
   Phase 10. The `LegacyViewSurfaceTest` baselines are all at zero;
   `HtmlInPhpRatchetTest` is at the floor (`ob_start` 1 — the captcha
   image driver — plus 4 residual HTML-literal lines).
   `Support\Form` no longer exists. Remaining before the wave closes:
   axe critical/serious as a blocking gate in the Playwright CI suite,
   plus continued a11y polish.
2. **W9 — Documentation & runbooks (background):** `DocsConsistencyTest`
   keeps AGENTS.md/README.md honest; ADRs for new decisions recorded
   here (0006–0034); `RUNBOOKS.md` covers 10 operational scenarios.
3. **Release hygiene:** the md5 retirement schedule (ADR 0015) now runs
   to the amended 2027-04-17 deadline — the production
   `users:legacy-hash-report` measurement is still pending and should be
   taken early. The v2.4.0 post-release fixture regeneration is done:
   `database/schema/v2.4.0.mysql.sql` matches the tag exactly (all 244
   migrations) and `PREVIOUS_RELEASE` in `.github/workflows/ci.yml`
   points at it, so the upgrade-parity CI job tests the real
   v2.4.0 → HEAD path again.

## PHP version

- **CI:** PHP 8.4 + 8.5 matrix × MySQL 8.0/9.0 (shivammathur/setup-php)
- **Docker:** PHP 8.5-fpm-alpine (`.docker/php/Dockerfile`)
- **composer.json:** `>=8.4 <8.6` — allows both 8.4 and 8.5
- **PHP 8.5 compatibility:** verified — no deprecated features used
  (no backtick operator, no non-canonical casts, no semicolon-terminated
  case statements, no ReflectionMethod::setAccessible()). All PHPUnit suites
  pass on PHP 8.5.9 in Docker and CI.

Key remaining work: expand unit-test coverage for controllers (many blocked
by final repository classes or static methods — see W2-01/W2-02).

### ADR 0023: viewtopic on view models + post components (Accepted, stage 3.1c)

- **Context:** `ForumTopicViewService::buildViewTopic()` rendered the
  whole topic page through `ob_start()`/`echo` — ~56 echo lines:
  breadcrumb, two pagers, per-post tables (avatar/class/stats + body +
  contact/toolbox rows), the moderator toolbox (sticky/lock/delete/
  move/highlight forms), quick reply and the key-shortcut script.
- **Decision:** The service now returns `ViewTopicViewModel` +
  `PostViewModel` list (`App\ViewModels\Forum\`). Rendering moves to
  `resources/views/components/forum/viewtopic.blade.php` (breadcrumb,
  postbar, frame, mod toolbox, quick reply, denied notice) and
  `resources/views/components/forum/post.blade.php`
  (per-post card: meta head, user grid cell, body,
  signature, edited note, contact + toolbox foot). Post times render
  via `<x-time>` from raw timestamps — same rule as ADR 0021/0022.
  The pager reuses `x-forum.pager` (`Pagination::window`, 0-based
  `page=` kept). `Frame::open()/close()` and
  `highlightColorOptions()` stay behind SafeHtml fields, as do
  `UserDisplay::username()`, `formatComment()`, `Ratio::forUserId()`
  and `quickReply`/`keyShortcutScript`. The mark-last-read side effect
  stays in the service loop; the section template only emits
  `<span id="last">`. Two markup-bearing notice strings
  (`text_topic_locked_new_denied`, `text_unpermitted_posting_here`)
  are wrapped `SafeHtml::fromUntrustedHtml` on the VM per
  `LegacyLangMarkupTest`.
- **Consequences:** Ratchets drop: `echo` 144→88, `ob_start` 28→27,
  `<table` literals 38→35, HTML literal lines 1135→1068. Legacy
  visual quirks kept: `public/pic/trans.gif` sprite classes (`f_reply`,
  `f_pm`, …), `#pidN`/`#top`/`#last` anchors, `page=p<postid>`
  deep-link resolution, author-filter toggle, protected-post body
  swap. `ForumTopicViewServiceTest` asserts VM shape; the per-post
  toolbox flags (`canQuote/canDelete/canEdit`) are computed in the
  service so the view carries no permission logic.

### ADR 0024: forum compose on a view model + `x-forum.compose` (Accepted, stage 3.1d)

- **Context:** `ForumComposeService::buildComposeFrame()` emitted the
  compose form through `ob_start()`/`echo` — `<form id="compose">`,
  hidden `postid`/`id`/`type` inputs, then `Frame::composeBegin()`
  (composeOpen + `BbcodeEditor::html`) and `Frame::composeEnd()` which
  add the layout `<table class="main">` rows and submit/preview row.
- **Decision:** The service returns `?ForumComposeViewModel`
  (`App\ViewModels\Forum\`) — `null` for unknown types / missing edit
  targets (previously an empty `['title' => '', 'body' => '']`). The
  `x-forum.compose` component renders the form: `x-frame` provides the
  bordered frame (same `Frame::open(caption, true, 10, '100%', 'left')`
  params), `nx-fgrid`/`nx-fhead`/`nx-fcell`/`nx-ffull` replace the
  layout table rows, and `x-bbcode-editor` renders the editor. All
  legacy JS hooks are preserved verbatim: `#compose`/`name="compose"`,
  hidden `postid` (quote only), `id`, `type` inputs,
  `#previewouter`/`#editorouter`, `#qr`, `#previewbutton`/
  `#unpreviewbutton` with `data-preview-toggle`. The frame caption
  derives from `hiddenType` via `frameCaption()` — quote posts become
  `type=reply` with `postid` + topic `id`, as before.
- **Consequences:** Ratchets drop: `echo` 88→85, `ob_start` 27→26,
  HTML literal lines 1068→1063 (table literals unchanged at 35 — the
  `Frame` compose chrome stays for sendmessage/comments/news/
  contactstaff callers). Behaviour fix: `body`/`subject` are now raw
  strings escaped once by `{{ }}` — the old path ran
  `htmlspecialchars()` before `BbcodeEditor::html()`, whose template
  escapes again, so edit/quote of posts containing `& < > "` showed
  entity garbage (`&amp;amp;`) in the textarea; covered by
  `ForumHttpTest::test_editpost_section_prefills_body_and_subject`.
  The unused `CurrentUser` dependency was dropped from the service.
### ADR 0025: usercp settings sections on view models + `x-settings-*` (Accepted, stage 3.2a)

- **Context:** `UsercpPageService` built the personal/tracker/forum/
  security sections as `rowsHtml` strings through `Html::frow()`/
  `frowSmall()` with inline `<input>`/`<select>`/`<option>` markup,
  and captured `UserPasskeyRepository::renderList()` via `ob_start()`
  — a repository that `printf()`ed a table and an inline script and
  appended `public/js/passkey.js` as a side effect.
- **Decision:** Each section builder returns a typed view model
  (`App\ViewModels\Usercp\UsercpPersonalSection`, `UsercpTrackerSection`,
  `UsercpForumSection`, `UsercpSecuritySection` with `TwoStepState` and
  `PasskeyItem`); `UsercpPageViewModel` exposes them as typed nullable
  properties. The section Blade views compose `x-settings-row`/
  `row-small`/`text`/`yesno`/`select`/`radios`/`checkboxes`/`save` in
  `layout="grid"` mode (nx-fgrid cells, no layout tables); composite
  rows use the components' default slot. Passkey rendering moved to
  `resources/views/components/usercp/sections/passkeys.blade.php` fed by `getList()`/`getAaguids()`
  data — `renderList()` was deleted and `renderLogin()` kept for the
  home login box. `x-settings-text` gained an optional `size` prop.
  Markup-bearing legacy lang values (`&nbsp;`, `<br />`, `<a>`) are
  wrapped in `SafeHtml::fromUntrustedHtml()` — sanitised, not raw —
  including inside `:label` props, which `LegacyLangMarkupTest` does
  not scan (it only inspects `{{ }}` blocks).
- **Consequences:** `ob_start` in the service is gone (baseline
  26→25), `<table` literals 35→34, HTML literal lines 1063→1003. The
  passkey table is a semantic `data-nx="data"` table and both inline
  scripts carry the CSP nonce. The home section still carries legacy
  HTML fields (`avatarHtml`, `passkeyLoginForm`, `invitesHtml`,
  `karmaHtml`, `commentsHtml`, `tokens.tableHtml`, `forumPostsHtml`,
  `readTopics`) — migrated to `x-data-table`/`x-time` in stage 3.2b.

### ADR 0026: usercp home section on a view model (Accepted, stage 3.2b)

- **Context:** The usercp home dashboard still carried generated HTML:
  `avatarHtml`, `passkeyLoginForm`, `invitesHtml`, `karmaHtml`,
  `commentsHtml`, `forumPostsHtml`, `joinDate`/`lastPostAdded` wrapped
  in `SafeHtml::fromTrustedHtml(Time::format(...))`, and a token table +
  create form + wiring JS built by sprintf/heredoc inside
  `buildTokenSection()`.
- **Decision:** `buildHome()` returns `UsercpHomeSection` with plain
  fields and small sub-VMs (`PasskeyLoginForm`, `UsercpPostStats`,
  `UsercpTokenSection`, `ReadTopicItem`). `home.blade.php` renders
  `x-settings-row*` rows, `<x-time>` for join date and topic timestamps,
  `x-data-table` for tokens and read topics, and a `<template
  id="token-form-template">` for the token create form — the layer.open
  JS reads `innerHTML` of the template instead of carrying HTML inside
  the JS string. Link `title` attributes get entity-decoded plain-text
  fields on the VM (`&nbsp;` in lang values would otherwise print
  literally inside `title="{{ }}"`). `x-data-table`'s thead cells are
  `{{ }}`-escaped `<th>` — markup-bearing column labels would need
  SafeHtml headers (none of the current ones carry markup).
- **Consequences:** HTML literal lines 1003→986, `<table` literals
  34→33. All usercp sections are now typed VMs; the only generated
  markup left in `UsercpPageService` is the `Strings::hidden()` spans
  (by design) and the token JS string (AssetAppender, CSP-nonced).
  Behaviour caveat: the token form's `#token-box-form` id is now inert
  inside `<template>` until layer clones it — the JS `getElementById`
  resolves the live copy.

### ADR 0027: torrent list + search category grid on typed view models (Accepted, stage 3.3)

- **Context:** `TorrentListRow` carried SafeHtml fragments (`badges`,
  `tags`, `progressBar`, category/bookmark cells), `App\Support\TorrentTable`
  (348 lines, `ob_start`) generated the whole listing table for
  `torrents`/`search`, `TorrentAjaxController` heredoc'd the user-history
  table, and `SearchBox::buildCategoryTable()` sprintf'd the category/
  taxonomy checkbox `<table>` used by usercp tracker settings and
  `getrss`. `SearchBox::areaSelect()` was already dead.
- **Decision:** Row data is now typed: `TorrentListRow` exposes
  `CategoryIcon`/`TorrentBadgeSet`/`TorrentProgress`/`Tag` list/`bool
  bookmarked` and the table partial renders `x-torrent.badges`,
  `x-torrent.tags`, `x-torrent.progress`, `x-torrent.category-icon`,
  `x-torrent.promotion`, `x-torrent.paid-icon` plus `<x-time>`;
  `Promotion::badgeWithContext()` and `Category::iconData()` return the
  typed objects while the legacy string renderers stay for other callers.
  `TorrentTable` was deleted; `search/index` reuses
  `torrents/_table` via `TorrentListViewFactory`, and
  `getusertorrentlistajax` renders `UserTorrentListViewModel` through its
  own `data-nx="data"` partial. The category checkbox grid is
  `SearchCategoryTableViewModel` (`SearchCategoryTableFactory` +
  `x-search-category-table` flex grid) consumed by
  `UsercpPageService::buildTrackerSection()` and `RssController::getrss()`;
  `buildCategoryTable*`/`areaSelect` are removed from `SearchBox`.
- **Consequences:** Ratchets dropped to `<table` literals 31, `ob_start`
  24, HTML literal lines 888, echo 85. Behaviour preserved: legacy
  `(int) $checkboxValue` cast ('yes' → `value="0"`), notifs/checkedValues
  parse order, `substr($torrentField, 0, 3)` notifs keys, `data-setchecked`
  select-all wiring, domTT promo tooltips. Fixed a latent bug: the usercp
  category link prefix `torrents.php?allsec=1` lacked `&` and produced
  `allsec=1cat=N` links; the factory now receives `allsec=1&`.

### ADR 0028: mybonus page on typed view models (Accepted, stage 3.4)

- **Context:** `BonusPageService` rendered the karma shop and the bonus
  information block through `ob_start`/`echo`/string concatenation —
  ~280 lines of generated markup including a layout `<table>` wrapper,
  inline `nowrap` attributes, and translation strings that carry markup
  (`<li>`, `<b>`, `<img>`) or HTML entities (`&nbsp;`) inside labels.
- **Decision:** `BonusPageService::build()` now returns a
  `BonusPageViewModel` holding `BonusShopViewModel` (typed
  `BonusShopItem` rows with `BonusTradeButton`) and
  `BonusInfoViewModel`; markup lives in `my/sections/bonus_shop` and
  `my/sections/bonus_info` partials (flex/panel markup instead of the
  layout table). Markup-bearing translations are wrapped in
  `SafeHtml::fromUntrustedHtml()` at the construction site; entity-bearing
  button labels are `html_entity_decode()`d before entering the escaped
  Blade layer so `value="more points needed"` renders identically to the
  old raw `echo`.
- **Consequences:** `ob_start`/`echo` removed from the service
  (468 → 391 lines); ratchets dropped to `<table` literals 27,
  `ob_start` 22, HTML literal lines 807. Same rule as ADR 0025 applies:
  `fromUntrustedHtml` is reserved for known-trusted language strings.

### ADR 0029: Filament member panel `/my` (Rejected, stage 6.1 prototype)

- **Context:** Member-facing pages are being migrated one by one to
  Blade view models under the site chrome (stage 3.x: usercp sections,
  mybonus), while the admin already runs a Filament panel at `/nexusphp`.
  Stage 6 asked whether the account area should instead become a second
  Filament panel `/my`. A prototype (PR #895: `MemberPanelProvider`,
  `Dashboard`, `MyPasskeys`) was built to compare code volume, look,
  and integration friction against the Blade path before committing.
- **Findings from the prototype:** for the small Passkeys feature the
  two paths were roughly equal in volume (~90 lines of page class + ~20
  of Blade vs a ~50-line section + ViewModel wiring); the Filament
  table supplies pagination/sorting/empty states/modals that Blade
  builds by hand, so the gap widens on form/table-heavy pages. The real
  costs: each panel prefix needs a CSP entry and a
  `LARAVEL_ONLY_PREFIXES` entry; browser-API flows (WebAuthn) need a JS
  bridge; tables hydrate through Livewire (`Livewire::test` in feature
  tests); and `/my` introduces a third visual surface that does not
  follow the site theme.
- **Decision:** Rejected — the maintainer decided a Filament member
  panel is not wanted; the prototype was removed. Member-facing pages
  continue on the established Blade view-model path (stage 3.x) under
  the unified site chrome. Kept from the PR because they are
  orthogonal correctness fixes: the segment-exact prefix match in
  `NexusUrlRewriter::isLaravelOnlyPath()` (a loose `str_starts_with`
  could swallow same-prefix legacy pages) and Filament `Authenticate`
  recognition in `HttpContractTest`.
- **Consequences:** No `/my` panel; `User::canAccessPanel()` keeps the
  staff check for all panels. If the member-area question resurfaces,
  the prototype findings above document the integration cost
  (CSP + rewriter entries per prefix, JS bridges, Livewire hydration).

### ADR 0030: RoadRunner as the single Octane server (Superseded by ADR 0033)

- **Context:** The repo carried scaffolding for two Octane servers:
  RoadRunner (the default `OCTANE_SERVER=roadrunner`,
  dev-deps `spiral/roadrunner-cli` + `spiral/roadrunner-http`, CI job
  `octane.yml` runs `rr get-binary` + `octane:start --server=roadrunner`)
  and FrankenPHP (a stray `frankenphp-worker.php` stub under `public/` —
  never committed, untracked leftover of an `octane:install` experiment). All
  Octane hardening work (ADR 0004 announce statelessness, ADR 0002
  rewriter worker-script mapping, `OctaneCrossRequestIsolationTest`)
  was verified against RoadRunner only; FrankenPHP had no CI coverage,
  no Caddyfile, no Dockerfile.
- **Decision:** RoadRunner is the single supported Octane server.
  FrankenPHP scaffolding removed (worker stub deleted, `frankenphp-worker`
  dropped from the rewriter's worker-script map). `swoole-worker` stays
  in the map as a zero-cost generic fallback — Swoole needs no committed
  artifacts, only the PHP extension.
- **Consequences:** One tested worker path; contributors must not add
  FrankenPHP/Swoole scaffolding without CI coverage. If Swoole is ever
  adopted it needs the same smoke+isolation CI treatment RoadRunner has.

### ADR 0031: Runtime-dispatched passkey login routes (Accepted, SEC-03)

- **Context:** Both passkey login endpoints were registered behind
  `! Environment::isConsole()` plus DB-read settings (`login_secret` URI,
  `passkey_login_v2_enabled` flag). `php artisan route:cache` runs in
  console, so the cached route table never contained them — verified
  empirically: `route:cache` in the dev container produced zero
  `auth/passkey` matches. Independently, `NexusUrlRewriter` collapsed
  `/auth/passkey` to `/auth` (`auth` was not in
  `LARAVEL_PATH_PREFIXES`), so the endpoint 404'd even without caching.
- **Decision:** `POST /auth/passkey` is registered unconditionally; the
  feature flag and enrollment deadline are enforced per request by the
  `passkey.v2` middleware (404 when closed). The admin-configured
  `login_secret` URI cannot be a static route, so a POST catch-all
  `{legacyPasskeyPath} -> .*` is registered last inside
  `RouteServiceProvider::routes()` and dispatches at runtime to
  `AuthenticateController::legacyPasskeyFallback` (404 for anything
  else). `Route::fallback()` could not be used — it is GET-only.
  API/Filament/Livewire prefixes are excluded from the pattern so
  wrong-method requests there keep 405 semantics. `auth` was added to
  `LARAVEL_PATH_PREFIXES` so the rewriter preserves the full path.
- **Consequences:** Passkey login works identically with and without
  route cache; changing `login_secret` or the v2 flag needs no re-cache.
  Unmatched POSTs return 404 (was 405 when a URI matched another
  method); nonce markers for replay protection must outlive signature
  validity — TTL is `ts + window - now + grace`, and a failing nonce
  store rejects the login (fail closed).
### ADR 0032: Posts API permission matrix — TOPIC_LIST ability, domain checks in the controller (Accepted, plan step 4)

- **Context:** `topics/{topic}/posts*` routes all sit under the `TOPIC_LIST`
  Sanctum ability. The plan's suggested alternative — `TOPIC_MANAGE` for
  reply/edit/delete — was rejected: it would deny ordinary members
  replying to topics (a legitimate domain-scoped right granted by
  `forum.minclasswrite`), which is a semantic change, not a permission
  narrowing. Authorization has two distinct layers: Sanctum ability
  (401/403) and domain checks inside `PostController` (422 via
  ValidationException).
- **Decision:** All five posts routes keep `TOPIC_LIST`. Domain matrix,
  enforced in `PostController` (`canRead` / `canWrite` / `canEdit` /
  `canModerate`):
  read — `class >= forum.minclassread`; reply —
  `class >= forum.minclasswrite` and (topic unlocked or forum moderator);
  edit own — `post.userid = user` and `class >= forum.minclasswrite`;
  delete own — same, plus the topic's first post cannot be deleted;
  moderate — `forummods` row or `POST_MANAGE` permission bypasses the
  owner check (not the `minclasswrite` floor for non-staff).
  `scopeBindings` pins `{post}` to `{topic}` (step 1).
- **Consequences:** `PostPermissionMatrixTest` pins all four scenarios
  with positive and negative cases; `AuthorizationMatrixTest` covers the
  ability layer. Any future narrowing (e.g. a dedicated `TOPIC_REPLY`
  ability) must split reply from moderate, not promote reply to
  `TOPIC_MANAGE`.

### ADR 0033: Octane removed; PHP-FPM is the only web runtime (Accepted, step 6)

- **Context:** Octane/RoadRunner was only a dev-dependency CI compatibility
  job. Production runs PHP-FPM (`.docker/php/Dockerfile.prod`,
  `pm.max_children=50`), and the k6 performance budget runs on FPM (announce
  p95 ≈ 30 ms), with no measured need for persistent workers. Worker-safety
  work (function-local static caches, raw `setcookie()` in AuthCookie/Locale)
  had no production benefit.
- **Decision:** Remove `laravel/octane`, `spiral/roadrunner-*`, the Octane
  configuration file, `octane.yml`, `tracker-smoke.sh`,
  the Octane runtime constant, the rewriter worker-script map, and Octane
  event hooks.
  Keep `ResetNexus` on `Looping`/`JobProcessing` for queue workers and retain
  its isolation tests as `ResetNexusIsolationTest`.
- **Consequences:** One web runtime and less CI. Reintroducing a persistent-
  worker server requires a new ADR plus static-cache/cookie hardening and
  smoke/isolation CI.

### ADR 0034: Three client-update mechanisms, layered by capability (Accepted, audit follow-up)

- **Context:** Dynamic updates run through three mechanisms in parallel —
  Livewire components (`app/Livewire/*`, 15 widgets), JSON Ajax
  controllers (`app/Http/Controllers/Ajax/*`, behind `/ajax` 308-redirects
  and `web/*ajax` routes), and plain file JS (`public/js/*`). An audit
  flagged this as duplication; inspection shows it is a capability
  partition, not copy-paste: the Ajax controllers and Livewire components
  delegate to the same domain services (`ShoutboxService` et al.), and
  each layer covers contexts the others cannot serve.
- **Decision:** Choose by context, not by taste:
  - *Livewire* — DOM-updating widgets embedded in server-rendered pages
    (shoutbox widget, comments, thanks, poll, bookmark, peer/file lists).
    First choice for anything new that fits the request/response shape.
  - *Ajax controllers* — thin JSON adapters for legacy JS consumers and
    full pages that own their update loop (dedicated `/shoutbox` page
    with SSE stream + polling). Keep them thin: FormRequest validation →
    domain service → JsonResponse; never new business logic.
  - *Vanilla JS* (`public/js/*`) — capabilities Livewire cannot host:
    `EventSource`/SSE streams, WebAuthn/passkey crypto, upload progress,
    autocomplete debouncing, editor enhancements. Files only — inline
    handlers and Alpine `x-data` stay banned on legacy-chrome pages by
    the strict public CSP.
- **Consequences:** Three mental models remain, but each has an explicit
  owner layer; new features pick one mechanism by capability instead of
  adding a fourth. A `wire:*` → `/ajax` → vanilla migration path exists
  only when a page graduates from widget to standalone (as `/shoutbox`
  did). Re-audit if a fourth paradigm ever appears.

### ADR 0035: Notification feed cursors — k-way merge (Accepted, modernization plan sprint 1)

- **Context:** `NotificationFeed` read channels oldest-first but assembled pages
  newest-first, so the per-channel cursor advanced over undelivered prefixes
  and stalled permanently under cross-channel interleaving.
- **Decision:** K-way merge of channel streams with per-channel cursors;
  a property test (`NotificationFeedCursorPropertyTest`) pins ordering and
  no-loss/no-duplication invariants.
- **Consequences:** Clock-rollback and interleaving can no longer strand
  notifications; cursor semantics are test-pinned.

### ADR 0036: Single decimal path for bonus arithmetic (Accepted, modernization plan sprint 1)

- **Context:** `bcsub` without a scale argument truncated fractional bonus
  prices (`bcmath.scale=0`); credit and debit paths scaled differently.
- **Decision:** All bcmath operations on bonus money go through the shared
  decimal helpers with an explicit scale; direct `bc*` calls outside them are
  blocked by a ratchet test. Sub-tenth prices are rejected by validation —
  `users.seedbonus` is `decimal(20,1)` and cannot represent them.
- **Consequences:** One rounding policy everywhere; no silent truncation.

### ADR 0037: ForumCounters — centralized counter invalidation (Accepted, modernization plan sprint 1)

- **Context:** Forum/topic daily counters were invalidated inconsistently:
  `createReply` reset both, `deletePost` neither, `deleteTopic` only one.
- **Decision:** `App\Services\ForumCounters` owns invalidation for every
  forum write path; call sites invoke it instead of touching cache keys.
- **Consequences:** Counter staleness is impossible to reintroduce without
  bypassing the single owner.

### ADR 0039: Method-count ratchet on app/Support (Rejected, modernization plan review)

- **Context:** The plan proposed extending `RepositorySizeTest`-style method
  ceilings to `app/Support`, citing "21-method repositories" and `BdInfoExtra`.
- **Decision:** Rejected — the premise did not verify: repositories sit at
  exactly 20 public methods (within the existing limit), the large Support
  classes are typed Config accessors where splitting is meaningless, and
  `BdInfoExtra` has 13 methods. The ratchet would only flag intentional
  classes — noise without value.
- **Consequences:** No new gate; existing ceilings continue to apply.

### ADR 0040: Transactions only in services (Rejected, modernization plan review)

- **Context:** The plan proposed forbidding `DB::transaction()` in
  repositories, moving all transaction boundaries into services.
- **Decision:** Rejected by the maintainer — enforcing it means redrawing
  the boundaries of ~20 repositories and their services on hot paths
  (forum, announce, bonuses) for architectural purity alone; regression
  risk outweighs the benefit.
- **Consequences:** Transaction placement stays pragmatic: the layer that
  owns the multi-write unit of work opens the transaction.

### ADR 0041: Zero the four ratchet baselines (Rejected as completed-in-fact, modernization plan review)

- **Context:** The plan assumed baselines of 102 mixed routes / 55+36 bare
  trusted HTML / 88 `app()` calls, and proposed driving all four to zero.
- **Decision:** Rejected by the maintainer — verification against current
  code showed the audit waves already zeroed the trusted-HTML baselines;
  the 4 remaining mixed routes are protocol endpoints (announce/scrape
  legitimately accept GET+POST per the BitTorrent protocol); and the
  residual `app()` calls are the lifecycle seams themselves
  (`NexusContext`/`RequestContext`/`CurrentUser`). Nothing mechanical
  remains to zero; what remains is seam redesign with doubtful ROI.
- **Consequences:** Baselines stay at their current floors and may only
  decrease per ADR 0005.

### ADR 0042: Query budget coverage (Rejected, modernization plan review)

- **Context:** The plan assumed hot pages lacked query-budget coverage and
  proposed adding `QueryBudgetTest` coverage.
- **Decision:** Rejected — the premise was false: `QueryBudgetTest` already
  covers every page the plan named.
- **Consequences:** No new work; existing budgets continue to ratchet.

### ADR 0043: No Alpine x-data on legacy-chrome pages (Accepted, modernization plan)

- **Context:** The strict public CSP disallows `unsafe-eval`, so plain
  Alpine `x-data` cannot run on legacy-chrome pages; nothing enforced the
  ban in CI.
- **Decision:** A ratchet test pins `x-data` usage in legacy-chrome
  templates at zero; interactivity uses Livewire `wire:*` or vanilla JS.
- **Consequences:** The CSP-compatible interactivity rule is now enforced,
  not just documented.
