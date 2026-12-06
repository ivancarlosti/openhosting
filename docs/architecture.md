# Architecture

OpenHosting is a classic "unprivileged panel + privileged CLI" design. The web
application never runs as root; every privileged action goes through `ohctl`.

## Components

| Component | Responsibility |
| --- | --- |
| nginx | Serves sites and the panel, terminates TLS, speaks HTTP/1.1, HTTP/2 and HTTP/3 |
| PHP-FPM | One pool per site, running as that site's Linux user, plus one dedicated pool for the panel |
| MariaDB 12.3 | Panel database and per-site databases |
| Valkey | Cache, queues and rate limiting (RESP compatible, no Redis packages) |
| rclone | The only backup transport |
| `ohctl` | Root CLI, the only privileged entry point (sudo allowlisted) |
| `ohsite` | Restricted CLI for a site Linux account: info, logs, database export/import |
| panel | Server-rendered Twig UI in `public/index.php` + `src/Panel`, runs as the unprivileged `openhosting` user |
| `src/Auth` | Sign-in, lockout, DB sessions and CSRF for the panel |
| `src/System` | `sudo -n ohctl` bridge (`PrivilegedRunner` / `SudoOhctl`), the only privileged path the panel has |
| `src/Panel/SiteController.php` | `/sites` read model, site/database/TLS/cron mutations, mapped onto `ohctl` |
| `src/Database` | per-site MariaDB databases, encrypted passwords, credential check |
| `src/Certificate` | certbot wrapper and the certificate/key store nginx reads |
| `src/Backup` | rclone targets, tar.zst + database dumps, retention |
| `src/Cron` | per-site `/etc/cron.d` jobs |
| fail2ban + UFW | Host hardening |

## Directory layout

```
/opt/openhosting/
  current -> releases/20261205143000
  releases/
  shared/.env            root:openhosting 0640
  shared/panel.sqlite    openhosting:openhosting 0600 (default panel metadata)
  shared/sessions/
/etc/openhosting/
  secrets/db-root.cnf    0600
  secrets/db-panel.cnf   0600
  ssl/panel.crt, panel.key
  ssl/sites/<domain>.crt, <domain>.key
/etc/letsencrypt/live/<domain>/  certbot lineage, never read by nginx directly
/var/lib/openhosting/acme/.well-known/acme-challenge/  HTTP-01 webroot
/etc/nginx/
  conf.d/00-openhosting-globals.conf
  sites-available/openhosting.conf
  <enabled-dir>/00-openhosting.conf
  <enabled-dir>/<domain>.conf
/home/<site-user>/            0700
  htdocs/<domain>/<root-directory>/
  logs/<domain>.access.log, <domain>.error.log, php-error.log
  backups/
  tmp/
  .openhosting/sites/<domain>.json      0600 metadata for `ohsite`
  .openhosting/databases/<name>.cnf     0600 database credentials for `ohsite`
/var/lib/openhosting/state/    installer stage markers
/var/log/openhosting/          install, panel and per-site logs
```

## Panel metadata database

The panel's own inventory — users, sites, sessions, settings, events — lives in
SQLite by default (`/opt/openhosting/shared/panel.sqlite`, WAL mode), the same
split CloudPanel uses. Hosted site databases stay on MariaDB 12.3. This means a
MariaDB crash takes database management and site DB access down, but not the
panel login or the nginx/PHP/Node/Python sites themselves.

`PANEL_DB_ENGINE=sqlite|mariadb` (`--panel-db=`) selects the store. Existing
installations without the key keep MariaDB; new installations default to
SQLite. `database/migrations/sqlite/` mirrors the MariaDB migrations, and
`Connection::panel()` is the only place that chooses the driver.

## Per-site isolation

Every site is a Linux user, the CloudPanel model. `ohctl site:add:php` derives
the account from the domain (`example.com` → `example-com`) unless
`--site-user` names an existing site account, then lays out:

```
/home/<site-user>/                0700  <site-user>:<site-user>
  htdocs/<domain>/<root-directory> 0750  document root nginx serves
  logs/                            0750  php-error.log lives here too
  tmp/                             0750  session.save_path, upload_tmp_dir
  backups/                         0750
/etc/php/<version>/fpm/pool.d/<domain>.conf   user = <site-user>
/etc/php/<version>/fpm/pool.d/openhosting.conf  the panel pool, runs as openhosting
```

The pool is named after the **domain**, not after the account: reusing one site
user for several sites is allowed, and each site still needs its own document
root and loopback port.

Isolation needs all three parts at once - the pool's `user`, the `0700` home and
`php_admin_value[open_basedir] = /home/<site-user>:/tmp:/usr/share/php`. Any one
of them alone leaks: a shared pool user writes files as whoever the pool says,
and an unbounded `open_basedir` lets that user read other homes with the same uid.

