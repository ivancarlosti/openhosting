# Fix the dead fail2ban jails and the unreachable panel endpoint

## Context

A fresh install reported four problems after the panel was supposed to be up:

1. `WARNING ... 'allowipv6' not defined in 'Definition'` when fail2ban starts or runs `fail2ban-client -t`.
2. `fail2ban-client status sshd` reports nothing: the sshd jail is not active, although the installer said the daemon was restarted.
3. There is no jail at all for brute force against the dashboard (port `8443` and the custom domain).
4. `The panel is not reachable on https://127.0.0.1:8443/` while `${OH_LOG_DIR}/panel-error.log` is empty and nothing listens on the port (`ss -ltn` shows no socket).

### Root causes

**Nothing listens on 8443 even though `nginx -t` passes.** The installer always
writes the panel vhost to `/etc/nginx/sites-available/openhosting.conf` and always
links it into `/etc/nginx/sites-enabled/` (`install.sh`, `configure_nginx`). Only
the Debian/Ubuntu nginx packages include that directory; the **nginx.org** package
ships `nginx.conf` with `include /etc/nginx/conf.d/*.conf` and nothing else, and
the installer installs nginx.org mainline on Debian 12, Ubuntu 22.04 and Ubuntu
24.04 (see `docs/setup.md`). A vhost in a directory nginx never includes is
syntactically valid, so `nginx -t` succeeds, `systemctl is-active nginx` succeeds,
no socket is bound, and the vhost's own `error_log` is never opened - which is why
`panel-error.log` is empty. `src/Panel/PanelDomain.php` makes the same assumption
and only *warns* when `nginx -T` does not list the vhost.

**Dead sshd jail.** Ubuntu's `fail2ban` package declares
`Depends: python3-systemd` but `Recommends: nftables | iptables, whois,
python3-pyinotify`. The installer passes `--no-install-recommends`, so no firewall
tool is guaranteed; where the packaged default `banaction` is `nftables-multiport`
and `nft` is missing, the jail cannot start, fail2ban shuts itself down, and the
package's SysV-only init script still makes `systemctl is-active --quiet fail2ban`
report `active`. The installer therefore printed success with the IPS dead.

**`allowipv6` warning.** `allowipv6` exists in fail2ban's shipped `fail2ban.conf`
only as a comment, so reading `[Definition]` logs a warning. The supported fix is
the override file `/etc/fail2ban/fail2ban.local`, never the package conffile.

**No dashboard jail.** `panel-access.log` is already written by the panel vhost
(`install.sh`) and by the custom-domain vhost
(`resources/vhosts/panel/domain.tpl`), but nothing consumes it.

## Goal

* The panel is provably reachable on its port during the install, and an install
  that would leave no listener fails with a diagnostic instead of a dead end.
* fail2ban is proven to be *running* and to have both jails active; a missing
  jail fails the install instead of warning.
* The dashboard is protected by a file-based jail that covers `:8443` and the
  custom domain, independent of the panel's own logging and routing.
* `ohctl panel:domain:set` writes its vhost where the installed nginx reads it.

## Steps

1. `install.sh`: add `nftables`, `iptables` and `python3-pyinotify` to the base
   packages and explain why (Recommends-only, dropped by `--no-install-recommends`).
2. `install.sh`: `nginx_conf_includes_sites_enabled()` and `nginx_enabled_dir()`;
   `configure_nginx` removes a stale link from the directory nginx does not read,
   links the panel vhost into the detected directory, and asserts that `nginx -T`
   contains `listen <port> ssl;`.
3. `install.sh`: `write_fail2ban_local()` writes `/etc/fail2ban/fail2ban.local`
   with `[DEFAULT] allowipv6 = auto`.
4. `install.sh`: `write_fail2ban_panel_filter()` plus an `[openhosting-panel]`
   section in `jail.local` (`backend = auto`, `logpath` = the nginx access log,
   deduped `port`, `maxretry = 10`, `findtime = 10m`), and
   `ensure_panel_access_log()` because a missing logpath stops the daemon.
5. `install.sh`: `assert_fail2ban_banaction()`, `wait_for_fail2ban()` via
   `fail2ban-client ping`, and a hard failure when either jail is not reported.
   `log_fail2ban_failure()` dumps the unit status, the journal and
   `/var/log/fail2ban.log`.
6. `install.sh`: `verify_installation` retries the HTTPS probe and, on `000`,
   calls `describe_panel_endpoint()` (`ss`, `nginx -T`, enabled directory,
   `panel-error.log` tail) before failing.
7. `install.sh`: `/etc/logrotate.d/openhosting` for the two panel logs, using
   `create` + `kill -USR1 nginx` (not `copytruncate`, which would leave a
   NUL-padded file for the jail to read).
8. PHP: `Nginx::enabledVhostDirectory()` reads `/etc/nginx/nginx.conf`;
   `PanelDomainFactory` passes the result, `PanelDomainStatus` reports it and the
   `panel:domain:set` / `panel:domain:show` hints name it.
9. Tests: `tests/installer/install.bats` and `tests/Unit/NginxTest.php`;
   documentation in `docs/security.md` and `docs/testing.md`.

## Risks

| Risk | Mitigation |
| --- | --- |
| `fail2ban-client -t` may still log the `allowipv6` warning | the daemon's own startup noise is fixed either way; if a VM still shows it, pin `allowipv6` in `jail.local [DEFAULT]` as well |
| The panel login route is unknown (the panel app is not in this repository) | the filter matches `POST` + `401/403/429` in the nginx access log, so it is route-independent and covers both entry points |
| Hard-failing on a missing jail aborts an otherwise complete install | it runs after every service is configured and prints the journal/log excerpt; silent success on a dead IPS is worse |
| Banning the wrong host when the dashboard sits behind a proxy | documented in `docs/security.md`: add the proxy to `ignoreip` first |
| `kill -USR1 nginx` in logrotate while nginx is down | guarded with `[ -s /run/nginx.pid ] ... || true` |
| Behaviour can only be fully proven on real hardware (this checkout has no fail2ban/nftables) | bats covers the logic; `docs/testing.md` gains the VM commands (`fail2ban-regex`, `fail2ban-client status`) |
