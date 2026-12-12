# Deploying a consumer project

How `deploy` pushes a consumer repo (or this repo, standalone) to a
production server. The ema side — how each database gets its own MariaDB
instance and how the manual `router.ini` is recorded — is in
`doc/system/ema.md`; this document covers the deploy config, the host
preparation, and the fixed pipeline.

## Quick setup

```bash
# each prod host, as root: the app user (PROD_USER in etc/deploy.conf)
useradd --create-home --shell /bin/bash --comment "Production app user" <PROD_USER>
passwd --lock <PROD_USER>

# each prod host: install a cron daemon (only when the repo declares #[CronJob] jobs)

# deploy machine, repo root
deploy all    # every prod host in etc/machines.ini
deploy <host> # a single prod host (must be in the roster)
```

## Config surfaces

`deploy` reads three config surfaces from the repo root and fails loudly
if `etc/deploy.conf` or `etc/machines.ini` is missing.

### `etc/deploy.conf`

The deployment target (consumer-owned; template at `etc/deploy.conf.template`).

| Variable | Purpose |
|---|---|
| `PROD_USER` | Unprivileged app user on the remote host. Short, deliberate name — not the repo name. Must exist before the first deploy. |
| `DEPLOY_TARGET_DIR` | Remote repo location (e.g. `/srv/apps/<app>`). |
| `DEPLOY_LOG_DIR` | Remote log dir (`deploy_version.log` lives here). |
| `DEPLOY_ROUTER_INI` | Path to the consumer's manual router.ini. `gen-env` writes it into `.env` as `ROUTER_INI`; `db-check` reads it to verify reachability. |
| `DEPLOY_SSL_DIR` | Optional directory holding the app's TLS client certificate (`client.crt` + `client.key`). `gen-env` writes it into `.env` as `SSL_DIR`. |
| `DEPLOY_NIX_RESULT_DIR` | Remote nix result parent (e.g. `/usr/local/<app>`). |
| `DEPLOY_NIX_GCROOT` | Remote nix gcroot (e.g. `/nix/var/nix/gcroots/<app>`). |
| `DEPLOY_INIT_CMD` | Optional consumer-specific provisioning command run after the framework's `pf-provision.sh`. |
| `CRON_FILE` | Required whenever the repo declares a `#[CronJob]` attribute: remote crontab file `deploy` installs the scope-filtered `cron-manifest` output into on every host. |
| `CRON_USER` | Optional user the cron entries run as (default `root`). |
| `CRON_NIX_BIN` | Optional `PATH` override for the cron entries (default `$DEPLOY_TARGET_DIR/vendor/bin:$DEPLOY_NIX_RESULT_DIR/result/bin`). |

### `etc/machines.ini`

The prod-server registry: ZeroTier-IP → `tag[:name]` tokens
(comma-separated per server). `mariadb:<name>` names a database; every tag doubles
as a cron `scope`; other tags are consumer-owned. `deploy all` targets every prod host; a host carrying a `mariadb:<name>` token is a database
host (its instance is provisioned by `ema create`, not deploy). Each named
token maps to exactly one server; a server may host several databases. The
shared `pf-roster` CLI parses this roster, and the shared host lookup resolves
a host's short name to this key (see `doc/system/host-resolution.md`). This
file is private data (see `doc/system/consumer-config.md`).

### `.env`

