# OpenHosting

**OpenHosting** is a free, self-hosted server control panel — an equivalent of
CloudPanel CE, rebuilt around a deliberately narrow stack:

| Layer | Choice |
| --- | --- |
| Operating system | Debian 13, Ubuntu 24.04, Ubuntu 26.04 (amd64/arm64, VMs and bare metal) |
| Web server | nginx with **HTTP/3 on by default** in every vhost template |
| PHP for sites | **8.2, 8.3, 8.4, 8.5, 8.6** (nothing older than the 8.2 line) |
| PHP for the panel/CLI | **8.5** |
| Database | **MariaDB 12.3 only** (MySQL is rejected at install time) |
| Cache / object store | **Valkey** (Redis-compatible, no Redis packages) |
| Backups | **rclone only** |
| Not included | Varnish, PageSpeed, memcached, postfix, ProFTPD, MySQL |

Site types: PHP, WordPress, static, Node.js, Python and reverse proxy.

## Install

```bash
curl -sS https://raw.githubusercontent.com/ivancarlosti/openhosting/main/install.sh -o install.sh
# verify against the checksum published on the release page
sha256sum -c install.sh.sha256
sudo DB_ENGINE=MARIADB_12.3 bash install.sh
```

Then open `https://<server-ip>:8443`, create the first administrator in the setup
wizard and sign in. The installer ends by proving the panel answers: it checks
`public/index.php` on disk, `GET /health` (`"status":"ok"`) and `GET /login`
(the sign-in form renders) before it prints the URL.

Serve the dashboard on a real hostname with a Let's Encrypt certificate:

```bash
sudo ohctl panel:domain:set --domain=cp.example.com --email=you@example.com
```

Add or recover an account without a browser (the password is read from stdin,
never argv):

```bash
printf '%s' "$OH_ADMIN_PASSWORD" | sudo ohctl user:create --username=jane --email=jane@example.com
```

Upgrade an existing instance:

```bash
sudo bash install.sh --update
```

Installer flags: `--dry-run`, `--verbose`, `--no-swap`, `--panel-port=8443`,
`--nginx=auto|distro|nginx.org`, `--valkey=auto|distro|source`.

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
