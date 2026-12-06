# Security model

## Privilege separation

The panel is a normal web application running as the unprivileged `openhosting`
user. It cannot call `systemctl`, edit `/etc/nginx` or create Linux users
directly. Privileged work goes through `ohctl`, which is the only command
allowlisted in `/etc/sudoers.d/openhosting`:

```
Cmnd_Alias OPENHOSTING_CTL = /usr/local/bin/ohctl
Defaults:openhosting !requiretty
openhosting ALL=(root) NOPASSWD: OPENHOSTING_CTL
```

The file is validated with `visudo -cf` during installation.

### The panel-to-root surface

The panel's privileged capability is the `/sites` screens and their database,
TLS and cron cards. They map onto `site:add:*`, `site:update:php`,
`site:suspend`, `site:resume`, `site:delete`, `db:add`, `db:delete`,
`site:ssl:install`, `cron:add` and `cron:delete` — nothing else.
`src/System/SudoOhctl` is the single place that runs `sudo`:

```
/usr/bin/sudo -n -- /usr/local/bin/ohctl site:suspend --domain=example.com
```

- **argv only.** Symfony Process is called with an argument array, so no value
  ever reaches a shell: a domain containing `;` or `$()` is a validation error,
  not a second command.
- **Allowlisted command shape.** The command slot must match
  `^[a-z0-9]+(?::[a-z0-9-]+)+$` (`area:verb`), so a controller cannot pass an
  option, a path or an absolute binary where the command belongs.
- **`-n`.** Without it a missing or broken sudoers entry leaves the request
  waiting for a password on a stdin nobody can type into, until FastCGI kills
  it. With it, sudo answers `sudo: a password is required` immediately and the
  panel says to check `/etc/sudoers.d/openhosting`.
- **240 s timeout**, below the panel pool's `fastcgi_read_timeout`. Exit `124`
  is rendered as "it may be half done: check `nginx -t`, the php-fpm pools and
  the site user" — a timed-out provisioning is never reported as success.
- **Stdin only** for the site-user and database passwords: the panel passes
  `--site-user-password-stdin`/`--password-stdin` and writes
  `password + "\n"` to the process's stdin, so the value never appears in
  `/proc/<pid>/cmdline`. Site-user passwords are never stored; database
  passwords are stored encrypted with AES-256-GCM under `APP_KEY`.
- **Per-site cron jobs** always run as the site's Linux account, never root, and
  the generated `/etc/cron.d` file name contains no dot.
- **Role gate and CSRF.** Every `/sites` route requires a signed-in `admin` or
  `site-manager` (a `user` gets `403`), and every mutation requires the session's
  CSRF token (`400` otherwise). Reads and writes are separated by method: the
  action URLs only exist for `POST`.
- **Destructive actions.** Deleting a site needs the domain typed into a
  confirmation field; the panel then calls `site:delete --force`, and
  `--delete-site-user` only when the checkbox was set. Both the panel and the CLI
  refuse that option while the account still owns another site, because the home
  directory is the account's, not the site's.

## Argument handling

`ohctl` never builds shell command strings. Every external command is executed
from an argument array (Symfony Process with `Process::fromShellCommandArray()`),
and every user-supplied value passes through `DomainValidator`:

- domains: lowercase DNS labels, 2+ labels, no IP addresses, no shell
  metacharacters
- site users: `^[a-z][a-z0-9-]*[a-z0-9]$`, 3–32 characters, reserved names
  (`root`, `www-data`, `openhosting`, …) rejected
- database names: `^[A-Za-z0-9_]{1,64}$`
- PHP versions: exactly `8.2`, `8.3`, `8.4`, `8.5`, `8.6`
- root directories: exactly one path segment, so the document root cannot be
  pointed at `/etc`
- site-user passwords: at least 12 characters, letters mixed with digits or
  symbols, no control characters and no colon (it would corrupt the
  `chpasswd` record), and never containing the account name

A site-user password is handed to `chpasswd` on **stdin**: it never appears in
`argv` (readable through `/proc/<pid>/cmdline`), in the environment or in a log
line. `--site-user-password` exists for scripted installs but warns, because a
password in `argv` is visible to every local user while the command runs.

