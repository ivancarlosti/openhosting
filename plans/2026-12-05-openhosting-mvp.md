# OpenHosting — MVP Implementation Plan

## Context

OpenHosting is a free, CloudPanel-CE-equivalent server control panel. The
repository `ivancarlosti/openhosting` was empty (single README commit), so this
plan bootstraps the product from scratch, modelling the behaviour of
CloudPanel CE v2 while deliberately narrowing the stack to the components we
want to own and support.

CloudPanel CE v2, as investigated in December 2026:

- `install.sh` (root bash, ~878 lines) detects Debian 11/12/13 and Ubuntu
  22.04/24.04/26.04, checks ports 80/443/3306, hostname resolution and free
  space on `/`, installs `gnupg gpgv apt-transport-https debsums chrony
  redis-server postfix dphys-swapfile locales-all`, purges `mysql*`, adds its
  own APT repository (channels `nginx`, `php-7.1 … php-8.5`, `proftpd`,
  `varnish-7`, `Pin-Priority: 1000`), installs Percona MySQL or MariaDB from
  `mirror.mariadb.org`, then `apt install cloudpanel` and asserts a non-root
  process listens on `8443`.
- The panel itself is closed source: PHP behind nginx on `:8443`, own PHP-FPM
  pool, self-signed certificate, optional basic auth, UFW + fail2ban, events
  audit log, roles `admin` / `site-manager` / `user`, per-user 2FA and timezone.
- Sites are `domain → site user`, files under `/home/$siteUser/htdocs/$domain`,
  vhosts in `/etc/nginx/sites-enabled`, rendered from the public
  `cloudpanel-io/vhost-templates` repository with placeholders
  `{{ssl_certificate}} {{ssl_certificate_key}} {{server_name}} {{root}}
  {{nginx_access_log}} {{nginx_error_log}} {{settings}} {{php_fpm_port}}
  {{php_settings}} {{app_port}} {{reverse_proxy_url}}` plus a JSON header line
  (e.g. `#{"rootDirectory":"public","phpVersion":"8.4"}`) that prefills the
  site wizard.
- The `v2-http3` template family uses `listen 443 quic`, `listen 443 ssl`,
  `http2 on`, `http3 off|on` and `add_header alt-svc 'h3=":443"; ma=86400'`,
  with HTTP/3 off by default and dependent on a trusted certificate.
- Databases: master credentials CLI, per-site databases and users,
  `db:export` / `db:import`, nightly dumps at 03:15 with 7-day retention in
  `/home/$siteUser/backups`, driven by `/etc/cron.d/clp`.
- Backups are rclone only, configuration at `/root/.config/rclone/rclone.conf`,
  per-site archive of the home directory excluding `.ssh`, `logs`, `tmp`, plus
  the vhost and a database dump.
- CLI: root `clpctl` and a restricted site-user `clpctl`.

Verified package facts that constrain the design (checked live against the
upstream repositories):

| Item | Finding |
| --- | --- |
| PHP 8.2 … 8.6 | Sury provides `php8.2` … `php8.6` (8.6.0) for jammy, noble, resolute, bookworm, trixie |
| PHP 8.5 | Sury `php8.5-fpm`, `php8.5-cli`, `php8.5-redis` 6.3.0 on every target release |
| MariaDB 12.3 | `mirror.mariadb.org/repo/12.3` returns HTTP 200 for debian/trixie, ubuntu/noble, ubuntu/resolute |
| nginx HTTP/3 | Debian 13 `nginx 1.26.3` and Ubuntu 26.04 `nginx 1.28.3` are built `--with-http_v3_module` |
| nginx on Ubuntu 24.04 | distro `1.24.0-2ubuntu7.21` (noble, noble-updates, noble-security) has **no** HTTP/3 module and no `libnginx-mod-http-v3`; nginx.org mainline `1.25.5 … 1.31.x` for noble does |
| Valkey | `valkey-server` / `valkey-tools` exist in Debian 13 and Ubuntu 26.04 only; `packages.valkey.io` does not resolve, so older releases get a verified source build (Valkey 9.2.x) |
| rclone | `1.60.1` in the Debian/Ubuntu archives |

## Goal

Deliver OpenHosting v1: a self-hosted control panel that installs with a single
verified script and manages PHP, static, WordPress, Node.js, Python and reverse
proxy sites on top of nginx (HTTP/3 on by default), MariaDB 12.3, Valkey and
rclone, without MySQL, Varnish, PageSpeed, memcached, postfix or ProFTPD.

Non-goals for v1: mail, FTP, Varnish, PageSpeed, MySQL, PHP `< 8.2`, container
hosting (OpenHosting targets virtual machines and bare metal only) and any
backup backend other than rclone.


## Steps

### Phase 0 — Repository bootstrap

1. Create the standards-compliant tree (`docs/`, `plans/`, `docker/`, `.github/`).
2. `.dockerignore` must list `docs`, `plans`, `docker`, `.github`; `.gitignore`
   must never list those four paths.
