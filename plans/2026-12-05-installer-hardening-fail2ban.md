# Harden the installer: a real fail2ban jail and a verified clock

## Context

A fresh install on Ubuntu 24.04 printed output that looked like a failure:

```
Creating config file /etc/chrony/chrony.keys with new version
dpkg-statoverride: warning: --update given but /var/log/chrony does not exist
/usr/lib/python3/dist-packages/fail2ban/tests/misctestcase.py:20: SyntaxWarning: invalid escape sequence '\w'
```

All three are benign, but triaging them exposed three real gaps:

1. `docs/security.md` promised "fail2ban enabled with an sshd jail" while
   `install.sh` only listed `fail2ban` in the base package array. Nothing wrote
   a jail, enabled the unit, restarted it or checked it, so the claim was false.
2. `apt_install()` passes `--no-install-recommends`
   (`install.sh:364`), and the fail2ban package merely *Recommends*
   `python3-pyinotify`. With no pyinotify, `backend = auto` falls through to
   polling `/var/log/auth.log`; this installation ships no rsyslog, so the file
   does not exist and the jail loads but reads nothing. The host looks protected
   while bans never happen. Verified against the real packages in containers:
   Ubuntu 24.04's `/etc/fail2ban/jail.d/defaults-debian.conf` sets
   `backend = systemd`, **Debian 12's contains only `[sshd] enabled = true`** — so
   on Debian 12 the jail is inert out of the box.
3. `chrony` was installed but never enabled or verified, although the panel,
   TLS/ACME and the cron schedule all assume a correct clock.

`dpkg-statoverride: --update … /var/log/chrony does not exist` is a warning from
chrony's own maintainer script: `--update` only acts when the path exists, and
chrony logs to the journal, so the directory is never created. The
`SyntaxWarning` block comes from Python 3.12 byte-compiling upstream fail2ban's
*shipped test suite* — modules the daemon never imports and `install.sh` cannot
influence. Both are documented instead of "fixed".

## Goal

- A fresh install and every `--update` leave a working `sshd` jail on the
  journald backend, verified at install time.
- The clock is explicitly enabled and checked, without aborting the install for a
  clock that is still converging.
- The documentation matches what the installer does, and the benign log lines are
  explained once instead of being re-triaged.

## Steps

1. `install.sh`
   - add `python3-systemd` to the base package array and
     `oh_run systemctl enable --now chrony` at the end of
     `install_base_packages()`;
   - extract the SSH port sniff out of `configure_firewall()` into `sshd_port()`;
   - add `write_fail2ban_jail()`, a pure renderer (same shape as
     `write_nginx_globals()`) writing `/etc/fail2ban/jail.local` 0644 with
     `[DEFAULT] backend = systemd`, `bantime = 1h`, `findtime = 10m`,
     `maxretry = 5`, `bantime.increment = true`,
     `ignoreip = 127.0.0.1/8 ::1` and `[sshd] enabled = true`,
     `port = <sshd -T>`;
   - add `configure_fail2ban()`: render → `fail2ban-client -t` (die on failure) →
     `systemctl enable` + `restart` → `die` when the unit is not active → `warn`
     when `fail2ban-client status sshd` fails → `mark_done fail2ban`; dry-run
     aware; called by both `run_install()` and `run_update()` right after
     `configure_firewall()`;
   - add `assert_time_sync()` (warn-only) to `verify_installation()`.
2. `tests/installer/install.bats`: nine new cases covering the rendered jail, the
   port fallback, the `configure_fail2ban` wiring, `python3-systemd` and both
   `assert_time_sync` branches.
3. `docs/security.md`, `docs/setup.md` (installer steps plus a "Harmless
   installer output" table), `docs/testing.md` (new cases and the VM smoke test).
4. Validate: `bash -n`, `shellcheck`, the bats suite, and the rendered jail parsed
   by a real `fail2ban-client -t` inside `ubuntu:24.04`.

Do **not**: override `journalmatch` (its `+` is an OR of
`_SYSTEMD_UNIT=sshd.service` and `_COMM=sshd`, so narrowing it would break
Debian/Ubuntu hosts where the unit is `ssh.service`), set `banaction = ufw`
(fail2ban's own table is independent and UFW already guarantees `iptables`), or
pre-create `/var/log/chrony` (it would only silence a cosmetic warning and imply
chrony writes statistics files, which it does not).

## Risks

- `backend = systemd` requires `python3-systemd`, now an explicit dependency, and
  a journal match on the SSH unit. Verified for Debian 12, Ubuntu 22.04 and
  24.04 (`_COMM=sshd` branch). Debian 13 and Ubuntu 26.04 ship OpenSSH ≥ 9.8,
  where pre-auth failures are logged by `sshd-session`; the VM smoke test in
  `docs/testing.md` is the release gate, and the documented fallback is adding
  `_COMM=sshd-session` to `journalmatch`.
- `jail.local` is overwritten on every run. It is declared "Managed by
  OpenHosting", exactly like `00-openhosting-globals.conf`; local tuning must go
  to `jail.d/*.local`.
- `systemctl restart fail2ban` during `--update` drops in-memory bans for a
  moment; `/var/lib/fail2ban/fail2ban.sqlite3` restores them.
- `assert_time_sync()` only warns, so a host with blocked NTP cannot fail the
  install; the summary stays honest because the warning is logged to
  `/var/log/openhosting/install.log`.