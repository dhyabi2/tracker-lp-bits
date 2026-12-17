# Release Notes

## Release process & migration policy

- **Cadence:** releases are tagged `v*` (e.g. `v2.0.1`). A tag is cut when a
  wave of work is merged and green on `php8`; there is no fixed calendar —
  each tag must leave `php8` in a deployable state.
- **Previous-release fixture:** CI job `migrations` upgrades a database
  snapshot of the previous tag to HEAD. After tagging a release `vX.Y.Z`,
  regenerate the fixture from a database fully migrated **at that tag**:

  ```bash
  mysqldump -u nexusphp --single-transaction --no-tablespaces \
    --set-gtid-purged=OFF --skip-comments nexusphp \
    > database/schema/vX.Y.Z.mysql.sql
  ```

  then update `PREVIOUS_RELEASE` in `.github/workflows/ci.yml` (`migrations`
  job env). The job fails fast if the snapshot file is missing, so a stale
  pointer can never silently pass.
- **Expand/contract rules:** never edit a migration that shipped in a tag —
  shipped migrations are immutable. Add columns/tables in a new migration
  (expand), migrate data, and drop old structures in a later release
  (contract) once all supported upgrade paths have passed it. Data-writing
  migrations must be idempotent and must make columns nullable *before*
  writing `NULL` into them.
- **Upgrade command:** `php artisan app:upgrade` (used by `demo.yml`)
  merges new `.env` keys, runs the conditional legacy fixups, then
  `migrate` against the existing database — the CI `migrations` job
  mirrors exactly this path. It replaces `nexus:update` (removed with
  the legacy `app/Support/Install` self-updater).

## Backup & restore

- **What is backed up:** `php artisan backup:all --method=tar` produces
  `storage/app/backups/<base>.<ts>.tar.gz` containing a `mysqldump
  --single-transaction` of the database and a `tar.gz` of the web root —
  which includes the data directories `torrents/`, `attachments/` and
  `bitbucket/` (they live outside `public/`, so they are part of the code
  tree). Volatile paths (logs, framework caches, `storage/app/backups`
  itself) are excluded; `.env` **is** included — treat archives as secrets.
- **Scheduled backups:** `backup:cronjob` (every 5 min, gated by the
  `backup.*` site settings: enabled, hourly/daily frequency, retention
  count) calls the same `backupAll` path and can transfer the bundle to
  remote storage; `BACKUP_GPG_RECIPIENT` enables GPG encryption.
- **Restore (operator path):**

  ```bash
  tar -xzf <base>.<ts>.tar.gz -C /tmp/restore
  mysql -u nexusphp -p <db> < /tmp/restore/<base>.database.<ts>.sql
  tar -xzf /tmp/restore/<base>.web.<ts>.tar.gz -C <parent-of-webroot> \
    <base>/torrents <base>/attachments <base>/bitbucket
  ```

  For a code+data restore, extract the web tar fully instead of the three
  directories.
- **Verification:** `php artisan backup:restore-drill --latest` restores the
  newest dump into a scratch database and checks table count; add
  `--compare` to also compare per-table row counts against the source
  (point-in-time check — run it on a quiet window, since live counters
  drift). The push-only CI job `backup-restore`
  (`scripts/ci/verify-backup-restore.sh`) exercises the full cycle
  end-to-end: backup → drill → destroy DB+files → restore → CHECKSUM TABLE
  and sha256 manifest parity → HTTP smoke.
- **RPO/RTO:** RPO is bounded by the configured backup frequency
  (hourly/daily). RTO is dump restore time + file extraction; the CI job
  reports wall-clock timings per phase.

## Deployments

- **Graceful deploy:** `scripts/deploy.sh` — drains the queue/scheduler
  (SIGTERM; Horizon finishes in-flight jobs within `stop_grace_period`),
  resyncs the public-assets volume, recreates `php`, runs `migrate
  --force`, recreates `openresty`, then gates on `/health/ready` before
  bringing workers back. `--skip-build` reuses the current image.
- **Signals:** `php`/`openresty` stop via `SIGQUIT` (graceful for php-fpm
  and nginx); `queue`/`scheduler` via `SIGTERM` — the `php:fpm` base image
  default (`SIGQUIT`) is *not* trapped by artisan/Horizon and would end in
  SIGKILL after the grace window.
- **Grace windows:** queue 125s (covers all supervisors except
  `maintenance`, whose 600s jobs are requeued via `retry_after`),
  scheduler 70s, php 60s, openresty 30s.
- **Rollback:** `docker tag <prev-digest> nexusphp_php:prod && scripts/
  deploy.sh --skip-build`; the script prints the previous image id at
  build time.
- **Caveat:** single `php` upstream → a brief 502 window during its
  recreate is expected; zero-downtime needs a second backend (blue-green).
- **Queue liveness:** `php artisan queue:probe --wait` dispatches a probe
  job and waits for its marker — proves workers actually run jobs, not
  just that Horizon is up.

## Supply chain (W8-05)

