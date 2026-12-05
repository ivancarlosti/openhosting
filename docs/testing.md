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