Accounts are never "repaired". Before a site is attached to an existing account
`LinuxUser::assertUsable()` requires a uid of at least 1000, a primary group with
the account's own name and a home exactly `/home/<site-user>`; a mismatch is a
hard error, because adopting `root` or a service account is privilege escalation.

## Site types

`SiteProvisioner::apply()` accepts six types (`SiteType::ALL`):

| Type | Account and home | Extra runtime | Vhost |
| --- | --- | --- | --- |
| `php` | yes | PHP-FPM pool in `/etc/php/<version>/fpm/pool.d/<domain>.conf` | `php/generic.tpl` |
| `wordpress` | yes | same PHP-FPM pool | `wordpress/generic.tpl` |
| `static` | yes | none; ACLs let the nginx worker read the document root | `static/generic.tpl` |
| `nodejs` | yes | `openhosting-<domain>.service` systemd unit | `proxy/generic.tpl` → `127.0.0.1:<app_port>` |
| `python` | yes | same systemd unit mechanism | `proxy/generic.tpl` → `127.0.0.1:<app_port>` |
| `reverse-proxy` | yes | none | `proxy/generic.tpl` → `<reverse_proxy_url>` |

A static site is the exception to the “one user, one home” privacy rule: nginx
must open the files itself. `LinuxUser::grantWebServerRead()` adds POSIX ACLs
(`u:<nginx>:x` on the three parent directories and `u:<nginx>:rX` recursively on
the document root) instead of widening the `0700` home.

Switching a PHP site to another PHP version allocates a **new loopback port**.
Reusing the old port fails with `unable to bind listening socket ... Address
already in use` because the old PHP-FPM master still owns it. The old pool is
removed only after the new pool and vhost are served; a failed change restores
the vhost and removes the new pool, leaving the old version untouched.

## Site provisioning order

`SiteProvisioner::apply()` is transactional:

1. validate domain, site user, PHP version, root directory and port;
2. refuse to continue when nginx or `php<version>-fpm` is missing;
3. `useradd --create-home` (or reuse a verified site account), password only
   through `chpasswd` on stdin, optional `authorized_keys`;
4. create the home skeleton and `chown -R` it to the site user;
5. render `resources/fpm/pool.tpl` to `<domain>.conf`, then `php-fpm -t` and
   `systemctl reload php<version>-fpm` - a rejected pool is deleted again;
6. write a 1-day self-signed placeholder when the domain has no certificate,
   render the vhost, symlink it into the enabled directory, `nginx -t`, retry
   without QUIC when the module is not loaded, then reload;
7. confirm with `nginx -T` that the hostname is really served;
8. on any failure: remove the pool, restore the previous vhost and link, reload
   the configuration nginx had before, and leave a freshly created account in
   place so a re-run continues instead of deleting a home directory.

Ports come from `sites.php_fpm_port` (unique) **and** from `ss -ltn`: a pool
created by hand has no row, so the database alone cannot prove a port is free.

## Request flow

1. nginx receives the request on 443 (TCP for HTTP/1.1 + HTTP/2, UDP for QUIC).
2. `server_name` selects the site vhost; `root` points into
   `/home/<site-user>/htdocs/<domain>/<root-directory>`.
3. PHP requests are proxied to `127.0.0.1:<php-fpm-port>`, the pool dedicated to
   that site and PHP version, which runs as `<site-user>`.
4. The panel itself listens on its own port and proxies PHP to
   `/run/php/openhosting.sock`, owned by the account nginx workers run as and
   serving the pool as `openhosting`.
5. Every panel URL that is not a file falls back to `public/index.php`
   (`try_files $uri $uri/ /index.php?$query_string`), which boots Twig and
   `OpenHosting\Panel\FrontController`. A release without that file makes nginx
   hand PHP-FPM a `SCRIPT_FILENAME` that does not exist: the pool logs
   `Primary script unknown` and the browser gets a 404. `deploy_panel` therefore
   refuses to deploy such a release, and `verify_installation` checks the file
   before it blames nginx.

## Panel request flow

