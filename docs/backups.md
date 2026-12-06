# Backups (rclone)

rclone is the only backup backend. There is no S3 SDK, no FTP and no rsync
target: anything rclone supports is a valid destination (S3, Backblaze B2,
Cloudflare R2, Google Drive, SFTP, WebDAV, …).

The panel metadata itself is SQLite by default, so back up
`/opt/openhosting/shared/panel.sqlite` like any other file; the site backups
below use `db:backup` for the MariaDB databases.

## Configuration

rclone reads `/root/.config/rclone/rclone.conf`. OpenHosting stores only the
remote name, path, schedule and retention; the credentials never enter the
panel database and the panel never sees them.

```bash
sudo rclone config                                    # create/preset remotes
sudo ohctl backup:target:add --name=s3 --provider=s3 \
  --remote=s3 --path=openhosting --schedule='0 4 * * *' --retention-days=7
sudo ohctl backup:test                                # verifies every target
```

## What a site backup contains

1. `tar.zst` of `/home/<site-user>/htdocs/<domain>` excluding `.ssh`, `logs`,
   `tmp`, `backups`, `node_modules`, `.git` and `vendor`.
2. A copy of the vhost from `/etc/nginx/sites-available/<domain>.conf`.
3. A logical MariaDB dump of every database attached to the site
   (`mariadb-dump --single-transaction --quick --routines`).
4. `manifest.json` with the domain, site user, panel version and creation
   timestamp.

## Layout on the remote

```
<remote>:<path>/openhosting/<domain>/<YYYY>/<MM>/<DD>/backup-<domain>-<timestamp>.tar.zst
<remote>:<path>/openhosting/<domain>/<YYYY>/<MM>/<DD>/config/<domain>.conf
<remote>:<path>/openhosting/<domain>/<YYYY>/<MM>/<DD>/database/<name>.sql
<remote>:<path>/openhosting/<domain>/<YYYY>/<MM>/<DD>/manifest.json
```

The archive is built in `/var/lib/openhosting/backups/tmp` (0700) and removed
after the upload, so a failed transfer never leaves a half-written archive on
the destination.

## Retention

`backup_targets.retention_days` defaults to 7. After a successful upload,
`backup:run` runs `rclone delete` with `--min-age` on
`<remote>:<path>/openhosting/<domain>`, and prunes `backup_runs` rows older than
90 days.

## Scheduling

The installer adds `/etc/cron.d/openhosting`:

```
15 3 * * * root /usr/local/bin/ohctl db:backup --all
30 4 * * * root /usr/local/bin/ohctl backup:run --scheduled
```

`backup:run --scheduled` only runs targets whose `backup_targets.schedule` cron
expression matches the current minute.

## Restore

```bash
# download and unpack
sudo rclone copy <remote>:<path>/openhosting/example.com/2026/12/05/backup-example.com-20261205T043000.tar.zst /root/restore/
sudo tar -I zstd -xf /root/restore/backup-example.com-*.tar.zst -C /root/restore/

# restore files (the archive contains htdocs/<domain>)
sudo rsync -a --delete /root/restore/htdocs/example.com/ /home/example-com/htdocs/example.com/
sudo chown -R example-com:example-com /home/example-com/htdocs/example.com

# restore the databases (the site directory has database/<name>.sql)
sudo mariadb --defaults-file=/etc/openhosting/secrets/db-root.cnf example_com_db < /root/restore/database/example_com_db.sql
```

The CLI is the current interface; a *Site → Backups* panel card is planned.
