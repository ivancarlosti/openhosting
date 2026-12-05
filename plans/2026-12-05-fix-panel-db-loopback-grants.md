# Fix the panel database loopback grant

## Context

A fresh install on Ubuntu 24.04 with MariaDB 12.3 aborted at the migration step:

```
[ERROR] SQLSTATE[HY000] [1130] Host '127.0.0.1' is not allowed to connect to this MariaDB server
```

Root cause: `install.sh` writes `skip-name-resolve` into
`/etc/mysql/mariadb.conf.d/99-openhosting.cnf` (`tune_mariadb`) but creates the
panel account only as `'openhosting'@'localhost'`
(`configure_mariadb`), while `write_panel_config` gives the panel
`DB_HOST=127.0.0.1`, so `Connection::fromEnv()` opens a TCP connection
(`mysql:host=127.0.0.1;port=3306`). With `skip-name-resolve` MariaDB does not
reverse-resolve the loopback client address, so the connection is matched as
host `127.0.0.1`, no account matches, and the server rejects it. Without
`skip-name-resolve` the same grant works by accident, which is why the defect
was not caught earlier.

Reproduced with `mariadb:12.3` and `--skip-name-resolve`: an account created for
`localhost` only is refused over TCP, and MariaDB 12.3 answers either
`1130 ER_HOST_NOT_PRIVILEGED` (`Host '127.0.0.1' is not allowed to connect`) or
`1045 ER_ACCESS_DENIED_ERROR`, depending on what else is in the grant tables.
Installing the `127.0.0.1` account for the same password makes the TCP
connection succeed while the `localhost` socket account keeps working.

Two factors made the state unrecoverable by re-running the installer:

1. `configure_mariadb` returned early as soon as both
   `/etc/openhosting/secrets/*.cnf` files existed, so grants were never
   reconciled.
2. `run_update` never called `configure_mariadb`, so `--update` could not repair
   an installation either.

## Goal

- The panel connects over TCP to `127.0.0.1` and MariaDB accepts it on a fresh
  install.
- Re-running the installer, or `--update`, repairs an installation that is
  already broken, without dropping data or restarting MariaDB on update.
- A grant mismatch fails at the database step with an actionable message
  instead of surfacing later as a bare PDO exception.
- `skip-name-resolve` stays enabled: it is host hardening and avoids per
  connection reverse DNS.

## Steps

1. `install.sh`: introduce `OH_DB_HOST` (default `127.0.0.1`) and
   `OH_DB_LOOPBACK_HOSTS=(localhost "$OH_DB_HOST")` as the single source of
   truth for both the `.env` value and the granted accounts.
2. Add `panel_db_hosts`, `panel_db_account_sql`, `mariadb_root_exec`,
   `ensure_panel_db_account` and `assert_panel_db_connectivity`.
   `panel_db_account_sql` emits `CREATE USER IF NOT EXISTS` + `ALTER USER` +
   `GRANT ALL PRIVILEGES ON openhosting.*` for every loopback host, so the
   account is idempotent and self-healing.
3. `configure_mariadb`: the first run only hardens `root`, drops `test` and the
   anonymous users and creates the database; account creation is delegated to
   `ensure_panel_db_account` (one code path). The credentials-already-present
   branch now also calls `ensure_panel_db_account` before returning.
4. `run_update`: call `ensure_panel_db_account` when MariaDB and both secrets
   files exist (no restart, live sites unaffected).
5. `run_migrations`: run `assert_panel_db_connectivity` before `ohctl
   db:migrate --force` so a grant problem reports itself at the database step.
6. `verify_installation`: add the same panel-user TCP probe next to the root
   `SELECT 1` check.
7. `write_panel_config`: `DB_HOST=${OH_DB_HOST}` instead of a hard-coded
   literal, so the dialled host can never drift from the granted accounts.
8. `tests/installer/install.bats`: cover the host list, the generated SQL for
   both accounts, the password-shape guard, the missing-credentials path and
   the wiring of `ensure_panel_db_account` / `assert_panel_db_connectivity`.
9. Docs: `docs/security.md` (host hardening) and `docs/setup.md`
   (troubleshooting row for error 1130).

## Risks

- `ALTER USER ... IDENTIFIED BY` runs on every install/update and resets the
  account password to the value in `/etc/openhosting/secrets/db-panel.cnf`.
  That is deliberate self-healing, but a password rotated by hand in MariaDB
  will be overwritten.
- The password is interpolated into SQL; `ensure_panel_db_account` therefore
  rejects anything outside `^[A-Za-z0-9]+$` (installer passwords are generated
  by `random_password`, which is alphanumeric only).
- Two accounts (`localhost`, `127.0.0.1`) exist per panel user instead of one.
  Both hold the same database-scoped grant; there is no wildcard host.
- `mariadb --defaults-file` must be the first argument, hence the dedicated
  `mariadb_root_exec` wrapper.
- If MariaDB is ever bound to IPv6 loopback, `'::1'` must be added to
  `OH_DB_LOOPBACK_HOSTS`. The same convention applies to future per-site
  database accounts, which must not be created for `localhost` only.
- `run_update` performs no MariaDB restart, so a change to `tune_mariadb` is
  only applied by a full installer run.
