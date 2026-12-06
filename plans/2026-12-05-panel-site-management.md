# Panel site management (list, create, edit, suspend, delete)

## Context

The panel shipped in `2356037` is the sign-in shell: `/`, `/login`, `/logout`,
`/setup`, `/health`. Every site operation still needs `sudo ohctl` on the
server, so the panel cannot do the one thing the operator opened it for. The
reference for the target experience is CloudPanel (`iccsa04.us.vps.icc.gg`):

* `/sites` - table of Domain / Site User / Application / PHP / Action,
* `/site/new` - a type chooser (PHP, WordPress, static, Node.js, Python,
  reverse proxy),
* `/site/new/php` - Domain Name, PHP Version, Site User, Site User Password
  ("generate"), then HTTP/3 and the remaining runtime settings,
* `/site/<domain>` - a "manage" page with the settings and the danger actions
  (suspend, delete).

`ohctl site:add:php` already provisions a site correctly (Linux user, FPM pool,
vhost, database row). What is missing is (a) the panel routes and views,
(b) the privileged bridge from the panel user to that CLI, and (c) CLI verbs for
changing and removing a site, because the panel must not reimplement
provisioning in PHP running as `openhosting`.

## Goal

* `GET /sites` lists every row of the `sites` table (domain, site user, PHP
  version, pool port, document root, HTTP/3, status) with a "New site" action.
* `GET /sites/new` is the CloudPanel type chooser; only PHP is available in this
  release and the other types are shown as planned instead of hidden.
* `GET /sites/new/php` + `POST /sites` create a PHP site through
  `sudo -n /usr/local/bin/ohctl site:add:php`, with a generated site-user
  password rendered into the form (no JavaScript: the panel CSP is
  `default-src 'none'`).
* `GET /sites/{domain}` shows the site and its edit form; `POST` to
  `/sites/{domain}/update`, `/suspend`, `/resume`, `/delete` drives the CLI.
* New CLI verbs, so the panel never mutates nginx or php-fpm itself:
  `site:update:php` (PHP version, root directory, HTTP/3), `site:suspend`,
  `site:resume`, `site:delete` (`--delete-site-user` for the account *and* its
  home directory).
* Every mutation is CSRF-checked, restricted to the `admin` and `site-manager`
  roles, recorded in the `events` table, and reported as a flash message.
* No schema change: `sites` already carries `php_version`, `root_directory`,
  `php_fpm_port`, `http3_enabled` and `status`.

## Steps

1. **Privileged bridge** - `src/System/PrivilegedRunner.php` (interface) and
   `src/System/SudoOhctl.php`: `sudo -n -- /usr/local/bin/ohctl <command> <args>`,
   argv only (never a shell string), stdin only for the site-user password, a
   command-name allowlist pattern, 240 s timeout (below the panel pool's
   `max_execution_time`/`fastcgi_read_timeout`), and a `CommandResult` that says
   "a password is required" when the sudoers entry is missing.
2. **Read model** - `src/Site/SiteSummary.php` (row as a value object),
   `src/Site/SiteCatalog.php` (interface: `all`, `find`, `countForSiteUser`),
   `SiteRepository implements SiteCatalog` plus `setStatus()` and `delete()`.
   The panel reads exactly what the CLI wrote.
3. **Lifecycle** - `SiteProvisioner::change()` (re-render pool + vhost, drop the
   pool of the previous PHP version, roll both back on failure),
   `suspend()`/`resume()` (link/unlink the vhost symlink, `nginx -t`, reload) and
   `remove()` (pool, vhost, optional `userdel --remove`). `LinuxUser::remove()`
   refuses anything `assertUsable()` refuses, and
   `LinuxUser::isValidPublicKey()` becomes the single key check.
4. **CLI** - `AbstractSiteCommand` (shared option helpers),
   `site:update:php`, `site:suspend`, `site:resume`, `site:delete`; all four
   read the current row first, so they can never guess a port or a PHP version.
   `site:delete` refuses to drop a site user that still owns another site.
5. **Panel** - `src/Panel/View.php` (render + context + error pages, extracted
   from `FrontController`), `src/Panel/SiteController.php` (the eight routes),
   `FrontController` delegation (`?SiteController $sites`), and
   `public/index.php` wiring.
6. **Views/CSS** - `sites.html.twig`, `sites-new.html.twig`,
   `site-new-php.html.twig`, `site.html.twig`, a nav bar and site counts on
   `dashboard.html.twig`, table/form/danger styles in `public/assets/panel.css`.
7. **Tests** - `tests/Support/InMemorySiteCatalog.php`, `SiteControllerTest`
   (auth, CSRF, validation, argv/stdin shape, role gate, failure rendering),
   `SiteProvisionerTest` additions (`change`, `suspend`, `resume`, `remove`),
   `LinuxUserTest` (`remove`, key validation).
8. **Docs** - `docs/architecture.md` (routes + privileged bridge),
   `docs/cli.md` (four verbs, planned list shrinks), `docs/security.md`
   (panel-to-root surface), `docs/authentication.md` (roles now gate mutations),
   `docs/testing.md`.

## Non-goals

* No JavaScript and no job queue: provisioning is synchronous (a few seconds)
  and the panel CSP stays `default-src 'none'; style-src 'self'`. The progress
  bar described in `2026-12-05-panel-auth-ohctl-wrapper-and-progress-bar.md` is a
  later step.
* No WordPress/static/Node/Python/reverse-proxy provisioning (no
  `SiteProvisioner` for them yet) and no database, TLS or backup screens.
* No `site:add:php --force` re-apply button in the panel.

## Risks

| Risk | Mitigation |
| --- | --- |
| Panel compromise reaches root | unchanged surface: the sudoers entry already allows `ohctl`; the panel only maps fixed commands with validated argv |
| Stale form posts a domain twice | duplicate check against `sites`, plus the CLI's own duplicate-domain/port failures are rendered instead of swallowed |
| Provisioning outlives the request | `sudo` runs with a 240 s timeout (exit 124 is reported as a timeout, never as success), under the panel pool's 300 s `fastcgi_read_timeout` |
| `site:delete` destroys the wrong account | the panel requires typing the domain, the CLI requires `--force` when non-interactive, and `--delete-site-user` is refused while the user still owns another site |
| A failed `site:update:php` leaves a broken pool | previous pool *contents* and vhost are captured before the change and restored (best effort) when nginx or php-fpm rejects the new ones |
| A suspended site looks deleted | `sites.status` records `suspended`, the vhost file stays in `sites-available`, `site:resume` re-links it |
| Site user password stored by the panel | it is only passed on stdin and never persisted; the form says so, and leaving it empty keeps the account locked (SSH-key only) |