3. Add `README.md` (overview, install one-liner, stack table), `composer.json`,
   `.github/dependabot.yml`, CI (shellcheck, PHPStan, PHPUnit, actionlint) and
   a CodeQL workflow.
4. Add the local development environment: `/Dockerfile` (PHP 8.5 CLI image with
   the extensions the tests need) and `/docker/docker-compose.yml` (panel app +
   MariaDB 12.3 + Valkey).

### Phase 1 — Installer (`install.sh`)

1. Preflight: root, OS/architecture whitelist, refuse LXC/OpenVZ/Docker,
   ports 80/443/3306/8443 free, hostname resolves, `>= 10 GB` free on `/`.
2. Modes: fresh install, `--update` (idempotent: repositories, packages, code
   sync, migrations, service reload — never touches sites), `--dry-run`,
   `--verbose`, `--no-swap`, `--panel-port`, `--nginx=auto|distro|nginx.org`,
   `--valkey=auto|distro|source`.
3. Repositories: Sury PHP (8.2–8.6), MariaDB 12.3, nginx.org mainline when the
   distro nginx lacks `--with-http_v3_module` (always true on Ubuntu 24.04 and
   22.04, never on Debian 13 / Ubuntu 26.04).
4. Packages: `curl wget sudo cron nano fail2ban putty-tools gnupg
   ca-certificates lsb-release unzip chrony locales-all ufw rclone`, Valkey
   (package when available, otherwise verified source build), 2 GB swap unless
   `--no-swap`.
5. Database: install MariaDB 12.3, harden non-interactively, store root
   credentials in `/etc/openhosting/secrets/db-root.cnf` (mode 0600), create the
   `openhosting` schema and user. `DB_ENGINE` is validated against
   `^MARIADB_12\.` — MySQL values are rejected with a clear message.
6. Panel: `openhosting` system user, PHP 8.5 FPM pool, release tarball verified
   by sha256 (or `OPENHOSTING_SRC` for development), migrations, self-signed
   certificate, nginx `:8443` server block, systemd units, sudoers allowlist,
   UFW rules including **443/udp** for QUIC.
7. Smoke test `nginx -t`, the MariaDB connection and
   `curl -kI https://127.0.0.1:8443`; print the URL and a one-time bootstrap
   token; clear the shell history.
8. `bats` tests source the script in library mode (`OPENHOSTING_LIB_ONLY=1`) and
   stub `apt`/`systemctl` to assert the version gates and the HTTP/3 detection
   branch.

### Phase 2 — Core engine and CLI

1. Schema and versioned migrations (users, user_sites, sites, databases,
   database_users, certificates, ssh_keys, cron_jobs, backup_targets,
   backup_runs, events, sessions, jobs, settings).
2. Service layer: `Nginx`, `PhpFpm`, `MariaDb`, `Acme`, `Supervisor`, `Cron`,
   `LinuxUser`, `Sudoers`, `Firewall`, `Valkey`, `Backup`.
3. Vhost template engine with the CloudPanel placeholder contract and JSON
   header, HTTP/3 rendered **on** by default, a single owner of
   `listen 443 quic reuseport`.
4. `ohctl` (root) and `ohsite` (restricted site user) commands.
5. Transactional apply: render → `nginx -t` → atomic move → reload, with
   rollback of vhost and FPM pool on failure and an `events` record.

### Phase 3 — Panel UI

Login with TOTP 2FA, dashboard, sites wizard (6 types), site settings, PHP
version and ini editor, vhost editor with syntax guard and revert, logs,
databases, TLS, cron, SSH keys, account.

### Phase 4 — Operations

rclone backups (presets, custom remote, excludes, retention, schedule),
users/roles/permissions, events audit, instance settings, firewall UI, panel
basic auth, `ohctl update`.

### Phase 5 — Hardening and release

Node.js/Python supervision UI, optional phpMyAdmin, documentation and
screenshots, VM end-to-end test, `v1.0.0` release with signed checksums.

## Risks

| Risk | Mitigation |
| --- | --- |
| HTTP/3 silently unusable with a self-signed certificate | Templates keep `http3 on`; the panel never advertises `Alt-Svc` until a CA-signed certificate exists |
| Duplicate `listen 443 quic reuseport` makes nginx fail to start | A single generated default server owns `reuseport`; regression test asserts it |
| Ubuntu 24.04 distro nginx cannot do HTTP/3 | Installer detects `nginx -V` and switches to nginx.org mainline automatically (`--nginx` override) |
| Valkey missing on Debian 12 / Ubuntu 22.04 / 24.04 | Verified source build into `/usr/local` with a systemd unit; `--valkey` override; distro package preferred when present |
| Panel compromise equals root compromise | Panel runs as an unprivileged user; all privilege goes through `ohctl` with an argv-only sudo allowlist, strict validation, 2FA, CSRF, rate limiting and audit events |
| sudo allowlist escape | Argument arrays only (no shell strings), shared validator, injection tests in CI |
| Destructive site deletion | Typed domain confirmation in the UI, `--force` plus explicit `--dropDatabases` in the CLI |
| MariaDB 12.3 repository churn | Pin the series, fail loudly with guidance instead of falling back to MySQL |
