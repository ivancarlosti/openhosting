# Backups (rclone)

rclone is the only backup backend. There is no S3 SDK, no FTP and no rsync
target: anything rclone supports is a valid destination (S3, Backblaze B2,
Cloudflare R2, Google Drive, SFTP, WebDAV, …).

## Configuration

rclone reads `/root/.config/rclone/rclone.conf`. The panel writes presets and
custom remotes into that file through `ohctl`; the panel itself never sees the
credentials.

```bash
sudo rclone config          # interactive, for custom remotes
sudo ohctl backup:test      # verifies every enabled target
```

## What a site backup contains

1. `tar.zst` of `/home/<site-user>/htdocs` excluding `.ssh`, `logs`, `tmp`,
   `backups`, `node_modules`, `.git` and `vendor`.
2. The rendered vhost from `/etc/nginx/sites-enabled/<domain>.conf`.
3. A logical MariaDB dump of every database attached to the site
   (`mysqldump --single-transaction --quick --routines`).
4. `manifest.json` with the panel version, PHP version and creation timestamp.

## Layout on the remote

```
<remote>:<path>/openhosting/<domain>/<YYYY>/<MM>/<DD>/backup-<domain>-<timestamp>.tar.zst
<remote>:<path>/openhosting/<domain>/<YYYY>/<MM>/<DD>/backup-<domain>-<timestamp>.tar.zst.sha256
```

## Retention

`backup_targets.retention_days` defaults to 7. After a successful upload,
`backup:run` deletes daily archives older than the retention window on the
remote, then prunes `backup_runs` rows older than 90 days.

## Scheduling

The installer adds `/etc/cron.d/openhosting`:

```
15 3 * * * root /usr/local/bin/ohctl db:backup --all
30 4 * * * root /usr/local/bin/ohctl backup:run --scheduled
```

Per-target schedules stored in `backup_targets.schedule` take precedence for
external targets; `--scheduled` only runs targets whose cron expression matches
the current time.

## Restore

```bash
# download and unpack
sudo rclone copy <remote>:<path>/openhosting/example.com/2026/12/05/backup-example.com-20261205T043000.tar.zst /root/restore/
sudo tar -I zstd -xf /root/restore/backup-example.com-*.tar.zst -C /root/restore/

# restore files
sudo rsync -a --delete /root/restore/htdocs/ /home/example-com/htdocs/example.com/
sudo chown -R example-com:example-com /home/example-com/htdocs/example.com

# restore the database
sudo mariadb --defaults-file=/etc/openhosting/secrets/db-root.cnf example_com_db < /root/restore/database/example_com_db.sql
```

The panel exposes the same flow in *Site → Backups* once phase 4 lands.
