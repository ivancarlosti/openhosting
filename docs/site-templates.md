# Site templates and HTTP/3

Templates live in `resources/vhosts/<type>/<flavour>.tpl` and follow the
CloudPanel placeholder contract, so upstream templates can be dropped in
without changes.

## Placeholders

| Placeholder | Value |
| --- | --- |
| `{{header}}` | JSON header prefilling the site wizard |
| `{{server_name}}` | Primary domain |
| `{{root}}` | Document root including the root directory |
| `{{site_user}}` | Linux user owning the site |
| `{{php_version}}` | Selected PHP version |
| `{{php_fpm_port}}` | Port of the site FPM pool |
| `{{nginx_access_log}}` | Path of the access log |
| `{{nginx_error_log}}` | Path of the error log |
| `{{http3}}` | `on` or `off` |
| `{{alt_svc_header}}` | `Alt-Svc` header or a comment |

The first line of a rendered vhost is a JSON comment:

```
#{"rootDirectory":"public","phpVersion":"8.6","http3":true}
```

The panel reads it to prefill the wizard when a vhost is edited by hand.

## PHP-FPM pool template

`resources/fpm/pool.tpl` is the second half of a site template: the vhost alone
only produces a 502. It is one pool per site, rendered by `PhpFpm` to
`/etc/php/<version>/fpm/pool.d/<domain>.conf`:

| Placeholder | Value |
| --- | --- |
| `{{pool_name}}` | Pool name, the domain |
| `{{site_user}}` | `user =` and `group =`, so the workers run as the site account |
| `{{php_fpm_port}}` | `listen = 127.0.0.1:<port>`, the port the vhost proxies to |
| `{{document_root}}` | `chdir =`, the directory the pool starts in |
| `{{log_directory}}` | `php_error.log` path (`/home/<site-user>/logs`) |
| `{{tmp_directory}}` | `session.save_path`, `sys_temp_dir`, `upload_tmp_dir` |
| `{{open_basedir}}` | `/home/<site-user>:/tmp:/usr/share/php` |

Rules:

1. `user`/`group` are the site user, never `www-data`: the account boundary is
   what makes the pool mean anything.
2. `listen` is loopback only (`listen.allowed_clients = 127.0.0.1`), so the pool
   is reachable from nginx and from nothing else.
3. `open_basedir` stays inside the site home (plus `/tmp` and `/usr/share/php`);
   widening it to `/` or `/home` silently undoes the isolation.
4. Every rendered pool is validated with `php-fpm -t` before the service is
   reloaded and removed again if php-fpm refuses it.

## Site types and their templates

| Site type | Template | Runtime |
| --- | --- | --- |
| PHP | `php/generic.tpl` | `fastcgi_pass 127.0.0.1:<php_fpm_port>` |
| WordPress | `wordpress/generic.tpl` | PHP plus `wp-config.php`/readme deny rules |
| Static | `static/generic.tpl` | `try_files $uri $uri/ =404`, no PHP |
| Node.js / Python | `proxy/generic.tpl` | `proxy_pass http://127.0.0.1:<app_port>` |
| Reverse proxy | `proxy/generic.tpl` | `proxy_pass <reverseProxyUrl>` |

Every template serves the ACME HTTP-01 challenge from
`/var/lib/openhosting/acme` in a `location ^~ /.well-known/acme-challenge/`
block, so `site:ssl:install` can issue a certificate without stopping nginx.

Node.js and Python sites get one systemd unit from
`resources/systemd/app.service.tpl`: `User`/`Group` are the site user,
`WorkingDirectory` is the document root, `ExecStart` is the validated
`--app-command`, and `/home` stays writable for uploads and caches.

## HTTP/3 contract

Every template renders HTTP/3 **on** by default:

```nginx
listen 443 quic;
listen [::]:443 quic;
http2 on;
http3 on;
add_header Alt-Svc 'h3=":443"; ma=86400' always;
```

Rules enforced by the renderer, the bats suite and the PHP unit tests:

1. `reuseport` **never** appears in a site vhost. The panel's catch-all server
   (`/etc/nginx/conf.d/00-openhosting-globals.conf`) is the single owner.
2. `Alt-Svc` is only advertised once a CA-signed certificate is installed; a
   self-signed certificate makes HTTP/3 attempts fail in every browser.
3. HTTP/3 can be disabled per site (`http3: false` in the template variables),
   which renders `http3 off;` and drops the `Alt-Svc` header.

## Panel dashboard template

`resources/vhosts/panel/domain.tpl` is the vhost `ohctl panel:domain:set` writes
when the dashboard gets a custom domain. It is not a site template (the panel has
its own FPM pool and its own certificate), so it uses its own placeholders:

| Placeholder | Value |
| --- | --- |
| `{{panel_root}}` | Panel document root (`/opt/openhosting/current/public`) |
| `{{php_socket}}` | `unix:/run/php/openhosting.sock` |
| `{{acme_webroot}}` | HTTP-01 webroot (`/var/lib/openhosting/acme`) |
| `{{certificate}}`, `{{certificate_key}}` | `/etc/openhosting/ssl/sites/<domain>.{crt,key}` |
| `{{quic_listen}}` | QUIC listeners, or a comment when the build has no `http_v3` module |
| `{{http3_directive}}` | `http3 on;`, or a comment |
| `{{hsts_header}}` | `Strict-Transport-Security`, only with a trusted certificate |

Two deliberate differences from a site vhost: it serves
`/.well-known/acme-challenge/` on port 80 (so certificates can be issued and
renewed) and it removes `listen … quic` **and** `http3` together, because a build
without a loaded `http_v3` module rejects both.

## Example render

```bash
# The full site: account, home, pool, vhost, reload
sudo ohctl site:add:php --domain=example.com

# Just the vhost, on stdout, for review
sudo ohctl site:render \
  --domain=example.com \
  --root=/home/example-com/htdocs/example.com \
  --php=8.6 \
  --php-fpm-port=9001
```

## Adding a template

1. Create `resources/vhosts/<type>/<flavour>.tpl` using only the placeholders
   above.
2. Keep `{{http3}}` and `{{alt_svc_header}}` so the HTTP/3 policy stays
   centralised.
3. Add a PHPUnit case in `tests/Unit/VhostRendererTest.php` asserting the vhost
   contains no `reuseport`.
4. Run `composer check`.
