# Setup

## Requirements

| Item | Minimum |
| --- | --- |
| Operating system | Debian 12 (bookworm), Debian 13 (trixie), Ubuntu 22.04 (jammy), Ubuntu 24.04 (noble), Ubuntu 26.04 (resolute) |
| Architecture | amd64 or arm64 |
| Memory | 2 GB (4 GB recommended) |
| Disk | 10 GB free on `/` |
| Network | Ports 80, 443 (TCP **and** UDP), and the panel port (default 8443) reachable |
| Virtualisation | Virtual machine or bare metal. Containers are rejected |

OpenHosting manages system services, firewall rules and per-site Linux users, so
it refuses to install inside Docker, LXC, OpenVZ or systemd-nspawn.

## Install

```bash
curl -sS https://raw.githubusercontent.com/ivancarlosti/openhosting/main/install.sh -o install.sh
curl -sS https://raw.githubusercontent.com/ivancarlosti/openhosting/main/install.sh.sha256 -o install.sh.sha256
sha256sum -c install.sh.sha256
sudo DB_ENGINE=MARIADB_12.3 bash install.sh
```

The installer is idempotent: every stage writes a marker into
`/var/lib/openhosting/state`, and completed stages are skipped on re-run.

### Installer flags

| Flag | Meaning |
| --- | --- |
| `--update` | Upgrade an existing installation. Repositories, packages, code, migrations and service reloads only — sites, databases and certificates are untouched |
| `--dry-run` | Print every system change without applying it |
| `--verbose` | Log each executed command |
| `--no-swap` | Do not create `/swapfile` |
| `--panel-port=PORT` | Panel HTTPS port (default 8443) |
| `--panel-db=sqlite\|mariadb` | Panel metadata store. `sqlite` is the default (CloudPanel-style); site databases stay on MariaDB either way |
| `--nginx=auto\|distro\|nginx.org` | Which nginx build to use. `auto` detects `--with-http_v3_module` |
| `--valkey=auto\|distro\|source` | Install Valkey from the distribution or build it from source |

`DB_ENGINE` must match `^MARIADB_12\.` — `MYSQL_*`, `MARIADB_10.*` and
`MARIADB_11.*` terminate the installer with an explicit message. There is no
fallback engine.

`PANEL_DB_ENGINE` controls only the panel's own metadata. `sqlite` (the default
for new installations) writes `/opt/openhosting/shared/panel.sqlite` and needs
`php8.5-sqlite3`; the installer adds it. `mariadb` keeps the historical panel
database in MariaDB. Hosted site databases are always MariaDB.

## What the installer does

1. Preflight: root, OS/architecture whitelist, container detection, ports
   80/443/3306/8443, hostname resolution, 10 GB free on `/`.
2. Repositories: Sury PHP (`php8.2` … `php8.6`), MariaDB 12.3, and nginx.org
   mainline when the distribution nginx lacks HTTP/3.
3. Packages: base tooling, MariaDB 12.3, Valkey, nginx, PHP 8.2–8.6 (CLI, FPM,
   common extensions including `sqlite3`), Node.js via nvm, Python 3, rclone,
   UFW, fail2ban with `python3-systemd` (journald backend), chrony.
4. Panel user `openhosting`, release directory `/opt/openhosting`, secrets in
   `/etc/openhosting/secrets` (0600), self-signed certificate in
   `/etc/openhosting/ssl`.
5. Panel PHP-FPM pool on `/run/php/openhosting.sock`, owned by the account nginx
   workers run as (`www-data` for the distribution package, `nginx` for
   nginx.org mainline — detected, never assumed), nginx vhost on the panel
   port, HTTP/3 catch-all server, sudoers allowlist, UFW rules (including
   `443/udp`), the fail2ban `sshd` jail in `/etc/fail2ban/jail.local`, cron jobs.
   Two PHP-FPM changes are applied on every install and update:
   `process_control_timeout = 10s` (a reload then lets in-flight requests finish
   instead of answering 502), and
   `/etc/systemd/system/php8.5-fpm.service.d/openhosting.conf` with
   `ProtectSystem=no` for the panel service. Sury's `ProtectSystem=full` mounts
   `/etc` read-only in the FPM mount namespace, so `sudo ohctl` inherited it and
   `useradd`/nginx/php-fpm writes failed with `EROFS` (`useradd: cannot lock
   /etc/passwd`) even though the panel is allowed to run them.
   nginx is enabled and started through `reload_or_start` (never left to the
   package auto-start), then reloaded once the panel vhost exists, so a host
   where services are not started by `apt` still ends up serving.
6. Migrations, `nginx -t`, MariaDB connectivity check, `fail2ban-client -t`,
   the panel front controller on disk (`public/index.php`, `resources/views`),
   `GET /health` (`"status":"ok"`), `GET /login` (the password field renders, so
   the views shipped), an HTTPS probe of the panel root (a `502` prints the
   socket owner and the account nginx runs as) and a chrony clock check, then the
   URL and next steps.

