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
| PHP unit | `composer test` | Domain validation, vhost rendering, `.env` parsing, engine gate, migration runner |
| Static analysis | `composer analyse` | PHPStan level 8 on `src/` |
| Code style | `composer cs` | PHP-CS-Fixer, PSR-12 plus strict types |
| Installer | `docker run --rm -v "$PWD:/mnt" -w /mnt bats/bats:latest tests/installer` | Installer library functions, HTTP/3 detection, vhost invariants |
| Shell lint | `docker run --rm -v "$PWD:/mnt" koalaman/shellcheck:stable /mnt/install.sh` | ShellCheck at default severity |
| Workflows | `docker run --rm -v "$PWD:/repo" -w /repo rhysd/actionlint:latest` | actionlint |

`composer check` runs style, analysis and unit tests in that order.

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
- `configure_fail2ban` validates with `fail2ban-client -t`, restarts the service,
  checks `fail2ban-client status sshd` and is wired into both `run_install` and
  `run_update`
- `python3-systemd` is part of the base packages and chrony is enabled
- `assert_time_sync` warns (without failing) on a missing `chronyc` and on a
  clock that is not synchronised
- `reload_or_start` reloads a running unit, starts a stopped one (the
  `nginx.service is not active, cannot reload` regression), dies with the unit
  journal when the start fails, and only logs in `--dry-run`
- `configure_nginx` never contains a bare `systemctl reload nginx`, and
  `install_nginx` enables nginx and starts it through `reload_or_start` instead
  of trusting apt's package auto-start
- `--panel-port`, `--dry-run`, `--no-swap` and friends are parsed correctly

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
`composer check`. `codeql.yml` analyses the workflows and any shipped
JavaScript (CodeQL has no PHP support). `dependabot.yml` keeps Composer,
GitHub Actions and the Docker base image current.

## Manual smoke tests on a VM

```bash
sudo bash install.sh --dry-run --verbose     # no changes
sudo bash install.sh                         # install
sudo bash install.sh --update                # idempotent update
sudo ohctl db:migrate                        # expect: schema is up to date
sudo ohctl site:render --domain=example.com --site-user=example-com \
  --root=/home/example-com/htdocs/example.com --php=8.6
nginx -t
curl -kI https://127.0.0.1:8443/
```

### Fail2ban and the clock

```bash
sudo fail2ban-client -t                     # expect: configuration test is successful
sudo cat /etc/fail2ban/jail.local           # backend = systemd, [sshd] enabled
sudo fail2ban-client status sshd            # jail active, backend/journald
sudo python3 -c 'import systemd.journal'    # journald backend available
sudo chronyc tracking | grep 'Leap status'  # expect: Normal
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
