# Panel 502: PHP-FPM socket owned by the wrong account

## Context

A fresh install on Ubuntu 24.04 served `502 Bad Gateway` on the panel port while
nginx, MariaDB and PHP-FPM were all active, `nginx -t` passed and
`/var/log/openhosting/panel-error.log` only held

```
connect() to unix:/run/php/openhosting.sock failed (13: Permission denied)
```

`install.sh` writes the panel pool with a hard-coded owner:

```conf
listen       = /run/php/openhosting.sock
listen.owner = www-data
listen.group = www-data
listen.mode  = 0660
```

That is only correct for the Debian/Ubuntu nginx package, whose workers run as
`www-data`. On Ubuntu 22.04/24.04 and Debian 12 the distribution nginx has no
`--with-http_v3_module`, so `resolve_nginx_source` installs nginx.org mainline
instead; those packages are built `--user=nginx --group=nginx` (upstream
`nginx/pkg-oss`, `debian/Makefile`) and ship `user nginx;` in
`/etc/nginx/nginx.conf`. The socket was therefore unreadable for the nginx that
the installer itself had just installed.

Site vhosts are unaffected: `resources/vhosts/php/generic.tpl` proxies to
`127.0.0.1:<php_fpm_port>`, so only the panel uses the unix socket.

## Goal

The panel answers `200`/`302` on `https://<host>:8443` right after
`sudo bash install.sh`, whatever nginx the host ends up with, and a future
mismatch fails the install with an actionable message instead of leaving a 502 in
the browser.

## Steps

1. **Derive the owner from the installed nginx** (`install.sh`):
   - `nginx_build_flag user|group` reads `--user=`/`--group=` from `nginx -V`.
   - `nginx_worker_account [conf]` parses the `user` directive of
     `/etc/nginx/nginx.conf`, falls back to the build flags, and finally to
     `nginx`/`www-data` — only names that exist on the host, because PHP-FPM
     cannot `chown` a socket to a missing account. Prints `<user> <group>`.
   - `configure_panel_fpm` uses that pair for `listen.owner`/`listen.group`
     instead of the `www-data` literals, and logs the selection in `--dry-run`.
2. **Prove it instead of assuming it**: `assert_panel_socket_access <user>`
   waits up to 10 s for `/run/php/openhosting.sock` and runs
   `runuser -u <user> -- test -w <socket>`. A socket the worker account cannot
   use is fatal at install time; a socket that never appears is fatal with the
   PHP-FPM journal hint.
3. **Explain the failure when it happens later**: `describe_panel_socket()` logs
   the ownership of `/run/php` and the socket next to the nginx worker account.
   It is called from `describe_panel_endpoint()` (panel does not answer) and from
   `verify_installation()` on `502`/`503`/`504` — loud but not fatal, since nginx
   is answering and the panel is reachable.
4. **Tests** (`tests/installer/install.bats`): `nginx_worker_account` with a
   full `user nginx nginx;`, with only a user, with a commented-out directive
   (build-flag fallback) and with an account the host does not have;
   `configure_panel_fpm` body assertions (no `listen.owner = www-data`,
   `assert_panel_socket_access` wired in); dry-run and failure paths of
   `assert_panel_socket_access`; `describe_panel_socket` output; the `502` branch
   of `verify_installation`.
5. **Docs**: `docs/setup.md` (installer steps 5–6, the 502 troubleshooting row
   with the manual `sed` repair), `docs/architecture.md` (new "Panel socket
   ownership" section), `docs/testing.md` (new bats cases and manual checks).
6. **Validation**: `bash -n install.sh`, shellcheck, the bats suite,
   `composer check` and `bash install.sh --dry-run --verbose` on a VM.

## Risks

- **Reading a stale `nginx.conf`.** The owner is taken from the file nginx will
  read, so a `user` line that a later step rewrites would leave a stale owner.
  Nothing in the installer rewrites it, and step 2 turns any mismatch into an
  install-time failure rather than a silent 502.
- **Account names that do not exist.** A `user` directive naming an account the
  host lacks would make PHP-FPM fail to chown; the resolver checks `id -u` and
  `getent group` before returning, and falls back to a name that exists.
- **Widening permissions instead.** `usermod -aG www-data nginx` would also
  work, but it grants nginx every `www-data`-group resource on the host and
  hides the mismatch; ownership stays `0660` for exactly one account.
- **Hosts already installed.** An existing install keeps the old pool until
  `sudo bash install.sh --update` rewrites it; the troubleshooting row documents
  the one-line `sed` for operators who cannot re-run the installer immediately.

## Follow-up (manual, on the affected host)

```bash
sudo sed -i 's/^listen.owner = .*/listen.owner = nginx/; s/^listen.group = .*/listen.group = nginx/' \
  /etc/php/8.5/fpm/pool.d/openhosting.conf
sudo systemctl restart php8.5-fpm
sudo -u nginx test -w /run/php/openhosting.sock && echo socket ok
curl -sk -o /dev/null -w '%{http_code}\n' https://127.0.0.1:8443/   # expect 302
```
