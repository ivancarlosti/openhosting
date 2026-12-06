# Panel front controller, login/session authentication, ohctl wrapper, install progress bar

## Context

A fresh install ends with a warning instead of a working panel:

1. `verify_installation` reports `Panel responded with HTTP 404`, and
   `panel-error.log` says `FastCGI sent in stderr: "Primary script unknown"`.
   The vhost written by `install.sh` (and the one `ohctl panel:domain:set`
   renders) points `root` at `/opt/openhosting/current/public`, but the
   repository has no `public/` directory and no front controller, so the
   `try_files $uri $uri/ /index.php?$query_string` fallback hands PHP-FPM a
   file that does not exist.
2. `sudo ohctl ...` answers `OpenHosting dependencies are missing; run
   'composer install'.` even though `vendor/` is present. `deploy_panel` copies
   `bin/ohctl` to `/usr/local/bin`, where the autoloader candidates resolve to
   `/usr/local/vendor/autoload.php` and `/autoload.php`.
3. The installer prints one flat list of lines; CloudPanel's pinned progress
   bar is what operators expect from this kind of script.

## Goal

* `https://<host>:8443/` answers with a real panel: setup wizard for the first
  administrator, login form, authenticated dashboard, `POST /logout`.
* Sessions, CSRF and lockout follow `docs/security.md` (MariaDB `sessions`
  table, `HttpOnly`/`Secure`/`SameSite=Lax`, argon2id, `users.locked_until`).
* `ohctl` works after a clean install and after `--update`.
* The installer validates the things it just claimed to install (front
  controller, `/health`, login form) and draws a blue progress bar.
* No schema change: `database/migrations/0001_initial.sql` already ships
  `users`, `sessions`, `events` and `settings`.

## Steps

1. **Front controller** — `public/index.php` (glue), `src/Panel/FrontController.php`
   (routing), `src/Panel/PanelResponse.php`, `src/Panel/PanelStatus.php`,
   Twig views in `resources/views/`, `public/assets/panel.css`.
   Routes: `GET|HEAD /` (auth), `GET|POST /login`, `POST /logout`,
   `GET|POST /setup` (only while no account exists), `GET /health` (public
   JSON), `404` otherwise, `405` for other methods.
2. **Authentication** — `src/Auth/`: `User`, `UserStore`/`UserRepository`,
   `PasswordHasher` (argon2id), `PasswordPolicy`, `AccountValidator`,
   `AuthService` (attempt/lockout/rehash/createAccount), `Session` +
   `SessionStorage` (`PhpSessionStorage`, MariaDB `SessionStore` handler),
   `Csrf`, `EventLog`.
3. **CLI recovery** — `ohctl user:create` (password on stdin) for scripted
   installs and lockout recovery.
4. **Installer** — assert `public/index.php` in the deployed release, add the
   CSP header and the `favicon.ico` location to the panel vhost, probe
   `/health` and `/login` in `verify_installation`, install `ohctl` as a
   wrapper around `/opt/openhosting/current` instead of a copy, and add the
   blue progress bar.
5. **Docs** — `docs/authentication.md`, plus updates to `docs/security.md`,
   `docs/architecture.md`, `docs/cli.md`, `docs/setup.md`, `docs/testing.md`
   and `README.md`.

## Deferred (documented, not implemented here)

* TOTP 2FA enrollment/verification (`users.totp_secret`/`totp_enabled` stay
  unused; `docs/security.md` says so).
* Valkey-backed per-IP login rate limiting: no Redis client is a dependency
  yet, and the fail2ban dashboard jail already bans repeated `401/403/429`
  POSTs per IP. Account lockout covers the per-account case.
* Password reset by e-mail and the roles/permissions UI.

## Risks

| Risk | Mitigation |
| --- | --- |
| Twig cache inside `open_basedir` | cache dir is `var/cache` (created by the installer, owned by `openhosting`), `cache => false` when not writable |
| Session id width vs `sessions.id CHAR(36)` | ids are 32 hex chars from `bin2hex(random_bytes(16))`, valid for the default `session.sid_bits_per_character` |
| `/setup` reachable on a live panel | 404 as soon as one account exists; creation re-checks the count and relies on the unique e-mail index |
| Panel database unreachable | `/health` reports `database: unavailable` with HTTP 200, UI pages answer 503 with an explanation, sessions fall back to files |
| A release without `public/` | `deploy_panel` dies before composer runs, instead of failing at the HTTP probe |
| Stale `ohctl` copy in `/usr/local/bin` | the wrapper targets `current` and is rewritten on every install/update |
| Progress bar in logs/CI | strictly stderr, disabled unless stderr is a TTY (`NO_COLOR`, `TERM=dumb` also disable it) |