- **Signed images:** every merge to `php8` that passes the three prod
  gates (compose smoke, backup/restore, graceful deploy) publishes
  `ghcr.io/<owner>/<repo>/php` and `.../openresty` tagged `sha-<short>`
  and `latest`, cosign-signed keyless (GitHub OIDC → Fulcio) with SLSA
  build-provenance attestations on the digests.
- **Verified deploy:** `scripts/deploy.sh --image ghcr.io/.../php@sha256:…`
  verifies the signature (`scripts/verify-image.sh`), then pulls by the
  *verified digest* — a tag can be re-pointed after signing, a digest
  cannot. Requires `cosign` on PATH; `--skip-verify` exists for local
  testing only. `docker login ghcr.io` is needed while the packages are
  private.
- **Pin ratchet:** `scripts/ci/check-supply-chain-pins.sh` blocks PRs that
  add unpinned `uses:` actions, undigested `FROM`/`image:` references,
  unversioned tool packages (`wget`, `curl`, `git`, …) in Dockerfiles, or
  remote downloads in entrypoints. Existing pins use `~=` (survives apk
  patch bumps) or `@sha256:` digests.
- **No secrets in images:** `.env`, `bootstrap/cache/*`, `storage/*` and
  the upload/backup dirs are dockerignored — a published image can never
  carry the builder's secrets, dev caches or local backups. At runtime
  `./.env` is bind-mounted read-only into `php`/`queue`/`scheduler`
  (required — `deploy.sh` fails fast without it), and the entrypoint
  deletes any inherited `bootstrap/cache/config.php` before validating,
  because a cached config makes Laravel skip `.env` entirely.

## Highlights

