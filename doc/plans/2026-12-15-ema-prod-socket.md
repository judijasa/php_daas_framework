# Follow ema: drop per-instance MYSQL_UNIX_PORT, derive prod socket from base dir

Date: 2026-12-15
Repos: php_daas_framework (this repo); ema (upstream, `../ema`, commit `3488d4b`).

## Decision

ema no longer records `MYSQL_UNIX_PORT` in prod `router.ini` sections. Prod
sections are TCP-only (`SERVER`/`PORT`/`DBNAME`); on the DB host `ema mdb`
derives the instance's socket as `$EMA_PROD_BASE/<instance>/mysql.sock`
(default `/var/lib/mariadb/<instance>/mysql.sock`), with the base configurable
through the host-level `etc/ema.conf` `prod-base` key (or `EMA_PROD_BASE`).
Sandbox sections still carry `MYSQL_UNIX_PORT`.

This repo consumes ema and owns none of its tool code, so its change is to
follow the new head in `composer.lock`, stop reading a prod socket key from
`router.ini`, ship the new `prod-base` default, and state the new contract in
its templates and docs.

## Changes

- [x] `composer.lock` — `composer update judijasa/ema` moves `judijasa/ema`
      from `141f625` to `3488d4b`.
- [x] `bin/replica-bootstrap` — stop reading `MYSQL_UNIX_PORT` from the
      primary's `router.ini` section; resolve the primary's root socket on the
      primary host from `/etc/<primary>/my.cnf`'s `socket =` line (the socket
      ema derives from the prod base dir).
- [x] `etc/ema.default.conf` — add the host-level `prod-base` default
      (`/var/lib/mariadb`), matching ema's latest host config.
- [x] `etc/router.ini.template` — drop `MYSQL_UNIX_PORT` from the prod section
      example; document prod sections as TCP-only and ema's derived socket.
- [x] `etc/deploy.conf.template` — update router.ini section key list and the
      socket note to the prod-base-derived model.
- [x] `doc/system/ema.md` — document `SERVER`/`PORT`/`DBNAME` output, the
      prod-base-derived socket, `ema mdb` local/off-host transport, and the
      PHP CLI cutover.
- [x] `doc/system/replica-bootstrap.md` — update inputs and hand-run fallback
      to the derived primary socket.
- [x] `doc/system/service-accounts.md`, `doc/system/team-db-users.md`,
      `bin/gen-service-accounts`, `bin/gen-team-accounts` — update comments
      and notes that referred to a prod section socket key.

## Verification

- `composer validate --check-lock` reports the lock in sync with
  `composer.json` (only the pre-existing exact-version warning on
  `jakoch/phantomjs-installer`).
- `bin/replica-bootstrap --dry-run` succeeds against a router.ini section
  carrying only `SERVER`/`PORT`/`DBNAME`.
- No PHP source changes, so the PHPStan gates are unaffected.
