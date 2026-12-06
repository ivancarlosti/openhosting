# CLI reference (`ohctl`)

`ohctl` is the privileged OpenHosting CLI. It is the **only** command the panel
user may run through sudo, and every command validates its arguments before
touching the system.

The panel's own metadata (users, sites, sessions, settings, events) is stored in
SQLite by default at `/opt/openhosting/shared/panel.sqlite`, like CloudPanel;
hosted site databases are MariaDB. `PANEL_DB_ENGINE=mariadb` keeps the old
layout. `ohctl db:migrate` picks `database/migrations/sqlite/` or
`database/migrations/` from that key.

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

### `db:check`

Checks the panel `.env`, the MariaDB connection and the five tables the panel
cannot run without (`users`, `sites`, `sessions`, `settings`,
`schema_migrations`). This is the SSH answer to the panel's "database
unavailable" page.

```bash
sudo ohctl db:check
```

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

### `site:add:wordpress`

Adds a PHP site rendered from `resources/vhosts/wordpress/generic.tpl`, with the
same account, home, pool, vhost, HTTP/3 and rollback rules as `site:add:php`.
`--database` also creates a MariaDB database and user, and prints the generated
database password once.

```bash
sudo ohctl site:add:wordpress --domain=blog.example.com --database
sudo ohctl site:add:wordpress --domain=blog.example.com --php=8.4 --database --db-name=blog_db
```

Options: the `site:add:php` account options, plus `--php=`, `--php-fpm-port=`,
`--database`, `--db-name=`, `--db-user=`, `--db-password=`.

### `site:add:static`

Creates a site with no PHP-FPM pool. nginx serves the document root directly.
Because the site home stays `0700`, provisioning adds POSIX ACLs that give the
nginx worker account execute/read access to the document root (never to the
whole home).

```bash
sudo ohctl site:add:static --domain=www.example.com
```

Options: `--domain=`, `--site-user=`, `--root-directory=`, `--ssh-key=`,
`--site-user-password`/`--site-user-password-stdin`, `--no-http3`, `--env-file=`.

### `site:add:nodejs` / `site:add:python`

Creates the site user, the document root, a systemd unit
(`openhosting-<domain>.service`) and an nginx reverse-proxy vhost to
`127.0.0.1:<app-port>`. The unit runs as the site user from the document root
and restarts on failure.

```bash
sudo ohctl site:add:nodejs --domain=app.example.com \
  --app-command='/usr/local/bin/node index.js'
sudo ohctl site:add:python --domain=api.example.com \
  --app-command='/usr/bin/python3 app.py' --app-port=3100
```

Options: the common site account options plus `--app-port=` (default: first free
port in 3000-3999) and `--app-command=`. Node.js defaults to
`/usr/bin/node index.js`, Python to `/usr/bin/python3 app.py`.

### `site:add:reverse-proxy`

Creates a vhost that proxies every request to an existing HTTP server; no
application unit or PHP pool is created.

```bash
sudo ohctl site:add:reverse-proxy --domain=cdn.example.com \
  --proxy-url=http://127.0.0.1:8080
```

`--proxy-url` must be an `http://` or `https://` URL with a host.

### `site:ssl:install`

Requests a Let's Encrypt certificate over the HTTP-01 webroot
`/var/lib/openhosting/acme`, installs it in
`/etc/openhosting/ssl/sites/<domain>.{crt,key}` and re-renders the vhost so
`Alt-Svc` (HTTP/3) and HSTS appear. The site vhost already serves
`/.well-known/acme-challenge/` over port 80.

```bash
sudo ohctl site:ssl:install --domain=example.com --email=you@example.com
sudo ohctl site:ssl:install --domain=example.com --no-acme   # self-signed only / refresh
```

The certbot deploy hook is `ohctl site:ssl:sync-certificate --domain=<domain>`,
so renewal installs the new lineage and reloads nginx.

### `site:ssl:show` / `site:ssl:sync-certificate`

`show` prints the certificate type, issuer, expiry, vhost path and whether nginx
loaded it. `sync-certificate` is the renewal hook; running it by hand is
idempotent.

### `db:add` / `db:list` / `db:password` / `db:delete`

Per-site MariaDB databases. The database password is encrypted with `APP_KEY`
before it is stored in `database_users`; `db:add` prints it once and
`db:password` decrypts it on demand. Both `localhost` and `127.0.0.1` accounts
are created, because a PHP PDO connection over TCP does not match `localhost`
when MariaDB runs with `skip-name-resolve`.

```bash
printf '%s' "$DB_PASSWORD" | sudo ohctl db:add --domain=example.com --password-stdin
sudo ohctl db:list --domain=example.com
sudo ohctl db:password --name=example_com_db --user=example_com_db
sudo ohctl db:delete --name=example_com_db --force
```

`db:add` refuses a database or user MariaDB already has but OpenHosting does
not manage, so it never adopts or overwrites someone else's credentials.

### `db:backup`

Writes logical dumps of every managed database to
`/var/lib/openhosting/backups/database/<YYYY-MM-DD>/<name>.sql` (0600). The
installer schedules `ohctl db:backup --all` at 03:15.

```bash
sudo ohctl db:backup --all
sudo ohctl db:backup --domain=example.com
```

### `backup:target:add` / `backup:target:list` / `backup:target:delete`