**v2.4.0 — 2026-12-16.** Covers `v2.3.0..v2.4.0` — 111 pull
requests (#1519–#1632) and ~300 commits.

This release is a redesign and hardening wave: the shoutbox and the
torrents listing are rebuilt on a modern visual language, the bbcode
editor's browser `prompt()`/`alert()` calls are replaced by a native
dialog layer, eight niche staff/devtool pages are retired in favour of
Filament and the health endpoints, and a second audit round closes
transaction, cache and validation findings. On the supply-chain side
all Docker images now blanket-upgrade apk packages at build time, and
Filament is raised to 5.12 closing seven security advisories.

## New Features

- **Shoutbox redesign (V1 messenger)**
  - Row anatomy with avatars, author/class/time header, grouping of
    consecutive messages by the same author, reaction chips under the
    text, hover-revealed edit/delete actions with a touch-device
    fallback.
  - The same anatomy across all three surfaces: the index card, the
    standalone history view and the bare ajax view.
  - History view: day dividers, absolute clock time in the server-local
    timezone, compact one-line filters with reset, chip pager with a
    result counter.
  - Fixed alongside: the emoji panel and reaction pickers were always
    visible (tailwind layer ordering ate `.nx-hidden`), the standalone
    more/less toggle and nick-profile links were dead.

- **Torrents listing redesign**
  - List view: FREE flag on freeleech posters, uppercase promotion
    chips, accent hover border, bolder stat figures.
  - Posters view: horizontal media cards — 84×114 cover, two-line
    title, badge + category row, meta line, footer with labelled stats
    and always-visible actions.
  - Fixed alongside: nested category link inside poster anchors
    (invalid HTML — browsers tore the outer link).

- **bbcode editor modernization**
  - New `layer.prompt()` native-dialog replacement for every browser
    `prompt()`/`alert()` in auth forms, passkeys, shoutbox and upload.
  - Multiline prompts preserve line breaks, Enter submits multi-field
    dialogs, IME composition Enter no longer submits prematurely,
    multiline selections normalize correctly for URL/list/email tags,
    `[*]` list formatting handles bulleted and multiline selections.

- **User-facing additions**
  - Ban log: users see their own records, and the ban reason is shown
    in the login error.
  - Passkeys: bare-IP access explains why passkeys are unavailable
    instead of failing mid-ceremony.
  - Setlist parsing: bare `DD.MM.YYYY` dates, `Artist Live at X`
    naming, Linkinpedia path revived via public HTML parsing.

## Removed features

- **Eight niche staff/devtool pages retired** — `mysql_stats`,
  `mailtest`, `testip`, `usersearch`, `adduser`, `unco`,
  `increment-bulk` (mass bonus award) and `clearcache`. User search and
  creation live in the Filament panel; SMTP is covered by the
  healthcheck; cache flushes happen through deploys.
- Dead code swept: the error-summary component, the `Progress` helper,
  the empty `LangRepository`, seven undisplayed Filament widgets, three
  one-off migration commands duplicated by the upgrade path, verified
  dead classes/methods, residual GIF sprites and the dead tags feature
  in `adminName`.
- Classic theme.css merged into modern.css — one cascade, no per-pack
  link.

## Security hardening

- **Audit round-2 fixes:** transaction gaps, phantom upsert, Meilisearch
  error handling, log noise.
- Auth: passkey registration repaired (int user id TypeError + aaguid
  column case), old-passkey lookup cache invalidated on reset,
  mutation-found registration and captcha gaps closed.
- Bonus: zero-priced shop items hidden (fail-safe on malformed config),
  shop item indexes stable when entries filter out, userUpdates applied
  even when the charged amount is zero.
- `users.email` enforced unique — the migration refuses loudly on
  existing duplicates.
- Mid-request user deletion tolerated in partition sync; hit-and-run
  API validation aligned with the model.

## Supply chain

- **Blanket `apk upgrade` in all image builds** — ends per-package CVE
  whack-a-mole (busybox/ssl_client CVE-2026-140044, four openssl CVEs
  fixed this way in php + openresty images).
- Base images refreshed: php alpine 3.24 → 3.25, openresty latest.
- **Filament 5.8.4 → 5.12.3** — closes 7 composer-audit advisories;
  Livewire assets republished, repositories resolved lazily in
  EditSetting.
- nesbot/carbon 3.15.1 → 3.15.2 — quadratic-time CVE fixes.

## UI & accessibility

- Dark-mode contrast fixes: `a.nx-btn` contrast on hover, light-mode
  `--classic-*` promotion text darkened to WCAG AA, calendar filler-day
  contrast, the shoutbox more/less toggle no longer relies on opacity
  dimming (axe color-contrast).
- Grid download icon carries an aria-label (role=img without a name).
- Shoutbox avatars/class badges restored after row CSS unscoped from
  `td`; grouped rows reserve padding for floating actions; editing a
  row releases that padding.
- Asset loading: sprites.css skipped on auth pages, nx-layer.js moved
  to the footer, asset mtime cached.

## Architecture & testing

- **SafeHtml provenance typing** — three batches: bbcode pipeline
  internals retyped, staff/tooltip trust provenance reclassified,
  cached renders use `fromRenderedContent`, bonus/hit-and-run/torrent
  structure/tag/forum-moderators chains provenance-typed. The VERSION
  constant is markup-bearing by design and stays `fromTrustedHtml`.
- View-model array shapes pinned (pager element 6, details flags,
  forum tooltips); repository contracts synced per ADR 0006.
- **Pre-release e2e harness formalized** — functional flows + 4-theme
  screenshot matrix + supplementary probes with a self-contained HTML
  report; stale specs fixed to real URLs, selectors and evaluation
  order (messages send was a false negative, shoutboxlog is read-only,
  GET /logout intentionally does not log out).
- Mutation gate raised 60/60 → 65/65 for services+auth; browser
  fixture users seeded with argon2id hashes; legacy route inventory and
  mixed-props ratchets added.
- JavaScript hygiene: global `$()`, IE8 `attachEvent`, Opera Presto
  sniffing and implicit globals removed from site.js.

## Platform & operations

- Dev docker: compiled views chowned to www-data after the entrypoint
  `view:cache` warmup (root-owned cache previously broke recompilation
  with `touch(): Utime failed` 500s on edited templates).
- Horizon memory limit raised 64 → 128 MB.
- Demo: composer install ordering fixed, dev dependencies kept,
  heartbeat never hard-fails; laravel/tinker moved to require.

## Upgrade Notes

1. Run `php artisan app:upgrade` (or `php artisan migrate --force`) —
   one new migration applies: `users.email` becomes unique. **The
   migration refuses loudly if duplicate emails exist** — if it fails,
   deduplicate the affected rows and re-run.
2. **Retired pages:** `mysql_stats`, `mailtest`, `testip`, `usersearch`,
   `adduser`, `unco`, `increment-bulk` and `clearcache` are gone —
   update any staff bookmarks/links; user search and creation live in
   the Filament panel.
3. **Classic theme:** `classic/theme.css` is merged into `modern.css` —
   if you maintained per-pack overrides, re-check them against the
   unified cascade.

### Pending security deprecation — legacy `md5` password hashes

Per ADR 0015 the md5 verification branch is scheduled for removal with
the amended deadline **2027-04-17** (the original 2026-10-17 deadline
passed without the production measurement; the maintainer extended it
by six months — see the ADR 0015 amendment in `AGENTS.md`). The
measurement step is independent of the deadline and should happen early:

1. Run `php artisan users:legacy-hash-report` on production and record
   the md5 count here: **TODO (operator)**.
2. If md5 users are ≤1% of total or all inactive 6+ months, run
   `php artisan users:force-reset-legacy --apply`, then remove the md5
   branch in the following release — a near-zero count allows retiring
   the branch well ahead of the deadline.
3. If the share is larger, the deadline may only move again through a
   recorded ADR amendment backed by fresh measurements.

### Post-release checklist for the maintainer

- [x] Regenerate the previous-release fixture **at the v2.4.0 tag** per
  the release process above and update `PREVIOUS_RELEASE` in
  `.github/workflows/ci.yml`. Done in #1634.
- [ ] Run `php artisan users:legacy-hash-report` on production and
  record the md5 count in the deprecation section above.

## Full Changelog

111 pull requests (#1519–#1632) — too long to enumerate here. Generate
the per-PR list with:

```bash
git log --merges --format='%s' v2.3.0..HEAD | grep 'Merge pull request'
```

The thematic digest above covers all user-facing and operator-facing
changes.
