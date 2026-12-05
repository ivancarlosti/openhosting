# Architecture

OpenHosting is a classic "unprivileged panel + privileged CLI" design. The web
application never runs as root; every privileged action goes through `ohctl`.

## Components

| Component | Responsibility |
| --- | --- |
| nginx | Serves sites and the panel, terminates TLS, speaks HTTP/1.1, HTTP/2 and HTTP/3 |
| PHP-FPM | One pool per PHP version for sites, one dedicated pool for the panel |
| MariaDB 12.3 | Panel database and per-site databases |
| Valkey | Sessions, cache, queues and rate limiting (RESP compatible, no Redis packages) |
| rclone | The only backup transport |
| `ohctl` | Root CLI, the only privileged entry point (sudo allowlisted) |
| panel | Server-rendered Twig UI, runs as the unprivileged `openhosting` user |
| fail2ban + UFW | Host hardening |

## Directory layout

```
/opt/openhosting/
  current -> releases/20261205143000
  releases/
  shared/.env            root:openhosting 0640
  shared/sessions/
/etc/openhosting/
  secrets/db-root.cnf    0600
  secrets/db-panel.cnf   0600
  ssl/panel.crt, panel.key
  ssl/sites/<domain>.crt, <domain>.key
/etc/nginx/
  conf.d/00-openhosting-globals.conf
  sites-available/openhosting.conf
  sites-enabled/00-openhosting.conf
  sites-enabled/<domain>.conf
/home/<site-user>/
  htdocs/<domain>/
  logs/<domain>.access.log, <domain>.error.log
  backups/
  tmp/
/var/lib/openhosting/state/    installer stage markers
/var/log/openhosting/          install, panel and per-site logs
```

## Request flow

1. nginx receives the request on 443 (TCP for HTTP/1.1 + HTTP/2, UDP for QUIC).
2. `server_name` selects the site vhost; `root` points into
   `/home/<site-user>/htdocs/<domain>/<root-directory>`.
3. PHP requests are proxied to `127.0.0.1:<php-fpm-port>`, the pool dedicated to
   that site and PHP version, which runs as `<site-user>`.
4. The panel itself listens on its own port and proxies PHP to
   `/run/php/openhosting.sock` as `openhosting`.

## HTTP/3 ownership

`listen 443 quic reuseport` may appear **exactly once** in the whole nginx
configuration. OpenHosting puts it in
`/etc/nginx/conf.d/00-openhosting-globals.conf`, the catch-all default server.
Every site vhost emits `listen 443 quic;` plus `http3 on;` but never
`reuseport`. Two `reuseport` declarations make nginx fail to start; the bats
suite and the PHP unit tests both assert this invariant.

`Alt-Svc` is only advertised once a trusted certificate exists: browsers ignore
HTTP/3 for hosts with certificate errors, so advertising it earlier produces
noise in every log.

## Data model

| Table | Purpose |
| --- | --- |
| `users` | Panel accounts, roles (`admin`, `site-manager`, `user`), TOTP, timezone, lockout |
| `sites` | Domain, site user, type, PHP version, root directory, `http3_enabled` |
| `user_sites` | Which user may manage which site |
| `site_databases`, `database_users` | Per-site databases and their credentials (encrypted) |
| `certificates` | Self-signed and Let's Encrypt certificates per site |
| `ssh_keys` | Public keys installed for panel users |
| `cron_jobs` | Site cron entries rendered into `/etc/cron.d/` |
| `backup_targets`, `backup_runs` | rclone targets, schedules, retention and history |
| `events` | Audit log of every privileged action |
| `sessions`, `jobs`, `settings` | Sessions, async queue, instance settings |

Migrations live in `database/migrations` and are applied by
`ohctl db:migrate --force`, which records a checksum per migration and refuses
to re-apply a changed file.

## Transactional configuration changes

Any site change follows the same sequence:

1. Render the new vhost and FPM pool into temporary files.
2. `nginx -t` (and `php-fpm -t` for pools).
3. Atomically rename into place.
4. Reload nginx / FPM.
5. On failure: restore the previous files, reload again, and write an `error`
   event with the captured output.