rclone destinations and schedules. Credentials stay in
`/root/.config/rclone/rclone.conf`; OpenHosting only stores the remote name,
path, schedule and retention.

```bash
sudo ohctl backup:target:add --name=s3 --provider=s3 --remote=s3 \
  --path=openhosting --schedule='0 4 * * *' --retention-days=7
sudo ohctl backup:target:list
sudo ohctl backup:target:delete --name=s3 --force
```

### `backup:test` / `backup:run`

`backup:test` creates the destination if needed (`rclone mkdir`) and lists it.
`backup:run` builds, per site, a `tar.zst` of `htdocs/<domain>`, a copy of the
vhost, logical dumps of the site databases and a `manifest.json`, then uploads
the directory with `rclone copy`. `--scheduled` only runs targets whose cron
schedule matches now; the installer runs it at 04:30.

```bash
sudo ohctl backup:test
sudo ohctl backup:run --site=example.com
sudo ohctl backup:run --scheduled
```

### `cron:add` / `cron:list` / `cron:delete`

Site cron jobs are written to `/etc/cron.d/openhosting-<id>` and always run as
the site's Linux account (never root).

```bash
sudo ohctl cron:add --domain=example.com --schedule='0 4 * * *' \
  --command='/usr/bin/php cron.php' --description='nightly import'
sudo ohctl cron:list --domain=example.com
sudo ohctl cron:delete --id=3 --force
```

### `sshkey:add` / `sshkey:list` / `sshkey:remove`

Manage `~/.ssh/authorized_keys` of a site user. The fingerprint is the OpenSSH
`SHA256:...` form, so a key can be removed without pasting it again.

```bash
sudo ohctl sshkey:add --domain=example.com --key=/root/laptop.pub
sudo ohctl sshkey:list --domain=example.com
sudo ohctl sshkey:remove --domain=example.com --fingerprint=SHA256:...
```

### `user:list` / `user:role` / `user:password` / `user:delete`

```bash
sudo ohctl user:list
sudo ohctl user:role --username=jane --role=site-manager
printf '%s' "$NEW_PASSWORD" | sudo ohctl user:password --username=jane
sudo ohctl user:delete --username=jane --force
```

Deleting the last active administrator and demoting the last active
administrator are both refused.

### `user:2fa:enable` / `user:2fa:disable`

TOTP is verified after the password at sign-in. The secret is stored encrypted
with `APP_KEY`; the panel's **2FA** page shows the `otpauth://` URI and asks for
one code before enabling it. Root can use the CLI for enrolment or recovery.

```bash
sudo ohctl user:2fa:enable  --username=jane
sudo ohctl user:2fa:disable --username=jane --force   # lost phone / recovery
```

### `user:site:assign` / `user:site:remove` / `user:site:list`

A `site-manager` only sees and changes the sites in `user_sites`. `admin`
continues to see every site. A site created by a `site-manager` through the
panel is assigned to that account automatically.

```bash
sudo ohctl user:site:assign --username=jane --domain=example.com
sudo ohctl user:site:list   --username=jane
sudo ohctl user:site:remove --username=jane --domain=example.com
```

### `site:update:app`

Changes a static, Node.js, Python or reverse-proxy site. PHP sites keep using
`site:update:php`.

```bash
sudo ohctl site:update:app --domain=app.example.com --app-port=3100 \
  --app-command='/usr/local/bin/node server.js' --root-directory=public --no-http3
sudo ohctl site:update:app --domain=proxy.example.com --proxy-url=http://127.0.0.1:8080
sudo ohctl site:update:app --domain=static.example.com --root-directory=web
```

For Node.js/Python it rewrites and restarts the systemd unit, then points the
vhost at the new port; a rejected change restores the previous unit and vhost.

### `site:vhost:show` / `site:vhost:save`

The raw nginx editor. `show` prints the file; `save` reads a file or stdin,
runs `nginx -t`, restores the previous file on failure and reloads nginx only
after the test passes. The panel shows this editor to `admin` only.

```bash
sudo ohctl site:vhost:show --domain=example.com
sudo ohctl site:vhost:save --domain=example.com --file=example.com.conf
```

## Planned (phase 2 and later)

* A panel screen for backup targets (the CLI already supports them; the site
  page has database, TLS and cron cards).
* Password reset by e-mail and per-user API tokens.
* Richer Node.js/Python environment management (venv, dependency install).

## Site user CLI

`ohsite` is the restricted companion binary for a site's Linux account. It runs
**as that site user**, never through sudo, and reads only
`/home/<site-user>/.openhosting` metadata that `ohctl` wrote:

```bash
ohsite site:info [--domain=example.com]
ohsite db:list
ohsite db:export --name=db [--file=backups/db.sql]
ohsite db:import --name=db --file=dump.sql
ohsite log:show --domain=example.com --type=access|error [--lines=80]
```

It has no access to the panel database. Database `.cnf` files are written
`0600` under the site home, so one site user cannot read another site's
credentials. The installer creates `/usr/local/bin/ohsite` as a wrapper around
the current release.

## Exit codes

| Code | Meaning |
| --- | --- |
| 0 | Success |
| 1 | Validation or execution failure (message on stderr) |
| 2 | Invoked incorrectly (unknown command or option) |