Same runtime contract as `phprun`. `deploy` needs `REPO_PATH` (set by
the consumer's dev-init); the remote `.env` is regenerated on every deploy by
`gen-env` (see the pipeline below).

| Variable | Purpose |
|---|---|
| `REPO_PATH` | Repo root. `phprun` must be run from here (from cron it cds here automatically). |
| `REPO_LOG` | Directory where per-script logs are appended. |
| `ROUTER_INI` | Path to the DB config ini consumed in prod by `Utils\Connectivity\Database` and by the `ema` CLI's prod-side verbs; falls back to `$PWD/etc/router.ini`. Prod-only: the dev `.env` carries no `ROUTER_INI` — under `EMA_TARGET=sandbox` the app layer resolves its config itself, from `var/sandbox/<name>-<GUID>/router.ini`. |
| `SSL_DIR` | Optional directory holding the app's TLS client certificate (`client.crt` + `client.key`) for `REQUIRE X509` service accounts; written by `gen-env` from `DEPLOY_SSL_DIR`. Unset → plain TCP. See `doc/system/machine-certs.md`. |
| `EMA_TARGET` | Binary mode flag. The app layer (`Database::connectTo`) dispatches on it for every connection it opens; the `ema` CLI consults it only for its dbname-addressed verb (`ema mdb <db>`) — `create`/`values` are prod by construction and the lifecycle verbs address instances by `var/sandbox/<name>-<GUID>` path. `sandbox` resolves the local `var/sandbox/<dbname>-<GUID>/router.ini` instance and connects as `root` over its socket; `prod` (also unset/empty) uses `ROUTER_INI` plus the agent's service account over TCP. `gen-env` writes `prod`. |

## Before the first deploy

The remote host must have the app user in place before the first
`deploy` — the CLI does not create it (assert-only). The app user holds no
SSH key: `deploy` reaches it as `root` via `sudo -u`, so only root's
`authorized_keys` matters.

1. Create the app user (`PROD_USER`) as root:

   ```bash
   useradd --create-home --shell /bin/bash --comment "Production app user" <PROD_USER>
   passwd --lock <PROD_USER>
   ```

   `--create-home` is required (the nix installation stores per-user state in
   `~<PROD_USER>`); `passwd --lock` disables password login — the account has
   no login path.

2. Install a cron daemon — required only when the consumer declares
   `#[CronJob]` jobs (the deploy's cron step writes the crontab and restarts
   the daemon). The unit name is distro-specific (`cron` on Debian/Ubuntu,
   `crond` on RHEL/Fedora, `cronie` on Arch/Alpine); the deploy detects the
   installed one and fails with an actionable message when none is present.

The multi-user nix install (performed automatically when absent) assumes a
systemd host with `curl` available.

## The pipeline

```bash
deploy all    # every prod host in etc/machines.ini
deploy <host> # a single prod host (must be in the roster)
```

The log uses a minimal severity palette — red for fatal/errors, yellow for
warnings, green for success, dim for routine progress — and a leading
`ERROR:`/`WARNING:` label is set in bold while the message keeps normal
weight. Styling is decoration only: every line keeps its textual prefix, and
it is dropped when the line's destination is not a TTY or `NO_COLOR` is set,
so piped or captured logs stay plain text.

The fixed pipeline: swap the repo (as `root`), copy the nix closure,
`composer install --no-dev` (the archive wipes `vendor/`; the host runs no dev
tooling, and `--no-dev` keeps the closure's `composer` the only resolver
there), ship the private files named
in `DEPLOY_PRIVATE_FILES`, run `pf-provision.sh` (which installs the shared
`mariadb@.service` unit) + the optional `DEPLOY_INIT_CMD`, then the built-in
server steps:

The closure is the deployed repo's own `packages.<system>.default`, built
locally and symlinked on the host at `$DEPLOY_NIX_RESULT_DIR/result`: it is
the host's runtime (php, composer, jq, tmux, bash) and the only source of
`php` there. A flake that declares no such package makes `deploy` warn and
skip the step, leaving the host without a runtime that every later step,
`tmux-remote` and `gen-service-accounts` assume exists.

1. **`gen-env`** — regenerate `.env` as a deterministic projection of
   `etc/deploy.conf` (`REPO_PATH`/`REPO_LOG`/`ROUTER_INI`/`EMA_TARGET=prod`;
   `MYSQL_*`-free — the DB host's socket lives in the prod `router.ini`
   section). Fail-fast: a missing `deploy.conf` key, or a projected key lost
   from the output, aborts.
2. **`db-check`** — warn-only connectivity verification: checks the host's own
   `mariadb@<db>` instances are up (unit active, socket pings, schema exists)
   and TCP-connects each `router.ini` section's `SERVER:PORT`. Never repairs.
3. **`cron-manifest`** — scan `src/` for functions carrying both `#[CronJob]`
   and `#[Agent]` and emit the scope-filtered crontab to `CRON_FILE`, then
   restart cron (on every host; `host`-scoped jobs run everywhere).

Consumer-owned tag steps (restart services, restore website traversal, ...) are
added by wrapping `vendor/bin/deploy` in the consumer's own deploy
entrypoint:

```bash
#!/usr/bin/env bash
set -euo pipefail
vendor/bin/deploy "$@"   # framework pipeline (scope-filtered per host)
# ... then, per prod host, the consumer-owned tag steps.
```

Database instances are not part of deploy: each database's own MariaDB instance
is provisioned at creation time by `ema create srv/<name>-<GUID>` (see
`doc/system/ema.md`). Deploy does install the shared `mariadb@.service`
template unit (via `pf-provision.sh`), which `ema create` asserts before
provisioning any instance.
