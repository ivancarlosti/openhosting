# CLI reference (`ohctl`)

`ohctl` is the privileged OpenHosting CLI. It is the **only** command the panel
user may run through sudo, and every command validates its arguments before
touching the system.

```
sudo ohctl <command> [options]
```

## Implemented

### `db:migrate`

Applies pending SQL migrations from `database/migrations`.

```bash
sudo ohctl db:migrate            # lists pending migrations
sudo ohctl db:migrate --force    # applies them
```

Options: `--env-file=PATH`, `--migrations=DIR`.

The runner records a SHA-256 checksum per migration and refuses to re-run a
migration whose file changed; create a new migration instead.

### `site:render`

Renders a vhost from `resources/vhosts` without touching nginx — useful for
reviewing changes and for tests.

```bash
sudo ohctl site:render \
  --domain=example.com \
  --site-user=example-com \
  --root=/home/example-com/htdocs/example.com \
  --php=8.6 \
  --php-fpm-port=9001
```

Options: `--root-directory=public`, `--template=php/generic.tpl`, `--no-http3`.

### `panel:domain:set`

Serves the dashboard on a real hostname instead of `https://<hostname>:8443` and
issues its Let's Encrypt certificate — the OpenHosting equivalent of CloudPanel's
`dashboard-domain.sh`.

```bash
sudo ohctl panel:domain:set --domain=cp.example.com --email=admin@example.com
sudo ohctl panel:domain:set --domain=cp.example.com --no-acme   # vhost + self-signed only
```

Options: `--domain=` (required), `--email=`, `--no-acme`, `--env-file=PATH`.

What happens, in order:

1. a 1-day self-signed placeholder is written when the domain has no certificate
   yet, so nginx can load the vhost;
2. `resources/vhosts/panel/domain.tpl` is rendered to
   `/etc/nginx/sites-available/<domain>.conf` and enabled: port 80 keeps
   `/.well-known/acme-challenge/` reachable and redirects everything else, port
   443 serves the panel with `listen 443 quic` + `http2 on` + `http3 on`;
3. `nginx -t` gates the reload; a rejected vhost is restored to its previous
   contents and the command exits non-zero;
4. `nginx -T` is checked for the hostname, so "written" is not confused with
   "served";
5. certbot (installed on demand) requests the certificate over the webroot and
   `fullchain.pem`/`privkey.pem` are installed as
   `/etc/openhosting/ssl/sites/<domain>.{crt,key}` (key 0600);
6. the vhost is re-rendered so `Alt-Svc` and HSTS appear, `panel.domain`,
   `acme.email` and the certificate metadata are stored in `settings`, and an
   `events` row records the change.

Changing the domain removes the previously configured dashboard vhost once the
new one is live. If Let's Encrypt fails (DNS not pointing here yet, port 80
closed) the command reports certbot's message and the dashboard keeps working on
the placeholder certificate; re-running retries only the certificate.

Renewal is certbot's timer with the deploy hook
`ohctl panel:domain:sync-certificate --domain=<domain>`.

### `panel:domain:show`

Prints the stored domain, vhost path, whether it is enabled and loaded by nginx,
and the certificate issuer/expiry. Read-only; `--domain=` inspects a hostname that
is not stored.

### `panel:domain:remove`

```bash
sudo ohctl panel:domain:remove --force
```

Removes the vhost (or `--domain=<hostname>`) and clears `panel.domain`, so the
panel is reachable on its `:8443` listener again. Certificate files are kept.

### `panel:domain:sync-certificate`

certbot deploy-hook target (`--domain=` required). Installs the renewed
certificate, re-renders the vhost and reloads nginx. Idempotent, so running it by
hand is harmless.

## Planned (phase 2 and later)

Site lifecycle:

```bash
sudo ohctl site:add:php          --domain= --siteUser= --phpVersion= --rootDirectory=
sudo ohctl site:add:wordpress    --domain= --siteUser= --phpVersion= --dbName= --dbUser= --dbPassword=
sudo ohctl site:add:static       --domain= --siteUser=
sudo ohctl site:add:nodejs       --domain= --siteUser= --appPort=
sudo ohctl site:add:python       --domain= --siteUser= --appPort=
sudo ohctl site:add:reverse-proxy --domain= --siteUser= --reverseProxyUrl=
sudo ohctl site:delete           --domain= [--force] [--dropDatabases]
sudo ohctl site:set:http3        --domain= [--disable]
sudo ohctl site:set:php          --domain= --phpVersion=
```

Databases, certificates and backups:

```bash
sudo ohctl db:add:database --domain= --dbName= --dbUser= --dbPassword=
sudo ohctl db:delete       --name= [--force]
sudo ohctl db:backup       --all
sudo ohctl acme:install    --domain= --email=
sudo ohctl backup:run      [--site=] [--scheduled]
```

Users and instance:

```bash
sudo ohctl user:add    --userName= --email= --password= --role=
sudo ohctl user:delete --userName= [--force]
sudo ohctl instance:status
```

## Site user CLI

`ohsite` is the restricted companion binary for site users. Planned for phase 2:

```bash
ohsite site:info
ohsite db:export --name=db --file=dump.sql
ohsite db:import --name=db --file=dump.sql
ohsite log:show --domain= --type=access|error
```

## Exit codes

| Code | Meaning |
| --- | --- |
| 0 | Success |
| 1 | Validation or execution failure (message on stderr) |
| 2 | Invoked incorrectly (unknown command or option) |