Tests in `tests/Unit/DomainValidatorTest.php` cover injection attempts
(`example.com;rm -rf /`, backticks in database names, absolute paths).

## Per-site Linux users

Every site gets its own account, the CloudPanel model: the pool of the site runs
as that account, its home is `0700`, and `open_basedir` keeps PHP inside
`/home/<site-user>`. One compromise therefore reaches one site instead of the
whole server, and `open_basedir` alone would not do it: a shared pool user still
writes files as whoever the pool says.

Accounts are created, never "fixed". Before a site is attached to an existing
account, `LinuxUser::assertUsable()` requires uid ≥ 1000, a primary group with
the account's own name and a home exactly `/home/<site-user>`. `root`, `www-data`
or a service account is refused with an error instead of being adopted - a panel
that adopts an account is a panel that escalates privileges.

Reuse is allowed, because CloudPanel allows it too, but it weakens the boundary:
two sites on one uid can read each other's files. `site:add:php` says so when it
reuses an account, and each site still gets its own pool, port and document root
(the pool file is named after the domain, not after the account).

Without `--site-user-password` or `--ssh-key` the account is created **locked**
(`usermod --lock`), which is the default: a site that needs no shell access has
no password to guess. `--ssh-key` accepts a key or a file with keys and appends
only to `~/.ssh/authorized_keys` (0600, owned by the site user).

## Authentication

- Passwords hashed with argon2id (`PASSWORD_ARGON2ID`, bcrypt when the PHP build
  has no argon2). A legacy bcrypt hash keeps working and is rehashed to argon2id
  on the next successful sign-in.
- Password policy: at least 12 characters, letters mixed with digits or symbols,
  never equal to the username or e-mail address (`PasswordPolicy`).
- Account lockout after 5 failed attempts for 15 minutes, stored in
  `users.failed_login_attempts` / `users.locked_until`, so it survives restarts
  and cannot be reset from the login form (`ohctl user:create` is the recovery
  path). Every failure and lockout is written to `events`.
- A failed sign-in answers the same thing for "no such user", "wrong password"
  and "disabled account", and `/login` costs the same CPU either way (verification
  against a throw-away hash), so the form cannot be used to enumerate accounts.
- Sessions stored in the MariaDB `sessions` table (`SessionStore` as a
  `SessionHandlerInterface`), with `user_id`, `ip_address` and `user_agent`
  captured for future "signed in from" screens. PHP's strict mode is on and the
  handler implements `SessionUpdateTimestampHandlerInterface` (`validateId`), so
  an unknown id is refused instead of adopted (no session fixation).
- The id is regenerated at sign-in and every 30 minutes afterwards; 2 hours of
  idleness or 12 hours since sign-in end the session, whichever comes first.
- Cookies: `OHPANELID`, `HttpOnly`, `Secure`, `SameSite=Lax`, `path=/`, no
  `Domain`, no `lifetime` (a browser-session cookie).
- Every state-changing request (`POST /login`, `/setup`, `/logout`) requires the
  session's CSRF token (`Csrf`, `hash_equals`), and the panel sends
  `Content-Security-Policy: default-src 'none'; style-src 'self'; …` with
  `X-Frame-Options: DENY` and `Cache-Control: no-store`.
- Per-IP throttling is the fail2ban dashboard jail (`POST` + `401/403/429`), not
  Valkey: see `plans/2026-12-05-fail2ban-jails-and-panel-endpoint.md`. A
  Valkey-backed limiter is deferred until a Redis client is a real dependency.
- TOTP 2FA is implemented: the secret is encrypted with `APP_KEY` (AES-256-GCM),
  verification is RFC 6238 SHA-1 with a ±1-step window, a first-factor success
  only stores a five-minute pending id, and TOTP failures share the password
  lockout. Recovery is `ohctl user:2fa:disable` as root.

## Secrets

