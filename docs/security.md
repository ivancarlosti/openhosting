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

Tests in `tests/Unit/DomainValidatorTest.php` cover injection attempts
(`example.com;rm -rf /`, backticks in database names, absolute paths).

## Authentication

- Passwords hashed with argon2id (`PASSWORD_ARGON2ID`).
- TOTP 2FA implemented locally (RFC 6238, SHA-1, 6 digits, 30-second step) and
  unit tested against the RFC test vectors.
- Login rate limiting per account and per IP, backed by Valkey.
- Account lockout after repeated failures (`users.locked_until`).
- Sessions stored in MariaDB, rotated on privilege change, `HttpOnly`,
  `Secure`, `SameSite=Lax`.
- Every state-changing request requires a CSRF token.

## Secrets

| Secret | Location | Permissions |
| --- | --- | --- |
| MariaDB root | `/etc/openhosting/secrets/db-root.cnf` | 0600 root |
| Panel database user | `/etc/openhosting/secrets/db-panel.cnf` | 0600 root |
| Panel `.env` | `/opt/openhosting/shared/.env` | 0640 root:openhosting |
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
- fail2ban enabled with an sshd jail.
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
deletion, user deletion) additionally require a typed domain or user name in the
UI and `--force` plus explicit `--dropDatabases` in the CLI.

## Reporting a vulnerability

Open a private security advisory on the repository. Do not open a public issue
for privilege escalation, authentication bypass or injection findings.
