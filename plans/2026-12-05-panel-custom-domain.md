# Dashboard on a custom domain

## Context

The panel is installed on `https://<hostname>:8443` with a self-signed
certificate, so every administrator clicks through a browser warning and types a
port. CloudPanel solves this with a hand-written shell script
(`dashboard-domain.sh`) that rewrites its panel vhost, has `clpctl`/certbot issue
a Let's Encrypt certificate and writes the new domain into its SQLite `config`
table. OpenHosting needs the same capability, but as a first-class part of
`ohctl` so the panel UI can call it later without shelling out to a script:

- the domain must be stored in the panel database (`settings`), because the UI
  reads it from there and a rewrite of nginx alone would leave the panel
  unaware;
- certificate issuance must be repeatable and must survive renewal;
- the generated vhost must obey the project-wide HTTP/3 invariants.

## Goal

`sudo ohctl panel:domain:set --domain=cp.example.com --email=admin@example.com`
serves the dashboard at `https://cp.example.com` with a trusted certificate,
HTTP/3 enabled, and records the domain so the panel knows about it.

## Steps

1. **Process layer** — `System\CommandRunner` interface with
   `System\SymfonyCommandRunner` (argument arrays only, never shell strings) and
   a `CommandResult` value object. This is the only place that spawns processes,
   which keeps the rest of the feature unit-testable.
2. **`Nginx\Nginx`** — `version()`, `hasHttp3Support()`, `test()`, `reload()`,
   `loadedConfiguration()` and `isServerNameLoaded()`. The last one verifies that
   `nginx -T` really includes the new `server_name`, which is the difference
   between a vhost that exists and a vhost that is served.
3. **`Certificate\CertificateStore`** — owns
   `/etc/openhosting/ssl/sites/<domain>.{crt,key}` (0600 key), the ACME webroot
   `/var/lib/openhosting/acme`, the self-signed placeholder generator and
   `inspect()` (issuer, subject, `notAfter`, `trusted`). `trusted` means
   "issuer differs from subject", so any public CA counts.
4. **`Certificate\AcmeClient`** — certbot with `--webroot`, `--cert-name`,
   `--non-interactive`, `--deploy-hook` pointing back at
   `ohctl panel:domain:sync-certificate --domain=<domain>`, and
   `--register-unsafely-without-email` when no address is given. certbot is
   installed on demand (`apt-get install -y certbot`) instead of being a hard
   installer dependency.
5. **`VhostRenderer::renderPanelDomain()`** plus
   `resources/vhosts/panel/domain.tpl`:
   - port 80 server: `location ^~ /.well-known/acme-challenge/` served from the
     webroot, everything else redirected to HTTPS;
   - port 443 server: panel document root, `php8.5` socket
     (`unix:/run/php/openhosting.sock`), `listen 443 quic` **without**
     `reuseport`, `alt-svc`/HSTS placeholders that only render with a trusted
     certificate.
6. **`Panel\PanelDomain`** — orchestration with rollback: placeholder
   certificate → render + symlink into `sites-enabled` → `nginx -t` (retry once
   with `http3 off` if the build lacks the module) → reload → verify in
   `nginx -T` → issue certificate → install → re-render with `Alt-Svc`/HSTS →
   reload. Any `nginx -t` failure restores the previous vhost file and symlink.
7. **`Panel\PanelConfig`** — `settings` keys `panel.domain`, `acme.email`,
   `panel.certificate.type|issuer|not_after` and an `events` audit row. The DB is
   best effort: an unreachable panel database prints a warning instead of
   aborting, so the domain can still be set from the shell.
8. **Commands** — `panel:domain:set`, `panel:domain:show`,
   `panel:domain:remove --force`, `panel:domain:sync-certificate` registered in
   `Console\Application`; the whole binary is already allowlisted in
   `/etc/sudoers.d/openhosting`, so no sudoers change is needed.
9. **Installer** — add `certbot` to the base packages and create
   `/etc/openhosting/ssl/sites` (0700) and the ACME webroot (0755) during
   installation.
10. **Tests** — unit tests with a recording `CommandRunner` fake (no root, no
    network): vhost rendering, version/HTTP3 detection, certbot argument
    construction, self-signed placeholder, `nginx -t` failure rollback, and
    `nginx -T` verification.

## Risks

| Risk | Mitigation |
| --- | --- |
| A missing certificate file makes nginx refuse to start | Self-signed placeholder is written before the vhost is enabled |
| `nginx -t` rejects the rendered vhost, leaving the box without a reloadable config | Previous file and symlink are restored, then `nginx -t` is re-run |
| Two servers claiming `listen 443 quic reuseport` break nginx | Template never emits `reuseport`; a unit test asserts it |
| HTTP/3 advertised over a self-signed certificate | `Alt-Svc` and HSTS are only rendered after `CertificateStore::trusted` turns true |
| certbot renewal writes to `/etc/letsencrypt` and nginx keeps serving the old file | Deploy hook re-installs the certificate and reloads nginx |
| Dashboard domain in nginx but not in the database (broken UI state) | `PanelConfig` is written before the success message and reported as a warning when the DB is unreachable |
| Certificate issuance fails (DNS not pointing here yet) | The command exits non-zero with certbot's message but keeps the working self-signed vhost; re-running retries only the certificate |
| An old dashboard domain is left behind after a change | `panel:domain:set` removes the previously configured vhost once the new one is live |