| Route | Method | Behaviour |
| --- | --- | --- |
| `/` | `GET` | Dashboard when signed in, otherwise `302` to `/setup` (no account) or `/login` |
| `/login` | `GET`, `POST` | Sign-in form; when TOTP is enabled the password step stores a five-minute pending state and asks for a six-digit code; `401` on bad credentials/code, `429` while locked out, `303` to `/` on success |
| `/logout` | `POST` | CSRF-checked; destroys the session and redirects to `/login` |
| `/account/2fa` | `GET`, `POST` | Enrol/disable TOTP for the signed-in account; the secret is stored encrypted with `APP_KEY` |
| `/setup` | `GET`, `POST` | Creates the first administrator; `404` as soon as one account exists |
| `/health` | `GET` | Public JSON: version, PHP, hostname, database reachability |
| `/sites` | `GET` | Site list read from `sites`; `admin` and `site-manager` only, `403` for `user` |
| `/sites/new` | `GET` | Type chooser: PHP, WordPress, static, Node.js, Python, reverse proxy |
| `/sites/new/{type}` | `GET`, `POST` | Create form / the matching `site:add:*`; `201` renders the site page once with the generated password, `422` validation, `502` CLI failure |
| `/sites/{domain}` | `GET` | Detail page: settings, databases, TLS, cron, suspend/resume and delete |
| `/sites/{domain}/update` | `POST` | `site:update:php` (PHP version, document root, HTTP/3); non-PHP sites answer `422` |
| `/sites/{domain}/update-app` | `POST` | `site:update:app` for static/Node.js/Python/reverse-proxy settings |
| `/sites/{domain}/vhost` | `GET`, `POST` | Raw vhost editor (`admin` only); save goes through `site:vhost:save` and `nginx -t` |
| `/sites/{domain}/suspend`, `/resume` | `POST` | `site:suspend` / `site:resume` |
| `/sites/{domain}/databases` | `POST` | `db:add` with a generated password; renders it once (`201`) |
| `/sites/{domain}/databases-delete` | `POST` | `db:delete --force` |
| `/sites/{domain}/ssl` | `POST` | `site:ssl:install --domain=… [--email=…]` |
| `/sites/{domain}/crons` | `POST` | `cron:add` |
| `/sites/{domain}/crons-delete` | `POST` | `cron:delete --force` |
| `/sites/{domain}/delete` | `POST` | `site:delete --force`, plus `--delete-site-user` only when asked for |
| anything else | any | `404`, or `405` + `Allow` for an unsupported method on a known route |

`public/index.php` is glue only: it requires `vendor/autoload.php`, builds the
Twig environment (`resources/views`, cache in `var/cache/twig` when writable),
opens MariaDB best-effort, starts the session, hands the request to the front
controller and converts any `Throwable` into a `500` page plus one
`panel-error.log` line. A panel that cannot reach MariaDB still answers: `/health`
reports `"database":"unavailable"`, UI pages answer `503` with an explanation,
and PHP falls back to file sessions so the error page stays usable.

The `/sites` pages follow the same rule: with no `AuthService` they answer `503`
instead of sending the operator to a login form the panel cannot validate.

## Panel to root: the privileged bridge

The panel never edits nginx or php-fpm itself. `SiteController` reads `sites`
through `SiteCatalog` (implemented by `SiteRepository`, so the panel lists
exactly what the CLI wrote) and performs every mutation by running one of five
`ohctl` commands through `OpenHosting\System\PrivilegedRunner`. Its only
production implementation is `SudoOhctl`:

```
/usr/bin/sudo -n -- /usr/local/bin/ohctl <command> <arguments…>
```

- **argv only**, never a shell string, so a domain or an SSH key cannot be
  re-split into a second command;
- the command slot must match `^[a-z0-9]+(?::[a-z0-9-]+)+$`, so a controller
  cannot pass an option or a path where a command name belongs;
- `-n` (non-interactive): a broken sudoers entry answers
  `sudo: a password is required` at once instead of waiting for a password
  nobody can type, and the panel renders that as "check
  `/etc/sudoers.d/openhosting`" rather than as a generic failure;
- a **240 s** timeout, below the panel pool's `fastcgi_read_timeout`. Symfony
  Process reports `124` for a command it had to kill, which the panel reports as
  "it may be half done: check `nginx -t`, the pools and the site user" — a
  timeout is never shown as success;
- stdin only for the site-user password (`--site-user-password-stdin`), because
  an option would be readable in `/proc/<pid>/cmdline`.

| Panel route | `ohctl` command | Extra guard in the panel |
| --- | --- | --- |
| `POST /sites/new/{type}` | `site:add:{type}` | password rendered once and never stored; duplicate domain refused before the CLI runs |
| `POST /sites/{domain}/update` | `site:update:php` | an update that changes nothing does not run the CLI at all |
| `POST /sites/{domain}/suspend`, `/resume` | `site:suspend` / `site:resume` | — |
| `POST /sites/{domain}/databases` | `db:add --password-stdin` | generated password is shown once; never in argv |
| `POST /sites/{domain}/databases-delete` | `db:delete --force` | the database name comes from a dropdown of managed rows |
| `POST /sites/{domain}/ssl` | `site:ssl:install` | certbot runs over the webroot; a failure leaves the placeholder certificate |
| `POST /sites/{domain}/crons`, `/crons-delete` | `cron:add` / `cron:delete --force` | jobs always run as the site user |
| `POST /sites/{domain}/delete` | `site:delete --force` | the domain has to be typed, and `--delete-site-user` is refused while the account still owns another site |

