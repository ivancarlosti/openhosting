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
