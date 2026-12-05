# Per-site Linux user provisioning (`site:add:php`)

## Context

The data model already treats a site as `domain → Linux user`: `sites.site_user`
(`database/migrations/0001_initial.sql:29`, non-unique index line 41), the home
layout `/home/<site-user>/{htdocs/<domain>,logs,tmp,backups}`
(`docs/architecture.md:39-45`), a pool per site that runs as that user
(`docs/architecture.md:53-54`) and `{{site_user}}` / `{{php_fpm_port}}` in the
vhost contract (`docs/site-templates.md:14,16`).

Nothing created or enforced it:

- `SiteRenderCommand` required `--site-user` and never called
  `DomainValidator::siteUserFromDomain()`.
- `install.sh` created only the `openhosting` panel account and the `valkey`
  system account: no per-site `useradd`, no site pool writer, no port allocation.
- `docs/cli.md` listed `site:add:*` as planned without any credential option.
- `docs/architecture.md:11` claimed "one pool per PHP version for sites", which
  contradicts line 53 and would silently drop per-site isolation (a pool has
  exactly one `user =`).

The panel-socket fix of the same day proved the failure mode: an account/owner
mismatch is invisible to `nginx -t`, `systemctl` and the pool log.

## Goal

`ohctl site:add:php` creates **one Linux user per site** (CloudPanel default,
derived from the domain), provisions home + logs + a PHP-FPM pool running as
that user, deploys the vhost and is transactional (render → validate →
activate → rollback). Reusing an existing site user stays possible,
CloudPanel-style, but only for a real site account.

## Steps

1. `src/Support/Template.php` — extract the `{{placeholder}}` engine from
   `VhostRenderer`, which keeps its public API and error messages.
2. `resources/fpm/pool.tpl` — one pool per site: `user`/`group` = site user,
   `listen = 127.0.0.1:<port>`, `open_basedir` bounded to the home, own
   `session.save_path`/`sys_temp_dir` in `/home/<user>/tmp`.
3. `src/Site/LinuxUser.php` — `account()`, `assertUsable()`, `create()`
   (`useradd`, locked account unless a password/key was supplied, password only
   through `chpasswd` on stdin), `installSshKey()`, `createSkeleton()`.
4. `src/Site/PhpFpm.php` — render the pool, write it atomically, `php-fpm -t`,
   reload the per-version service, remove the file again when the test fails.
5. `src/Site/PortAllocator.php` — lowest free port in `9100-9199`, skipping
   ports stored in `sites.php_fpm_port` **and** ports already listening.
6. `src/Site/SiteProvisioner.php` — nginx vhost + certificate placeholder +
   pool + enable/reload with reverse rollback, reusing
   `Nginx::enabledVhostDirectory()`.
7. `src/Site/SiteRepository.php` — best-effort `sites` upsert, port query and
   `events` row, in the style of `PanelConfig`.
8. `database/migrations/0002_site_fpm_port.sql` — nullable unique
   `sites.php_fpm_port` (NULL = not managed by `ohctl`).
9. `src/Console/Command/SiteAddPhpCommand.php` — the CLI contract:
   `--domain`, `--site-user`, `--site-user-password`,
   `--site-user-password-stdin`, `--ssh-key` (repeatable), `--php`,
   `--root-directory`, `--php-fpm-port`, `--no-http3`, `--env-file`.
10. `DomainValidator::assertSiteUserPassword()` and
    `DomainValidator::assertRootDirectory()`.
11. Unit tests: `TemplateTest`, `LinuxUserTest`, `PhpFpmTest`,
    `PortAllocatorTest`, `SiteProvisionerTest`, plus validator cases.
12. Docs: `cli.md`, `architecture.md` (fix the pool row, add the flow),
    `security.md` (per-site users), `site-templates.md`, `testing.md`.

## Risks

| Risk | Mitigation |
| --- | --- |
| Panel → root escalation through the account name | `DomainValidator` only, `RESERVED_USERS`, uid ≥ 1000, own primary group, home exactly `/home/<user>`; anything else is refused, never repaired |
| Secret leakage | password only on stdin to `chpasswd`; never argv, env or log |
| Reuse weakens isolation | two sites on one uid can read each other's files: logged at creation and documented |
| Port collisions with manual pools | unique index plus a `ss -ltn` scan, because unmanaged pools are invisible in the database |
| Partial provisioning | strict order with reverse rollback; `php-fpm -t` and `nginx -t` gate every activation |
| `open_basedir` too tight | includes `/tmp` and `/usr/share/php`, and it is per site |
| Un-migrated database | `php_fpm_port` stays best effort: the command warns and tells the operator to run `ohctl db:migrate --force` |

Out of scope: `site:add:{wordpress,static,nodejs,python,reverse-proxy}`,
`site:delete`, `site:set:php`, `ohsite`, ACME issuance for sites.
