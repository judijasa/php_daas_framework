# Convert schema packages from `CREATE OR REPLACE` to plain `CREATE`; follow ema — Plan & Progress

Date: 2026-12-12
Repos: php_daas_framework (this repo); ema (upstream, `../ema`).

Derived from the cross-repo coordination artifact
`../ema/_my_notes_/meta-plan-upgrade-schema-packages.md` (ema, php_daas_framework,
simox, simox_cnf, hlab). This is the per-repo plan for php_daas_framework.

## Decision

ema makes `ema upgrade` the single post-create schema verb and schema packages
**apply-once, tracked in `ema_revision`**. The destructive `CREATE OR REPLACE`
convention is replaced by plain `CREATE` (`IF NOT EXISTS` stays an optional,
non-destructive guard — same collision tradeoff as doric). Live databases are
migrated by backfilling `ema_revision`, never by re-running `OR REPLACE`.

This repo **consumes** ema (`judijasa/ema: dev-main`) and owns none of ema's
tool code, so its change is: (1) convert its own `pkg/` schema packages off
`CREATE OR REPLACE`, (2) follow ema's new `dev-main` head in `composer.lock`,
and (3) state the new contract in its docs. No tool-code change.

## Scope (audit of this repo)

This repo has 5 `pkg/` schema packages, 1 `srv/` database package, and 0 `rev/`.
`CREATE OR REPLACE` appears in exactly two schema packages (plus create-time
bootstrap and test scaffolding — both out of scope, below):

| package | `upgrade.sql` | change |
|---|---|---|
| `pkg/cursorseq-A1B2C3D4E5F60718` | `CREATE OR REPLACE TABLE cursorseq` + 2× `CREATE OR REPLACE TRIGGER` | convert |
| `pkg/items-B2C3D4E5F6071829` | `CREATE OR REPLACE TABLE items` | convert |
| `pkg/roles-D04KGFJ8K9F5TFR2` | `CREATE ROLE IF NOT EXISTS developer;` | none (already guarded) |
| `pkg/test.roles-D0JBP3672U3UJFIP` | `GRANT … TO developer;` | none |
| `pkg/demo-8C3A9E1F0D2B4C5D` | (no `upgrade.sql` — grouping package) | none |

## Changes

- [x] `pkg/cursorseq-A1B2C3D4E5F60718/upgrade.sql` — `CREATE OR REPLACE TABLE
      cursorseq` → `CREATE TABLE IF NOT EXISTS cursorseq`; the two
      `CREATE OR REPLACE TRIGGER` → `CREATE TRIGGER` (MariaDB has no
      `CREATE TRIGGER IF NOT EXISTS`).
- [x] `pkg/items-B2C3D4E5F6071829/upgrade.sql` — `CREATE OR REPLACE TABLE items`
      → `CREATE TABLE IF NOT EXISTS items`.
- [x] `pkg/roles-*`, `pkg/test.roles-*` — no change (already `CREATE ROLE IF
      NOT EXISTS` / `GRANT`); `pkg/demo-*` — no `upgrade.sql`. Audit only.
- [x] `composer.lock` — `composer update judijasa/ema` to follow the new
      `dev-main` head (the `upgrade` work). `composer.json` keeps
      `"judijasa/ema": "dev-main"`; only the lock's `reference` moves. No flake
      change (`flake.nix` has no ema input — ema is Composer-only). The lock
      already resolved to the new head (`composer update` reported nothing to
      modify), so no lock change landed.
- [x] `doc/system/ema.md` — document the `upgrade` verb and the package
      contract: `pkg/*/upgrade.sql` is plain `CREATE` (optional `IF NOT
      EXISTS`), never `CREATE OR REPLACE`; `rev/` is DDL-only
      (`CREATE`/`ALTER`/`DROP`, never `INSERT`/`UPDATE`/`DELETE`); `ema upgrade`
      verifies on two scratch databases that package-at-head equals existing-DB
      + revisions and refuses on divergence.

## Out of scope

- `srv/test-D0PR2OGMHXDSCAR3/upgrade.sql` — the database **bootstrap**
  (`DROP DATABASE IF EXISTS` + `CREATE OR REPLACE DATABASE`). Applied only by
  `ema create`/`ema sandbox` (create-time; `create` refuses when the database
  exists), never by `ema upgrade`, so its `OR REPLACE` is not a re-run hazard.
- `tests/guarded_insert.php` — `CREATE OR REPLACE SEQUENCE` is throwaway test
  scaffolding, not a schema package.
- No `rev/` content exists in this repo; the DDL-only contract is
  documentation-only here.

## Verification

- `composer update judijasa/ema` succeeds; `composer validate --check-lock
  --strict` passes (lock stays in sync with the unchanged `composer.json`).
- `ema sandbox srv/test-D0PR2OGMHXDSCAR3` builds clean on the fresh sandbox —
  the converted `CREATE TABLE IF NOT EXISTS` / `CREATE TRIGGER` DDL applies
  (demo → cursorseq + items, topo order).
- No `.php` files change, so the scoped PHPStan pre-commit gate is unaffected;
  the pre-push full-repo gate runs against the new ema vendor.

## Notes

- Rollout order: ema (done) → this repo → simox. This repo's change unblocks
  consumers that pin `judijasa/ema` through it.
- `IF NOT EXISTS` on the table mirrors the repo's existing `roles` package
  (`CREATE ROLE IF NOT EXISTS`) and stays within the "optional, non-destructive
  guard" allowance; triggers get plain `CREATE` because MariaDB offers no
  `IF NOT EXISTS` form.