| Secret | Location | Permissions |
| --- | --- | --- |
| MariaDB root | `/etc/openhosting/secrets/db-root.cnf` | 0600 root |
| Panel database user | `/etc/openhosting/secrets/db-panel.cnf` | 0600 root |
| Panel `.env` | `/opt/openhosting/shared/.env` | 0640 root:openhosting |
| Panel SQLite metadata | `/opt/openhosting/shared/panel.sqlite` | 0600 openhosting (WAL sidecars in the same directory) |
| Site metadata / DB `.cnf` | `/home/<site-user>/.openhosting/` | 0700 dir, 0600 files, owned by the site user |
| Panel TLS key | `/etc/openhosting/ssl/panel.key` | 0600 root |
| Site TLS keys | `/etc/openhosting/ssl/sites/<domain>.key` | 0600 root |
| ACME webroot | `/var/lib/openhosting/acme` | 0755 root (write: none for the panel) |

The panel can read `.env` but not write it, so a compromised panel cannot
persist changes by editing its own configuration.

## Certificates

- certbot is the only ACME client, always with `--webroot` into
  `/var/lib/openhosting/acme`. The challenge directory is served by nginx over
  plain HTTP, so no nginx plugin and no downtime is involved.
- `/etc/letsencrypt` is certbot's private state: nginx never reads it. The deploy
  hook `ohctl panel:domain:sync-certificate` copies the renewed files into
  `/etc/openhosting/ssl/sites` (0600 key) and reloads nginx, so a renewal cannot
  leave the expired certificate in use.
- A domain without a certificate gets a 1-day self-signed placeholder so nginx
  can load the vhost; `Alt-Svc` and HSTS stay commented out until
  `CertificateStore::isTrusted()` reports a CA-signed certificate.
- The ACME account e-mail and the dashboard domain live in the `settings` table;
  every value that reaches certbot passed through `DomainValidator`/
  `EmailValidator` first, and commands are always executed from argument arrays.

## Host hardening

- UFW enabled with SSH, 80/tcp, 443/tcp, 443/udp and the panel port only.
- fail2ban runs an `sshd` jail on the **journald** backend. The installer
  writes the jail itself, to `/etc/fail2ban/jail.local` (0644, marked as managed
  by OpenHosting, rewritten on every install and `--update`):

  ```ini
  [DEFAULT]
  backend = systemd
  bantime = 1h
  findtime = 10m
  maxretry = 5
  bantime.increment = true
  ignoreip = 127.0.0.1/8 ::1

  [sshd]
  enabled = true
  port = 22
  ```

  `port` is the value reported by `sshd -T`, so a non-default SSH port is
  covered. `backend = systemd` is explicit because `backend = auto` is only safe
  where a file-based log exists: fail2ban merely *Recommends*
  `python3-pyinotify`, the installer uses `--no-install-recommends`, and this
  installation writes no `/var/log/auth.log` (there is no rsyslog). Without the
  journald backend the jail loads and then finds nothing to read, so the host
  looks protected while it is not — which is why the installer also installs
  `python3-systemd`. `journalmatch` is deliberately left at the filter default
  (`_SYSTEMD_UNIT=sshd.service + _COMM=sshd`): `+` is a logical OR, so
  `_COMM=sshd` still matches distributions that name the unit `ssh.service`. The
  ban action is left at the distribution default (`nftables` on Ubuntu,
  `iptables-multiport` on Debian), so fail2ban inserts its own table and never
  depends on UFW being queried.
