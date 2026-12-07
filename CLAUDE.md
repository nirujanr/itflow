# NiroGEN ITFlow - Claude Code guide

This repo is NiroGEN Inc.'s build of **ITFlow** (open-source PSA, PHP 8 + MariaDB, GPL-3.0), forked from
`itflow-org/itflow`. It is the one platform NiroGEN runs its MSP from: tickets, clients, assets, documentation,
client portal, billing, plus integrations with the tools below.

## Branches - read this first

- `master` mirrors upstream ITFlow. **Never commit to it.** It only ever fast-forwards to `upstream/master`.
- `nirogen` is the production branch: upstream + everything NiroGEN. All work branches off `nirogen` and
  comes back by PR.
- `upstream-sync/*` branches are made by `nirogen/scripts/sync-upstream.sh` to bring in a new ITFlow release.

## Where code goes

| Need | Where |
|---|---|
| Anything new | `nirogen/` (loaded by `nirogen/bootstrap.php`, which only defines functions) |
| A tool whose devices/alerts should become assets/tickets | a new RMM kind in `nirogen/rmm/<tool>.php`, registered in `nirogenRmmKinds()` |
| AI (local Ollama) | ITFlow's built-in Admin > AI Providers - configure, don't code |
| Network gear | ITFlow's built-in Admin > Network Platforms (UniFi today) |
| Client portal pages | `client/custom/nirogen_*.php` (un-ignored in `.gitignore`) |
| An edit to an ITFlow core file | only as a last resort - follow `CUSTOMIZATIONS.md` and add a row there |

Never edit `db.sql` or `admin/database_updates/` - those belong to upstream and break every future update.

## How ITFlow code is written (match it)

- Procedural PHP, no framework, no Composer. Functions in `functions/*.php`, pages at the top level of
  `agent/`, `admin/`, `client/`; form posts in `*/post/*.php`.
- DB access is `mysqli_query($mysqli, ...)` with `escapeSql()` / `intval()` on every value. Never interpolate
  raw input.
- Output escaping with `escapeHtml()`. CSRF tokens on every form post (copy an existing `post/` handler).
- An RMM kind is a plain array described at the top of `functions/rmm.php`; copy
  `functions/rmm_tactical.php` or `nirogen/rmm/pulseway.php`. HTTP goes through `rmmHttp()`, secrets through
  `rmmSecret()` (set `'seal' => true` so keys are stored encrypted).
- Cron: one crontab line runs `cron/cron.php`; jobs are listed in `includes/cron_jobs.php`. The RMM sync and
  alert jobs already run every RMM kind, including ours, so a new kind needs no new cron job.

## Commands

- `nirogen/scripts/check.sh` - lint, hook checks, kind contract, secret scan. Run before every commit.
- `nirogen/scripts/sync-upstream.sh [tag]` - merge an ITFlow release into a `upstream-sync/*` branch.
- `php nirogen/scripts/probe.php <kind>` with `PROBE_URL`, `PROBE_KEY`, `PROBE_SECRET` env vars - check a new
  integration's field mapping against the live API.
- `nirogen/deploy/dev-setup.sh` - local ITFlow in Docker on https://localhost:8443, flagged as development
  (`$config_dev_mode`); HTTPS stays required. `nirogen/deploy/dev-test.sh` runs the CIPP sync against the mock.
  Test every integration change there before it goes near production. See `nirogen/deploy/README.md`.

Slash commands in `.claude/commands/`: `/sync-upstream`, `/new-integration`, `/check`.

## Security

- This fork is **public** on GitHub. Never commit credentials, client names in fixtures, `config.php`, or
  exports. API keys live in ITFlow's database (encrypted by `rmmSecret`) or in environment variables.
- Integration API keys should be read-only where the vendor allows it.
- Huntress and Microsoft 365 data is security-sensitive: no logging of raw API responses.

## Integration status

See `nirogen/docs/integrations.md` for the plan and status of each tool (Microsoft 365, MSP360, Huntress,
Pulseway, policies, client portal, documentation, Ollama, network).
