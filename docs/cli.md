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

### `site:add:php`

Creates one site: a Linux user, its home, a PHP-FPM pool that runs as that user,
and an nginx vhost that proxies to the pool. CloudPanel-compatible: the account
is derived from the domain unless `--site-user` names one.

```bash
# CloudPanel default: a new Linux user per site, no password (locked account)
sudo ohctl site:add:php --domain=example.com

# SFTP/SSH access: password on stdin (never in argv), plus an SSH key
printf '%s\n' "$SITE_PASSWORD" | sudo ohctl site:add:php --domain=example.com --site-user-password-stdin --ssh-key=/root/example.pub

# A second site for the same account, with an explicit PHP version and port
sudo ohctl site:add:php --domain=shop.example.com --site-user=example-com --php=8.5 --php-fpm-port=9101
```

Options: `--domain=` (required), `--site-user=`, `--site-user-password=`,
`--site-user-password-stdin`, `--ssh-key=` (repeatable, a key or a file with
keys), `--php=` (default `8.6`), `--root-directory=` (default `public`),
`--php-fpm-port=` (default: the first free port in 9100–9199), `--no-http3`,
`--env-file=PATH`.

What happens, in order:

1. the domain, the site user, the PHP version, the root directory and the port
   are validated (`--site-user` defaults to `DomainValidator::siteUserFromDomain()`);
2. `php<version>-fpm` and nginx must be installed, otherwise nothing is touched;
3. `useradd --create-home` creates `/home/<site-user>` (0700). An existing
   account is reused only when it is a real site account: uid ≥ 1000, its own
   primary group, home exactly `/home/<site-user>`. A password, if given, goes to
   `chpasswd` on **stdin**; without one the account is locked and `--ssh-key`
   is the way in;
4. `/home/<site-user>/{htdocs/<domain>/<root-directory>,logs,tmp,backups}` is
   created and `chown -R`ed to the site user;
5. `resources/fpm/pool.tpl` is rendered to
   `/etc/php/<version>/fpm/pool.d/<domain>.conf` with `user = <site-user>`,
   `listen = 127.0.0.1:<port>` and `open_basedir` bounded to the home; a rejected
   pool is deleted and `php-fpm -t` re-run before the error is reported;
6. a 1-day self-signed placeholder certificate is written when the domain has
   none, the vhost is rendered from `resources/vhosts/php/generic.tpl` and
   symlinked into the directory nginx actually includes, `nginx -t` gates the
   reload and `nginx -T` confirms the hostname is served;
7. `sites` (domain, site_user, php_version, root_directory, php_fpm_port,
   http3_enabled) and an `events` row are written; if the panel database is
   unreachable the site still works and the command warns.

The default is a fresh UID per site; `--site-user` reuses an existing site
account instead. Provisioning is idempotent: re-running with the same domain
rewrites the pool and the vhost, keeps the account and the files, and upserts
the `sites` row.

On any failure the pool is removed, the previous vhost and symlink are restored
and nginx is reloaded with the configuration it had before. A freshly created
account is left in place, so re-running continues instead of deleting a home.

### `site:update:php`

Changes the PHP version, the document root or the HTTP/3 setting of a site that
already exists — the same code path `site:add:php` uses, without recreating the
account or the files. The panel calls this for `/sites/<domain>/update`.

```bash
sudo ohctl site:update:php --domain=example.com --php=8.5
sudo ohctl site:update:php --domain=example.com --root-directory=web --no-http3
```

Options: `--domain=` (required), `--php=`, `--root-directory=`,
`--http3`/`--no-http3`, `--env-file=PATH`.

Omitted options keep the stored value; the row is read first, so the command
never guesses a PHP version, a port or a document root. The new pool and vhost
are rendered into temporary files, `php-fpm -t` and `nginx -t` gate the reload,
the pool of the **previous** PHP version is removed and the `sites` row is
written only after the reload succeeded. When nginx or php-fpm rejects the new
files, the previous pool *contents* and the vhost are restored and the command
fails. `--no-http3` drops `listen 443 quic`, `http2 on`-sibling `http3 on` and
`Alt-Svc` from the vhost, so a host without the QUIC module can keep serving
HTTP/2.

Nothing is changed when the requested settings already match; the command says so
and exits `0`.

### `site:suspend`

Stops serving a site without deleting it: the vhost stays in
`/etc/nginx/sites-available`, the symlink in the enabled directory is removed,
`nginx -t` gates the reload and `sites.status` becomes `suspended`.

```bash
sudo ohctl site:suspend --domain=example.com
```

The pool, the files, the account and the certificate are untouched, so
`site:resume` is a link away. The row is written **after** the reload, so a
rejected nginx test never leaves the panel claiming a suspension that did not
happen. `--env-file=PATH` as usual.

### `site:resume`

```bash
sudo ohctl site:resume --domain=example.com
```

Re-links the vhost, gates the reload with `nginx -t` and sets `sites.status`
back to `active`. Idempotent: resuming an active site re-links and reloads
without an error.

### `site:delete`

Deletes a site: enabled link, vhost, FPM pool and the `sites` row.

```bash
sudo ohctl site:delete --domain=example.com                  # keeps the account and /home/example-com
sudo ohctl site:delete --domain=example.com --force          # non-interactive (the panel does this)
sudo ohctl site:delete --domain=example.com --delete-site-user   # userdel --remove, files included
```

Options: `--domain=` (required), `--delete-site-user`, `--force`/`-f`,
`--env-file=PATH`.

Without `--force` the command asks for confirmation and prints what it is about
to remove. `--delete-site-user` is refused while the account still owns another
site (`countForSiteUser() > 1`), because the home directory belongs to the
account and not to one site. The `sites` row is deleted last, so a failed delete
leaves something the operator can retry from the panel.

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

### `user:create`

Creates a panel account. The password comes from stdin (or a hidden prompt) and
is never an option, because argv is world-readable in `/proc`.

```bash
# Scripted install
printf '%s' "$OH_ADMIN_PASSWORD" | sudo ohctl user:create \
  --username=admin --email=you@example.com

# A second administrator
printf '%s' "$OH_ADMIN_PASSWORD" | sudo ohctl user:create \
  --username=jane --email=jane@example.com --role=admin
```

Options: `--username=` (3-64 chars, `a-z 0-9 . _ -`), `--email=`, `--role=`
(`admin` by default, or `site-manager`/`user`), `--env-file=PATH`.

The account is validated by the same rules as the setup wizard
(`AccountValidator`, `PasswordPolicy`) and created as `active`. This is also the
recovery path when the only administrator locked itself out - the lockout lives
in `users` and cannot be bypassed from the login form. See
`docs/authentication.md`.

## Planned (phase 2 and later)

Site lifecycle:

```bash
sudo ohctl site:add:wordpress    --domain= --siteUser= --phpVersion= --dbName= --dbUser= --dbPassword=
sudo ohctl site:add:static       --domain= --siteUser=
sudo ohctl site:add:nodejs       --domain= --siteUser= --appPort=
sudo ohctl site:add:python       --domain= --siteUser= --appPort=
sudo ohctl site:add:reverse-proxy --domain= --siteUser= --reverseProxyUrl=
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
