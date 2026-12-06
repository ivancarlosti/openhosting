# Testing

Everything runs in Docker; the host needs only Docker (and Compose).

## Local stack

```bash
docker compose -f docker/docker-compose.yml up -d --build
docker compose -f docker/docker-compose.yml exec app composer check
```

Services: `app` (PHP 8.5 CLI), `mariadb` (MariaDB 12.3), `valkey` (Valkey 9.2).
Ports: MariaDB `13306`, Valkey `16379`.

## Test suites

| Suite | Command | What it covers |
| --- | --- | --- |
| PHP unit | `composer test` | Domain validation, vhost rendering (PHP/static/proxy/WordPress), site provisioning for all six types, PHP version switches and rollback, database credential encryption, cron parsing/rendering, `.env` parsing, engine gate, migration runner, panel routing, database/TLS/cron panel actions, authentication, sessions |
| Static analysis | `composer analyse` | PHPStan level 8 on `src/` |
| Code style | `composer cs` | PHP-CS-Fixer, PSR-12 plus strict types |
| Installer | `docker run --rm -v "$PWD:/mnt" -w /mnt bats/bats:latest tests/installer` | Installer library functions, HTTP/3 detection, vhost invariants |
| Shell lint | `docker run --rm -v "$PWD:/mnt" koalaman/shellcheck:stable /mnt/install.sh` | ShellCheck at default severity |
| Workflows | `docker run --rm -v "$PWD:/repo" -w /repo rhysd/actionlint:latest` | actionlint |

`composer check` runs style, analysis and unit tests in that order.

## Panel and authentication tests

The web side needs no browser and no MariaDB: the front controller takes a
method, a URI and a `$_POST`-shaped array, and returns a `PanelResponse`.

| Test | Covers |
| --- | --- |
| `FrontControllerTest` | `/` redirects to `/setup` (no account) or `/login`; the sign-in form renders with a CSRF token; a correct password stores the session and `303`s to `/`; a wrong one answers `401` with the generic message; a missing token answers `400`; five failures answer `429`; `/setup` creates the first admin, rejects weak or mismatched passwords (`422`) and `404`s afterwards; `/logout` needs the token and destroys the session; `/health` is public JSON; unknown paths `404`; `DELETE /` and `GET /logout` answer `405` + `Allow`; a `null` `AuthService` (database down) answers `503` while `/health` stays `200` |
| `SiteControllerTest` | `/sites` list (ordering, empty state), the six-type chooser, the PHP and static create forms, `201` create with the password rendered once, the exact `ohctl` argv and the password on stdin, `--no-http3`, validation failures (`422`), CSRF `400`, CLI failure `502`, timeout `124` and "sudo refused" messages, detail page, `404`, update + `303` flash, suspend/resume, database create/delete, certificate request and cron add/delete argv, delete with and without `--delete-site-user`, the shared-account guard, and `GET` rejected (`405`) on every action route |
| `AuthServiceTest` | failure counter, `401`-equivalent result, five failures → 15-minute lock, correct password refused while locked, recovery after the lock, an expired lock starting a fresh window, unknown/disabled accounts, legacy bcrypt hash rehashed on sign-in, first-admin creation, TOTP-required first factor, correct/wrong TOTP and encrypted secret |
| `TotpTest` | RFC 6238 SHA-1 vectors, ±1-step window, base32 round-trip and `otpauth://` URI |
| `SqliteMigrationsTest` | the SQLite panel schema migrates and `SiteRepository`/`PanelConfig` work on it |
| `SessionTest` | 2-hour idle and 12-hour absolute timeouts, the 30-minute id rotation, id regeneration at sign-in, flash messages, pending TOTP expiry, `expiresAt()` |
| `SessionStoreTest` (SQLite) | insert then update without a duplicate key, `user_id`/`ip`/`user_agent` binding, `validateId`, `updateTimestamp`, garbage collection |
| `UserRepositoryTest` (SQLite) | create/find by id, username and e-mail, UTC lock timestamps, reset on success, hash update, duplicate rejection |
| `CsrfTest`, `PasswordPolicyTest`, `AccountValidatorTest`, `PanelStatusTest` | token comparison, password/username/role rules, the status object the views render |