Logs: `/var/log/openhosting/install.log`.

The installer draws a blue progress bar on stderr while it works: one cell per
step, `13` steps for an install and `12` for `--update`. It disappears
completely when stderr is not a terminal (redirected output, CI), when
`TERM=dumb`, or when `NO_COLOR` is set, so log files and `bats` keep the plain
text they always had. `--dry-run` keeps the bar and marks every step as simulated.

After the installer finishes, `https://<hostname>:8443/` opens the setup wizard
(or the login form, on an existing installation). See
[authentication](authentication.md) for the first account, the lockout and
`ohctl user:create`.

## Choosing nginx

HTTP/3 requires nginx 1.25 or newer compiled with `--with-http_v3_module`:

| Distribution | Distribution nginx | Result |
| --- | --- | --- |
| Debian 13 | 1.26.x with HTTP/3 | distribution nginx kept |
| Ubuntu 26.04 | 1.28.x with HTTP/3 | distribution nginx kept |
| Ubuntu 24.04 | 1.24.0 **without** HTTP/3 | nginx.org mainline installed |
| Ubuntu 22.04 | 1.18 **without** HTTP/3 | nginx.org mainline installed |
| Debian 12 | 1.22 **without** HTTP/3 | nginx.org mainline installed |

Force a choice with `--nginx=distro` or `--nginx=nginx.org`. The installer
verifies the module after installation and fails instead of silently shipping a
vhost that nginx cannot load. The two packages also disagree on the account
their workers run as (`www-data` vs `nginx`), so the installer reads it from
`/etc/nginx/nginx.conf` and gives the panel socket to that account instead of
assuming `www-data` — see
[Panel socket ownership](architecture.md#panel-socket-ownership).

## Dashboard on a custom domain

The panel starts on `https://<hostname>:8443` with a self-signed certificate.
After pointing a DNS record at the server, promote it to a real hostname:

```bash
sudo ohctl panel:domain:set --domain=cp.example.com --email=admin@example.com
```

Requirements: an A/AAAA record for the hostname pointing at this server, port 80
reachable from the internet (Let's Encrypt HTTP-01), and port 443 open for
TCP **and** UDP (HTTP/3). certbot is installed by the installer and is also
installed on demand if it is missing.

The command writes `/etc/nginx/sites-available/cp.example.com.conf`, reloads
nginx, requests the certificate and installs it as
`/etc/openhosting/ssl/sites/cp.example.com.{crt,key}`. Renewal is handled by
certbot's timer with a deploy hook that re-installs the file and reloads nginx.
Check the result with:

```bash
sudo ohctl panel:domain:show
curl -sI https://cp.example.com | grep -i alt-svc   # HTTP/3 is advertised only with a trusted certificate
```

The `:8443` listener stays available, so an expired or failed certificate never
locks you out. To go back:

```bash
sudo ohctl panel:domain:remove --force
```

## Upgrading

```bash
sudo bash install.sh --update
```

This is safe to run repeatedly. It adds a new release under
`/opt/openhosting/releases`, applies pending migrations and reloads services.

## Troubleshooting

| Symptom | Action |
| --- | --- |
| `Panel responded with HTTP 404` / `panel-error.log` says `Primary script unknown` | nginx pointed PHP-FPM at a `SCRIPT_FILENAME` that does not exist: the release has no `public/index.php`. `ls -l /opt/openhosting/current/public/index.php`; `install.sh` now asserts the file before it deploys and `verify_installation` fails with the path instead of a bare 404. Re-deploy with `sudo bash install.sh --update` |
| The panel answers, but `sudo ohctl` says `OpenHosting dependencies are missing; run 'composer install'` | `/usr/local/bin/ohctl` is a stale copy that cannot reach `vendor/`. It is a wrapper now: `head -3 /usr/local/bin/ohctl` must `exec /usr/bin/php8.5 /opt/openhosting/current/bin/ohctl`. Re-run `sudo bash install.sh --update`, or check that `/opt/openhosting/current/vendor/autoload.php` exists |
| `SQLSTATE[HY000] [1130] Host '127.0.0.1' is not allowed to connect` (or `[1045] Access denied for user 'openhosting'@'127.0.0.1'`) | The panel database account is missing its loopback TCP grant. Re-run the installer (`sudo bash install.sh` or `sudo bash install.sh --update`); it reconciles `'openhosting'@'localhost'` and `'openhosting'@'127.0.0.1'` from `/etc/openhosting/secrets/db-panel.cnf` |
| `Panel returned HTTP 502` | nginx answered, PHP-FPM did not: the pool socket is either missing or owned by the wrong account. `ls -l /run/php/openhosting.sock` and `ps -o user= -C nginx \| sort -u` must name the same user (`nginx` for nginx.org mainline, `www-data` for the distribution package). A mismatch means `listen.owner`/`listen.group` in `/etc/php/8.5/fpm/pool.d/openhosting.conf` are stale — re-run `sudo bash install.sh --update` (it derives them from `/etc/nginx/nginx.conf`), then `systemctl restart php8.5-fpm`. Also check `journalctl -u php8.5-fpm -n 100` and `/var/log/openhosting/panel-error.log`. To repair by hand: `sudo sed -i 's/^listen.owner = .*/listen.owner = nginx/; s/^listen.group = .*/listen.group = nginx/' /etc/php/8.5/fpm/pool.d/openhosting.conf && sudo systemctl restart php8.5-fpm`, then `sudo -u nginx test -w /run/php/openhosting.sock && echo ok` |
| Installer stops at `nginx.service is not active, cannot reload` | The unit was installed but never started (suppressed package auto-start, or a service an operator had stopped), and `systemctl reload` refuses to reload a stopped unit. The installer now uses `enable --now` plus start-or-reload and prints the journal tail on failure; on an older copy run `sudo systemctl start nginx` and `sudo bash install.sh --update` |
| `nginx -t` fails after a site change | Check `/var/log/openhosting/panel-error.log`; the panel rolls the vhost back automatically |
| Panel site creation fails with `useradd: cannot lock /etc/passwd` | The panel FPM service is sandboxed with `ProtectSystem=full` (Sury unit), so `/etc` is read-only in the namespace inherited by `sudo ohctl`. Re-run `sudo bash install.sh --update`: it writes `/etc/systemd/system/php8.5-fpm.service.d/openhosting.conf` with `ProtectSystem=no`. Check with `systemctl show php8.5-fpm -p ProtectSystem` |
| A live request answers 502 while a PHP pool is added/changed | PHP-FPM's `process_control_timeout` is 0, so a reload kills in-flight requests. Re-run the installer; it sets `process_control_timeout = 10s` in every `/etc/php/<version>/fpm/php-fpm.conf` |
| `site:update:php --php=8.5` fails with `unable to bind listening socket ... Address already in use` | The old PHP-FPM master still owns the old port. Updates on this release allocate a new loopback port and remove the old pool after the new vhost is served; re-run `sudo bash install.sh --update` |
| HTTP/3 not negotiated | `nginx -V 2>&1 \| grep http_v3`; browsers only use HTTP/3 with a CA-signed certificate |
| Installer aborts on port 443 | `ss -ltnp 'sport = :443'` |
| MariaDB will not start | `journalctl -u mariadb -n 100`; the installer refuses MySQL on purpose |
| `fail2ban-client status sshd` reports no jail | `systemctl status fail2ban`, then `journalctl -u fail2ban -n 100`; if the log says the ban action cannot start, install the firewall tool the distribution's `banaction` needs (`command -v nft \|\| command -v iptables`; `apt-get install -y nftables`) and re-run `sudo bash install.sh --update` |
| `The panel did not answer on https://127.0.0.1:8443/` and `panel-error.log` is empty | Nothing is bound and the vhost was never read. `ss -ltn 'sport = :8443'`, `nginx -T \| grep 8443` and compare `/etc/nginx/sites-enabled` with `/etc/nginx/conf.d`: the nginx.org package includes `conf.d` only. Re-running the installer links the vhost into the directory the installed `nginx.conf` actually includes and fails unless `nginx -T` contains the listener |
| `'allowipv6' not defined in 'Definition'` from fail2ban | The option only exists as a comment in the package's `fail2ban.conf`; `/etc/fail2ban/fail2ban.local` now sets it. If it still appears, confirm that file exists (`ls -l /etc/fail2ban/fail2ban.local`) and re-run `sudo bash install.sh --update` |
| `chronyc tracking` says `Leap status: Not synchronised` | Wait for the first poll, then `systemctl status chrony`; check that UDP 123 outbound is allowed |

## Harmless installer output

These lines look alarming and are not errors. No action is required.

| Output | Why it appears |
| --- | --- |
| `Creating config file /etc/chrony/chrony.keys with new version` | The chrony package's own maintainer script generates a fresh NTP key file on first install. Expected on every fresh host. |
| `dpkg-statoverride: warning: --update given but /var/log/chrony does not exist` | chrony's maintainer script calls `dpkg-statoverride --update` for a directory that only exists when chrony is configured to write its own statistics files. OpenHosting leaves the default (log to the journal), so the directory is never created and the call is a no-op. |
| `SyntaxWarning: invalid escape sequence '\w'` / `'\d'` blocks attributed to `/usr/lib/python3/dist-packages/fail2ban/tests/...` | From Python 3.12 on, the interpreter warns when it byte-compiles upstream fail2ban's *shipped test suite*. Those modules are never imported by the daemon and cannot be influenced by `install.sh`; the message is cosmetic and upstream's to fix. |

Genuine failures are reported as `[fail]` lines and the installer exits non-zero;
`[warn]` lines do not abort the run (for example a not-yet-synchronised clock).

