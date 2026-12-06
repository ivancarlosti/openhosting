# OpenHosting

**OpenHosting** is a free, self-hosted server control panel — an equivalent of
CloudPanel CE, rebuilt around a deliberately narrow stack:

| Layer | Choice |
| --- | --- |
| Operating system | Debian 12/13, Ubuntu 22.04/24.04/26.04 (amd64/arm64, VMs and bare metal) |
| Web server | nginx with **HTTP/3 on by default** in every vhost template |
| PHP for sites | **8.2, 8.3, 8.4, 8.5, 8.6** (nothing older than the 8.2 line) |
| PHP for the panel/CLI | **8.5** |
| Site databases | **MariaDB 12.3 only** (MySQL is rejected at install time) |
| Panel metadata | **SQLite by default** (`/opt/openhosting/shared/panel.sqlite`), like CloudPanel; `--panel-db=mariadb` keeps the historical layout |
| Cache / object store | **Valkey** (Redis-compatible, no Redis packages) |
| Backups | **rclone only** |
| Not included | Varnish, PageSpeed, memcached, postfix, ProFTPD, MySQL |

## Site types

Every site gets its own Linux user, home directory, nginx vhost with HTTP/3,
and either a PHP-FPM pool, a systemd-supervised application or a static root:

| Type | Runtime |
| --- | --- |
| **PHP** | one PHP-FPM pool per site, running as the site user |
| **WordPress** | PHP plus WordPress hardening and an optional database |
| **Static** | nginx serves the files directly (ACLs let nginx read a 0700 home) |
| **Node.js** | systemd unit + nginx reverse proxy on a loopback port |
| **Python** | systemd unit + nginx reverse proxy on a loopback port |
| **Reverse proxy** | nginx proxies to any `http(s)` upstream |

## Management commands

```bash
# Sites
sudo ohctl site:add:php           --domain=example.com
sudo ohctl site:add:wordpress     --domain=blog.example.com --database
sudo ohctl site:add:static        --domain=www.example.com
sudo ohctl site:add:nodejs        --domain=app.example.com --app-command='/usr/local/bin/node index.js'
sudo ohctl site:add:python        --domain=api.example.com --app-command='/usr/bin/python3 app.py'
sudo ohctl site:add:reverse-proxy --domain=cdn.example.com --proxy-url=http://127.0.0.1:8080
sudo ohctl site:update:php        --domain=example.com --php=8.5
sudo ohctl site:suspend           --domain=example.com
sudo ohctl site:resume            --domain=example.com
sudo ohctl site:delete            --domain=example.com --force

# TLS
sudo ohctl site:ssl:install --domain=example.com --email=you@example.com
sudo ohctl site:ssl:show    --domain=example.com

# Databases
sudo ohctl db:add      --domain=example.com
sudo ohctl db:list     --domain=example.com
sudo ohctl db:password --name=example_com_db --user=example_com_db
sudo ohctl db:delete   --name=example_com_db --force

# Backups (rclone)
sudo ohctl backup:target:add --name=s3 --provider=s3 --remote=s3 --path=openhosting
sudo ohctl backup:test
sudo ohctl backup:run --site=example.com
sudo ohctl db:backup --all

# Cron and SSH keys
sudo ohctl cron:add --domain=example.com --schedule='0 4 * * *' --command='/usr/bin/php cron.php'
sudo ohctl sshkey:add --domain=example.com --key=/root/laptop.pub
sudo ohctl sshkey:list --domain=example.com

# Panel accounts, 2FA and site scoping
sudo ohctl user:list
sudo ohctl user:role --username=jane --role=site-manager
sudo ohctl user:site:assign --username=jane --domain=example.com
sudo ohctl user:site:list   --username=jane
printf '%s' "$OH_ADMIN_PASSWORD" | sudo ohctl user:create --username=jane --email=jane@example.com
sudo ohctl user:2fa:enable  --username=jane
sudo ohctl user:2fa:disable --username=jane --force

# Change a non-PHP site / edit a vhost
sudo ohctl site:update:app --domain=app.example.com --app-port=3100 --app-command='/usr/local/bin/node server.js'
sudo ohctl site:vhost:show --domain=app.example.com
sudo ohctl site:vhost:save --domain=app.example.com --file=app.example.com.conf

# Site-user CLI (runs as the site Linux account, not root)
sudo -u app-example-com ohtsite site:info
sudo -u app-example-com ohtsite db:list
sudo -u app-example-com ohtsite db:export --name=app_db --file=backups/app.sql
sudo -u app-example-com ohtsite log:show --domain=app.example.com --type=error
```

## Install

```bash
curl -sS https://raw.githubusercontent.com/ivancarlosti/openhosting/main/install.sh -o install.sh
# verify against the checksum published on the release page
sha256sum -c install.sh.sha256
sudo DB_ENGINE=MARIADB_12.3 bash install.sh
```

Then open `https://<server-ip>:8443` and create the first administrator in the
setup wizard. The installer ends by proving the panel answers: it checks
`public/index.php` on disk, `GET /health` (`"status":"ok"`) and `GET /login`
(the sign-in form renders) before it prints the URL.

### Create the first administrator from the command line

The setup wizard is the normal first-run path, but a headless install can create
the administrator without a browser. The password is read from **stdin** (never
from argv, which is visible in `/proc`):

```bash
printf '%s' "$OH_ADMIN_PASSWORD" | sudo ohctl user:create \
  --username=admin \
  --email=you@example.com \
  --role=admin
```

The same command adds a second administrator or recovers an account that is
locked out. If `/setup` has already created an account, it answers `404`; this
CLI command is the supported way to add or repair one. To sign in without a
one-time password, leave TOTP disabled; enable it later from the panel's
**2FA** page or with `sudo ohctl user:2fa:enable --username=admin`.

Serve the dashboard on a real hostname with a Let's Encrypt certificate:

```bash
sudo ohctl panel:domain:set --domain=cp.example.com --email=you@example.com
```

Upgrade an existing instance:

```bash
sudo bash install.sh --update
```

Installer flags: `--dry-run`, `--verbose`, `--no-swap`, `--panel-port=8443`,
`--panel-db=sqlite|mariadb`, `--nginx=auto|distro|nginx.org`,
`--valkey=auto|distro|source`.

New installations store the panel inventory (users, sites, sessions, settings,
events) in SQLite, so a MariaDB crash does not take the panel login down; only
the hosted site databases stay on MariaDB. An existing installation keeps its
current `PANEL_DB_ENGINE` unless it is changed explicitly.

The installer refuses to run inside containers (Docker/LXC/OpenVZ) because
OpenHosting manages system services, firewall rules and per-site Linux users.

## Documentation

- `docs/setup.md` — installation, upgrade and troubleshooting
- `docs/architecture.md` — components, directories, panel routing, data model
- `docs/authentication.md` — sign-in, sessions, lockout and account recovery
- `docs/cli.md` — `ohctl` and `ohsite` reference
- `docs/site-templates.md` — vhost templates and the HTTP/3 contract
- `docs/security.md` — privilege model, password/session rules, firewall, audit
- `docs/backups.md` — rclone targets, retention, restore
- `docs/testing.md` — Docker-based test workflow
- `plans/` — implementation plans

## Development

Everything runs in Docker — the host needs only Docker and Compose:

```bash
docker compose -f docker/docker-compose.yml up -d --build
docker compose -f docker/docker-compose.yml exec app composer check
```

## License

MIT