The SQLite tests skip themselves when `pdo_sqlite` is missing; CI has it. They
exist because the repository deliberately avoids MySQL-only SQL - which is also
why `docs/authentication.md` records the one thing SQLite cannot catch: MariaDB
with `PDO::ATTR_EMULATE_PREPARES => false` rejects a named parameter used twice
in one statement (`HY093`), so the login lookup uses two placeholders.

## Installer tests

`tests/installer/install.bats` sources `install.sh` with
`OPENHOSTING_LIB_ONLY=1`, so no system change happens:

- `validate_db_engine` accepts MariaDB 12.x and rejects MySQL, MariaDB 10/11 and
  unknown values
- `php_versions` is exactly `8.2 … 8.6`
- `resolve_nginx_source` prefers a distribution nginx that has
  `--with-http_v3_module` and falls back to nginx.org otherwise
- `resolve_valkey_source` prefers the distribution package and falls back to a
  source build
- rendered nginx globals declare `listen 443 quic … reuseport` exactly once and
  enable `http2`, `http3` and `Alt-Svc`
- rendered panel vhosts contain neither `quic` nor `reuseport`
- the dashboard-domain paths (`/etc/openhosting/ssl/sites`,
  `/var/lib/openhosting/acme`) and the `certbot` base package are present
- the rendered fail2ban jail contains `[sshd]`, `enabled = true`, the journald
  backend and the thresholds, contains **no** `journalmatch` directive (the
  filter default is an OR and must not be narrowed) and no unsubstituted
  `%(…)s`; `port` follows `sshd -T` and `sshd_port` falls back to `22`
- the dashboard jail (`[openhosting-panel]`) reads
  `panel-access.log`, pins `backend = auto` (a file log must not inherit the
  journald backend), keeps `maxretry = 10` and deduplicates `port` (`443` does
  not appear twice when the panel runs on 443); `fail2ban.local` defines
  `allowipv6 = auto`; the filter's `failregex` matches `POST` + `401`/`429` and
  not a `GET` scan