- The dashboard has its own jail, because the panel is reachable both on
  `:8443` and, after `ohctl panel:domain:set`, on its custom domain. Both vhosts
  write the same `/var/log/openhosting/panel-access.log`, so one file-based jail
  covers both entry points:

  ```ini
  [openhosting-panel]
  enabled = true
  backend = auto
  filter = openhosting-panel
  logpath = /var/log/openhosting/panel-access.log
  port = 80,443,8443
  maxretry = 10
  findtime = 10m
  ```

  `backend = auto` (with `python3-pyinotify` installed it uses inotify) is set
  explicitly because `[DEFAULT]` pins `systemd`, which would make fail2ban read
  the journal instead of the access log. The filter
  (`/etc/fail2ban/filter.d/openhosting-panel.conf`) needs no knowledge of the
  panel's routes:

  ```ini
  [Definition]
  failregex = ^<HOST> - \S+ \[[^\]]*\] "POST [^"]* HTTP/[0-9.]+" (?:401|403|429)
  ```

  A `POST` answered with 401 is a rejected login, 403 a rejected authorisation
  and 429 the panel's own rate limiter; `GET`/`HEAD` scanning noise never counts.
  `bantime` and `ignoreip` are inherited from `[DEFAULT]`, so the loopback stays
  exempt — the installer's own `curl` probe cannot ban the host. The log is
  created `root:adm 0640` before fail2ban restarts, because a jail whose
  `logpath` is missing takes the whole daemon down. It is rotated by
  `/etc/logrotate.d/openhosting` (weekly, 8 kept) with `kill -USR1 nginx` rather
  than `copytruncate`: nginx keeps writing at the old offset under
  `copytruncate`, which would leave a NUL-padded file for the jail to parse.
- If the dashboard is reached through a CDN or a reverse proxy, nginx records
  the **proxy** as `$remote_addr` and the jail would ban it. Add the proxy
  addresses to `ignoreip` (or move the filter to `X-Forwarded-For`) before
  enabling the domain.
- `allowipv6` is not defined in the shipped `fail2ban.conf` (it only appears
  there as a comment), which is why the daemon warns
  `'allowipv6' not defined in 'Definition'`. The installer writes
  `/etc/fail2ban/fail2ban.local` with `[DEFAULT] allowipv6 = auto` instead of
  editing a package conffile, so the setting survives upgrades.
- fail2ban's packaging makes the firewall tool a *Recommends*
  (`nftables | iptables`) as well, so `--no-install-recommends` used to leave the
  host without one: the ban action could not start, the jails failed to load and
  the daemon shut itself down while Ubuntu's SysV unit still reported `active`.
  The installer now installs `nftables`, `iptables` and `python3-pyinotify`
  explicitly and checks the configured `banaction` in `jail.conf` before
  restarting, naming the exact `apt-get install` command when the binary is
  missing.
- Verification is honest about what fail2ban does: the installer waits for
  `fail2ban-client ping` (not `systemctl is-active`, which lies on Ubuntu) and
  **fails** the run when `fail2ban-client status sshd` or
  `status openhosting-panel` does not report a jail, after dumping
  `systemctl status fail2ban`, the journal and `/var/log/fail2ban.log`.
- chrony is enabled with `systemctl enable --now` and the clock is checked
  (`chronyc tracking`, `Leap status: Normal`) at the end of the install; a wrong
  clock would break TLS validation, ACME and the cron schedule.
- MariaDB bound to `127.0.0.1`, anonymous users removed, `local_infile=0`.
- MariaDB runs with `skip-name-resolve`, so a TCP connection from the loopback
  address is matched as host `127.0.0.1` and is never resolved to `localhost`.
  Every database account the panel uses is therefore granted for both
  `'localhost'` (unix socket) and `'127.0.0.1'` (the TCP connection PDO opens);
  the installer re-asserts them on every run.
- Valkey bound to loopback with `protected-mode yes`.
- Panel nginx vhost sends `X-Frame-Options`, `X-Content-Type-Options`,
  `Referrer-Policy` and denies access to dotfiles.
- The panel PHP-FPM pool runs with `open_basedir` limited to
  `/opt/openhosting`, `/home/openhosting`, `/tmp` and `/usr/share/php`.

## Audit

Every privileged action writes an `events` row: actor, type, severity, message,
JSON context and client IP. Destructive operations (site deletion, database
deletion, cron deletion, user deletion) require a typed confirmation or an
explicit `--force` in the CLI.

The panel records `site.add`, `site.update`, `site.suspend`, `site.resume` and
`site.delete` (`site.add.failed` as a `warning`) with `user_id` and the client
IP; the CLI writes its own row for the same operation, so the audit trail
survives a panel that cannot reach the database.

## Reporting a vulnerability

Open a private security advisory on the repository. Do not open a public issue
for privilege escalation, authentication bypass or injection findings.