Every mutation is CSRF-checked, restricted to `admin`/`site-manager`, written to
`events` with the acting user and IP, and answered with `303` + a flash message —
except a successful create, which renders the site page with `201` so the
generated password appears exactly once and never enters the session.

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

## Where nginx reads vhosts from

`install.sh` and `Nginx::enabledVhostDirectory()` parse `/etc/nginx/nginx.conf`
instead of assuming `/etc/nginx/sites-enabled`: the Debian and Ubuntu packages
include both `conf.d/*.conf` and `sites-enabled/*`, while the nginx.org mainline
package (the default on Debian 12 and Ubuntu 22.04/24.04, where a distro nginx
has no HTTP/3) includes **only** `conf.d/*.conf`. A vhost linked into a directory
nginx never includes is still valid, so `nginx -t` passes, nginx reports healthy
and nothing is bound to the port — the panel then looks down while its
`error_log` stays empty because nginx never opened it. The enabled directory is
therefore detected (`<enabled-dir>` above is `sites-enabled` or `conf.d`), a
stale link in the other directory is removed, and the installer fails unless
`nginx -T` contains `listen <panel-port> ssl;`.

## Panel socket ownership

nginx connects to `/run/php/openhosting.sock` as the account its worker
processes run as, so that account must be the socket's owner: PHP-FPM creates
the socket `0660`, and a socket owned by `www-data` while nginx runs as `nginx`
answers every panel request with `502` and logs

```
connect() to unix:/run/php/openhosting.sock failed (13: Permission denied)
```

in `/var/log/openhosting/panel-error.log`. That account is not always
`www-data`: the Debian and Ubuntu nginx packages run as `www-data`, but the
nginx.org mainline package that replaces them wherever the distro build lacks
HTTP/3 is compiled `--user=nginx --group=nginx` and ships `user nginx;` — so the
installer used to hard-code an owner that the very nginx it had just installed
could not use. `nginx_worker_account()` therefore reads the `user` directive of
`/etc/nginx/nginx.conf`, falls back to `--user=`/`--group=` from `nginx -V`,
skips names the host has no account for, and `configure_panel_fpm` writes the
result into `listen.owner`/`listen.group`. `assert_panel_socket_access()` then
waits for the socket and checks it as that account, because a wrong owner is
invisible to `nginx -t`, to `systemctl status` and to the PHP-FPM log.

## Dashboard domain

The panel starts on `https://<hostname>:8443` with a self-signed certificate.
`ohctl panel:domain:set` promotes it to a real hostname:

1. `resources/vhosts/panel/domain.tpl` is rendered into
   `/etc/nginx/sites-available/<domain>.conf` and symlinked into
   `sites-enabled/`. The port 80 server keeps
   `/.well-known/acme-challenge/` reachable from
   `/var/lib/openhosting/acme` and redirects everything else; the port 443
   server serves the panel through `/run/php/openhosting.sock`.
2. `nginx -t` gates the reload; a rejected vhost is restored byte for byte and
   the command fails. `nginx -T` then confirms the hostname really is served.
3. certbot issues the certificate over the webroot (HTTP-01) and
   `CertificateStore` copies `fullchain.pem`/`privkey.pem` to
   `/etc/openhosting/ssl/sites/<domain>.{crt,key}` (key 0600). The vhost is
   re-rendered so `Alt-Svc` and HSTS appear only now.
4. `settings` records `panel.domain`, `acme.email` and the certificate metadata;
   an `events` row records the change. The certificate table stays site-scoped.

Renewal runs through certbot's timer with
`--deploy-hook "ohctl panel:domain:sync-certificate --domain=<domain>"`, which
re-installs the lineage, re-renders the vhost and reloads nginx. The
`:8443` listener keeps working, so a broken DNS record never locks an
administrator out.

## Data model

| Table | Purpose |
| --- | --- |
| `users` | Panel accounts, roles (`admin`, `site-manager`, `user`), encrypted TOTP secret, timezone, lockout |
| `sites` | Domain, site user, type, PHP version/port, app port/command, reverse-proxy URL, root directory, `http3_enabled` |
| `user_sites` | Which `site-manager` may manage which site; `admin` bypasses the list |
| `site_databases`, `database_users` | Per-site databases and their credentials (AES-256-GCM with `APP_KEY`) |
| `certificates` | Self-signed and Let's Encrypt certificates per site |
| `ssh_keys` | Public keys installed for panel users (site keys live in `authorized_keys`) |
| `cron_jobs` | Site cron entries rendered into `/etc/cron.d/openhosting-<id>` |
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
