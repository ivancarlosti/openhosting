# Start nginx when it is not running instead of reloading it

## Context

A fresh install on Ubuntu 24.04 (noble) aborted in `configure_nginx()` with:

```
nginx: the configuration file /etc/nginx/nginx.conf syntax is ok
nginx: configuration file /etc/nginx/nginx.conf test is successful
Synchronizing state of nginx.service with SysV service script with /usr/lib/systemd/systemd-sysv-install.
Executing: /usr/lib/systemd/systemd-sysv-install enable nginx
nginx.service is not active, cannot reload.
[fail]  Installer failed with exit code 1. Full log: /var/log/openhosting/install.log
```

`nginx -t` passed, so the generated configuration was not the problem. The
installer failed on service activation:

1. `install_nginx()` only ran `systemctl enable nginx` (`install.sh:549` before
   this change) and relied on the package's `postinst` to start the service. On
   hosts where package auto-start is suppressed (policy-rc.d, images built with
   services disabled, an operator-stopped unit) or where the unit is SysV-style
   — the log shows `systemd-sysv-install` for both `php8.5-fpm` and `nginx` —
   nginx ends up installed, enabled and **not running**.
2. `configure_nginx()` used `systemctl reload nginx` unconditionally. `reload`
   exits non-zero on a stopped unit ("… is not active, cannot reload."), and
   `set -Eeuo pipefail` plus the `ERR` trap turned that into `Installer failed
   with exit code 1`.
3. The failure was opaque: no nginx journal, no hint, just the exit code.

Every other service avoided this because the installer restarts it:
`mariadb`, `php${OH_PHP_CLI}-fpm`, `valkey` and `fail2ban` all use
`systemctl restart`, which also starts a stopped unit. nginx was the only one
using `reload`.

## Goal

- A stopped or never-started nginx no longer aborts the install, while `--update`
  still reloads (not restarts) a running nginx so live sites keep serving.
- A real failure to start names the unit and prints its journal tail into the
  output and `/var/log/openhosting/install.log`.
- The installer never depends on apt's package auto-start for a service it needs.

## Steps

1. `install.sh`
   - add `log_unit_failure()`: copies the last 20 `journalctl -u <unit>` lines
     into `log()` (best effort, `|| true`, skipped when `journalctl` is absent);
   - add `reload_or_start()`: `systemctl reload` when the unit is active, else
     `info` + `systemctl start`, then assert `is-active`; dies with the unit name
     and journal on failure; dry-run only logs;
   - `configure_nginx()`: `oh_run systemctl enable nginx` followed by
     `reload_or_start nginx` instead of `oh_run systemctl reload nginx`;
   - `install_nginx()`: `oh_run systemctl enable nginx` followed by
     `reload_or_start nginx` (same helper as `configure_nginx`), so the service
     no longer depends on apt's package auto-start and a refused start is
     reported with its journal.
2. `tests/installer/install.bats`: seven cases — reload path, start path,
   failing start (dies, journal echoed), unit still inactive (dies), dry-run
   (no `systemctl` call), `configure_nginx` wiring without a bare
   `systemctl reload nginx`, and `install_nginx` enabling plus starting nginx.
3. `docs/setup.md`: installer steps 5 mention `enable --now` + reload, and a
   troubleshooting row for the old error with the manual recovery.
4. `docs/testing.md`: installer test list covers `reload_or_start`.
5. Validate: `bash -n install.sh`, shellcheck, the bats suite, and on a VM
   `sudo systemctl stop nginx && sudo bash install.sh --update`.

## Risks

- On `--update` a deliberately stopped nginx is now started. That is the
  intended ownership model (the installer manages the unit), and it is stated
  in `docs/setup.md`.
- Reload stays the preferred path, so sites are not bounced; only a stopped unit
  gets `start`, which is what `systemctl reload` could never do.
- The failure path adds up to 20 journal lines to the installer output; it runs
  only when a unit fails to start or reload.
- No rendered nginx configuration changed, so the HTTP/3 `reuseport` and vhost
  invariants under test are untouched.
- A SysV-only nginx (as suggested by the `systemd-sysv-install` line) is handled
  the same way: `systemctl start/enable` work through the sysv generator.