- `configure_fail2ban` creates the access log first, validates with
  `fail2ban-client -t`, waits for `fail2ban-client ping`, requires **both**
  `fail2ban-client status sshd` and `status openhosting-panel` (it fails, with
  the daemon's journal and `/var/log/fail2ban.log`, instead of warning) and is
  wired into both `run_install` and `run_update`
- `fail2ban_banaction`/`fail2ban_ban_tool` read `banaction` from `jail.conf` and
  `assert_fail2ban_banaction` dies with the exact `apt-get install -y nft`
  command when the binary is missing
- `nginx_enabled_dir` returns `sites-enabled` for the Debian/Ubuntu
  `nginx.conf` and `conf.d` for the nginx.org one (and for a commented-out
  include or an unreadable file); `configure_nginx` links the vhost into the
  detected directory and fails when `nginx -T` has no
  `listen <port> ssl;`
- `verify_installation` retries the HTTPS probe before failing, stops as soon as
  nginx answers, and calls `describe_panel_endpoint` (`ss`, `nginx -T`, the
  enabled directory, the socket owner, the log tail) when it never does
- `nginx_worker_account` reads `user <name> <group>;` from `nginx.conf`, takes
  the primary group when only a user is named, falls back to the
  `--user=`/`--group=` build flags when the directive is missing or commented
  out, and never returns a name the host has no account for (the stubs make the
  result independent of the test host's `/etc/passwd`)
- `configure_panel_fpm` writes those names into `listen.owner`/`listen.group`
  and no longer hard-codes `www-data` (correct only for the distribution nginx,
  not for the nginx.org build that replaces it), then calls
  `assert_panel_socket_access`
- `assert_panel_socket_access` waits for the socket, is a no-op with a log line
  in `--dry-run` and dies after the wait with the socket diagnostics
- `describe_panel_socket` prints the socket and `/run/php` ownership next to the
  account nginx workers run as, and `verify_installation` calls it on
  `502`/`503`/`504` without failing (nginx answered; the panel is up)
- `configure_logrotate` rotates only `panel-access.log`/`panel-error.log`, keeps
  8 weeks and signals nginx with `kill -USR1` instead of `copytruncate`
- `ensure_panel_access_log` creates the file `root:adm 0640` that a missing
  `logpath` would kill fail2ban for
- `python3-systemd`, `python3-pyinotify`, `nftables` and `iptables` are part of
  the base packages (fail2ban only *Recommends* the last three) and chrony is
  enabled
- `assert_time_sync` warns (without failing) on a missing `chronyc` and on a
  clock that is not synchronised
- `reload_or_start` reloads a running unit, starts a stopped one (the
  `nginx.service is not active, cannot reload` regression), dies with the unit
  journal when the start fails, and only logs in `--dry-run`
- `configure_nginx` never contains a bare `systemctl reload nginx`, and
  `install_nginx` enables nginx and starts it through `reload_or_start` instead
  of trusting apt's package auto-start
- `--panel-port`, `--dry-run`, `--no-swap` and friends are parsed correctly
- the panel vhost and `resources/vhosts/panel/domain.tpl` both carry the CSP,
  the `fastcgi_param HTTP_PROXY ""` guard and the `favicon.ico` location
- `assert_release_has_front_controller` refuses a release without
  `public/index.php` and warns when the stylesheet is missing;
  `assert_panel_front_controller` accepts the checked-in front controller
- `deploy_panel` calls `write_ohctl_wrapper` instead of copying `bin/ohctl`, and
  the generated shim `exec`s `/opt/openhosting/current/bin/<name>` with
  `php${OH_PHP_CLI}`; `bin/ohctl` falls back to
  `/opt/openhosting/current/vendor/autoload.php`
- the progress bar maths (`progress_percent`, `progress_split`, `progress_bar`)
  is pure and tested, the bar renders ASCII only when stderr is not a terminal,
  `progress_glyphs` picks `█/░` only in a UTF-8 locale, `step` never counts past
  the declared total, and the declared totals match the number of `step` calls
  in `install.sh`

## Site provisioning tests

`tests/Unit/SiteProvisionerTest.php`, `LinuxUserTest.php`, `PhpFpmTest.php` and
`PortAllocatorTest.php` drive the whole `ohctl` site lifecycle
(`site:add:php`, `site:update:php`, `site:suspend`, `site:resume`, `site:delete`)
end to end against a recording
`CommandRunner` and temporary directories (`useradd`, `getent`, `chpasswd`,
`php-fpm`, `systemctl` and nginx are never executed):

- the account is created with `--create-home`, a 0700 home and a locked password
  unless one was supplied; the password reaches `chpasswd` on stdin only and no
  recorded command contains it
- an existing site account is reused (with the shared-uid warning), while a uid
  below 1000, a foreign home or a foreign primary group is refused
- `htdocs/<domain>/<root-directory>`, `logs`, `tmp` and `backups` are created and
  `chown -R`ed to the site user; SSH keys are appended once, 0600, and garbage is
  rejected
- the pool is rendered with `user`/`group` = site user, the loopback port, the
  document root and an `open_basedir` bounded to the home; `php-fpm -t` runs
  before the service reload and a rejected pool is deleted again
- the vhost points at the pool port, is symlinked into the enabled directory and
  confirmed through `nginx -T`
- a rejected vhost removes the pool, restores the previous vhost and symlink,
  reloads the old configuration and leaves a freshly created account in place
- a missing `php<version>-fpm` fails before anything is touched
- `site:update:php` rewrites the pool for the new version, removes the pool of
  the previous one, reloads only the new version and follows `--root-directory`;
  `--no-http3` leaves `http3 off;` and no `Alt-Svc` in the vhost
- a change nginx refuses restores the previous pool *contents*, the vhost and
  the enabled link, and reports the original failure
- `site:suspend` removes only the enabled symlink (vhost, pool, account and
  certificate stay), says "already suspended" the second time and puts the link
  back when `nginx -t` refuses; `site:resume` re-links and refuses when there is
  no vhost to enable
- `site:delete` removes the link, the vhost and the pool, keeps the account by
  default and runs `userdel --remove` only with `--delete-site-user`
- `LinuxUser::remove()` does nothing for an unknown account, refuses an account
  it would not adopt (uid below 1000) and only adds `--remove` when the home is
  meant to go; `isValidPublicKey()` accepts ed25519/rsa/ecdsa/sk keys and rejects
  text that merely looks like one
- ports skip both `sites.php_fpm_port` values and `ss -ltn` listeners, survive an
  unavailable `ss`, and fail with a clear message when the range is exhausted

`SiteProvisionerTypesTest` covers static, Node.js and Python provisioning: no
PHP pool for static, ACLs for the nginx worker, a rendered systemd unit and the
proxy vhost, `site:update:app` port/command/root changes, plus the proxy
URL/application command validators. `LinuxUserTest` also covers the
`.openhosting` metadata and database `.cnf` files that `ohsite` reads.
`CredentialCipherTest` proves database passwords round-trip, use a fresh nonce
and reject tampering or a changed `APP_KEY`. `CronExpressionTest` and
`CronManagerTest` cover the five-field matcher, cron file rendering as the site
user and rejection of unknown sites/invalid commands.

`TemplateTest` covers the shared `{{placeholder}}` engine: booleans render as
`true`/`false`, a missing variable names the template, and a value that smuggles
in another placeholder is rejected instead of reaching nginx.

## Dashboard domain tests

`tests/Unit/PanelDomainTest.php` drives the whole `ohctl panel:domain:set`
workflow against a recording `CommandRunner` and temporary directories, so nginx,
openssl and certbot are never executed:

- the vhost is rendered, enabled and confirmed via `nginx -T`
- a self-signed placeholder is written first and `Alt-Svc`/HSTS appear only after
  a certificate is installed
- `nginx -t` failure restores the previous vhost and fails the command
- builds without `http_v3` produce a vhost without QUIC listeners
- the certbot command carries `--webroot`, `--cert-name`, the e-mail and the
  deploy hook; renewal re-installs the lineage without re-issuing

The rendered vhosts are additionally validated with a real nginx during manual
testing:

```bash
docker run --rm nginx:mainline nginx -V 2>&1 | grep http_v3
```

## Continuous integration

`.github/workflows/ci.yml` runs shellcheck, actionlint, bats and
`composer check`. `codeql.yml` analyses the Actions workflows only: CodeQL has
no PHP support and the repository ships no JavaScript. `dependabot.yml` keeps
Composer, GitHub Actions and the Docker base image current.

Every job downloads the source archive with `curl` + `tar` instead of running
`actions/checkout`. This repository uses the SHA-256 object format, the git on
GitHub-hosted runners is built for SHA-1 only, and cloning therefore dies with
`fatal: mismatched algorithms: client sha1; server sha256` before the first step
(`fetch-depth: 0` only changes the error to `couldn't find remote ref <sha>`).
GitHub does not convert a repository back to SHA-1, so the archive from
`codeload.github.com` — which needs no git client — is the way in. The cost is a
checkout without `.git`: nothing under `src/`, `bin/` or `tests/` shells out to
git, so the suite is unaffected, but a step that needs history or `git describe`
would have to add it back.

## Panel smoke test without a VM

The whole sign-in flow can be driven against a real MariaDB and `php -S`, without
nginx and without root:

```bash
docker network create ohsmoke
docker run -d --name ohdb --network ohsmoke \
  -e MARIADB_ROOT_PASSWORD=rootpw -e MARIADB_DATABASE=openhosting \
  -e MARIADB_USER=openhosting -e MARIADB_PASSWORD=panelpw mariadb:12.3

cat >/tmp/ohsmoke.env <<'EOF'
APP_ENV=production
APP_KEY=smoke
DB_ENGINE=MARIADB_12.3
DB_HOST=ohdb
DB_PORT=3306
DB_DATABASE=openhosting
DB_USERNAME=openhosting
DB_PASSWORD=panelpw
OPENHOSTING_PANEL_PORT=8099
EOF

docker run --rm --network ohsmoke -v "$PWD:/app" -v /tmp/ohsmoke.env:/tmp/ohsmoke.env \
  -e OH_ENV_FILE=/tmp/ohsmoke.env -w /app openhosting/app:ci \
  php bin/ohctl db:migrate --force

docker run -d --name ohsmoke-app --network ohsmoke -p 8099:8099 \
  -v "$PWD:/app" -v /tmp/ohsmoke.env:/tmp/ohsmoke.env \
  -e OH_ENV_FILE=/tmp/ohsmoke.env -w /app openhosting/app:ci \
  php -S 0.0.0.0:8099 -t public

curl -s http://127.0.0.1:8099/health          # {"status":"ok",…,"database":"ok"}
curl -si http://127.0.0.1:8099/ | head -n1    # 302 -> /setup
curl -si http://127.0.0.1:8099/setup | grep -i set-cookie   # Secure; HttpOnly; SameSite=Lax
```

`curl -b "OHPANELID=<sid>"` is needed for the follow-up requests: the cookie is
`Secure`, so curl's cookie jar will not send it back over plain HTTP. The flow to
walk is `POST /setup` → `303 /` → `GET /` (`Signed in as admin`) → `POST /logout`
→ `302 /login`, then five wrong passwords for the `429` lockout. This is the test
that caught the `HY093` parameter-reuse bug that SQLite hides.

## Manual smoke tests on a VM

```bash
sudo bash install.sh --dry-run --verbose     # no changes
sudo bash install.sh                         # install
sudo bash install.sh --update                # idempotent update
sudo ohctl db:migrate                        # expect: schema is up to date
sudo ohctl site:render --domain=example.com --root=/home/example-com/htdocs/example.com --php=8.6
sudo ohctl site:add:php --domain=site1.example.com --ssh-key=/root/site1.pub
getent passwd site1-example-com             # uid >= 1000, home /home/site1-example-com
stat -c '%a %U %n' /home/site1-example-com  # 700 site1-example-com
sudo -u site1-example-com ls /home | head  # permission denied for other homes
curl -kI https://site1.example.com/         # served by its own pool
ls /etc/php/*/fpm/pool.d/site1.example.com.conf
nginx -t
curl -kI https://127.0.0.1:8443/
ls -l /run/php/openhosting.sock                  # owner == the nginx worker account
ps -o user= -C nginx | sort -u                   # nginx: the socket owner above
sudo -u nginx test -w /run/php/openhosting.sock && echo socket ok
```

### Fail2ban and the clock

```bash
sudo fail2ban-client -t                     # expect: configuration test is successful
sudo cat /etc/fail2ban/jail.local           # backend = systemd, [sshd] + [openhosting-panel]
sudo cat /etc/fail2ban/fail2ban.local       # allowipv6 = auto: no "not defined" warning
sudo fail2ban-client status sshd            # jail active, backend/journald
sudo fail2ban-client status openhosting-panel  # jail active, logpath panel-access.log
sudo python3 -c 'import systemd.journal'    # journald backend available
command -v nft || command -v iptables       # the ban action needs one of them
sudo chronyc tracking | grep 'Leap status'  # expect: Normal
```

Replaying the panel filter against the live log needs no attacker:

```bash
sudo fail2ban-regex /var/log/openhosting/panel-access.log \
  /etc/fail2ban/filter.d/openhosting-panel.conf   # expect: Lines: N, matched: N (or 0)
sudo fail2ban-client get openhosting-panel banned # expect: empty list on a clean host
```

Prove the jail actually bans, from a **second** host (never ban yourself):

```bash
for i in $(seq 1 6); do ssh -o PreferredAuthentications=password \
  -o PubkeyAuthentication=no baduser@<server> ; done
sudo fail2ban-client get sshd banned        # the attacker IP appears
sudo fail2ban-client set sshd unbanip <ip>  # clean up
```

On Debian 13 and Ubuntu 26.04 (OpenSSH 9.8 and newer) pre-authentication
failures are logged by `sshd-session` rather than `sshd`. Verify that the jail
still counts them with `sudo fail2ban-client status sshd` (`Currently failed` /
`Total failed` increase). If they stay at zero, the `sshd` filter needs
`_COMM=sshd-session` added to its `journalmatch`.
