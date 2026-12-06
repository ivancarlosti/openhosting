# Panel authentication

How someone signs in to OpenHosting, what the panel stores about that, and what
to do when the only administrator cannot get in.

## First sign-in

A fresh install has no accounts, so `/` redirects to `/setup`:

1. Open `https://<host>:8443/` and accept the self-signed certificate.
2. Fill in the setup wizard: username, e-mail, password (twice).
3. The account is created as `admin` in `users` and you are signed in
   immediately.

`/setup` answers `404` as soon as one account exists - it cannot be used to add
accounts later, and a second administrator is created with
`ohctl user:create` until the team screen lands.

```bash
printf '%s' "$OH_ADMIN_PASSWORD" | sudo ohctl user:create \
  --username=jane --email=jane@example.com --role=admin
```

The password is read from stdin or an interactive hidden prompt, never from
argv: `/proc/<pid>/cmdline` is world-readable.

## What a session is

| Property | Value |
| --- | --- |
| Cookie | `OHPANELID`, `HttpOnly`, `Secure`, `SameSite=Lax`, `path=/`, no `Domain`, no `lifetime` |
| Storage | MariaDB `sessions` (`id`, `user_id`, `ip_address`, `user_agent`, `payload`, `last_activity`) |
| Payload | account id, username, role, CSRF token and two timestamps - nothing else |
| Idle timeout | 2 hours (`Session::IDLE_TIMEOUT`) |
| Absolute timeout | 12 hours since sign-in (`Session::ABSOLUTE_TIMEOUT`) |
| Id rotation | at sign-in, and every 30 minutes (`Session::ROTATE_INTERVAL`) |

Because the payload is deliberately small, the account row is re-read on every
request: a deleted account ends its sessions immediately, and a role change takes
effect on the next page load.

When MariaDB is unreachable the panel cannot verify anyone, so UI pages answer
`503` and `/health` reports `"database":"unavailable"`. PHP falls back to file
sessions (`session.save_path` = `/opt/openhosting/shared/sessions`) so that the
explanation renders instead of a blank page.

## Lockout

* Five wrong passwords lock the account for 15 minutes (`AuthService`).
* The counter and `locked_until` live in `users`, so a restart does not clear
  them and neither does the login form.
* While locked, `/login` answers `429 Too Many Requests` and says how many
  minutes remain; the correct password is refused too.
* An expired lock starts a fresh window instead of locking on the next typo.
* `auth.failed`, `auth.locked`, `auth.login`, `auth.logout` and `auth.setup` are
  written to `events` (with the client IP where there is one).

Recovery options, in order of preference:

```bash
# Unlock the existing account: any successful sign-in resets the counter, but a
# lock refuses it - so clear the row directly and change nothing else.
sudo mariadb --defaults-file=/etc/openhosting/secrets/db-root.cnf openhosting \
  -e "UPDATE users SET failed_login_attempts = 0, locked_until = NULL WHERE username = 'admin';"

# Or add a fresh administrator and keep the locked one for later.
printf '%s' "$OH_ADMIN_PASSWORD" | sudo ohctl user:create \
  --username=recovery --email=you@example.com
```

## Password rules

`PasswordPolicy` is shared by the setup wizard and `ohctl user:create`:

* at least 12 characters (at most 200),
* letters mixed with digits or symbols,
* not equal to the username or the e-mail address (case-insensitive).

Hashes are argon2id; a bcrypt hash from an older install keeps working and is
replaced with argon2id on the next successful sign-in.

## CSRF and headers

Every `POST` (`/login`, `/setup`, `/logout`) carries the session's `_token` and
is refused with `400` when it is missing or stale - the message says to reload
the page rather than failing silently.

The panel vhost sends:

```
Content-Security-Policy: default-src 'none'; style-src 'self'; img-src 'self' data:; form-action 'self'; frame-ancestors 'none'; base-uri 'none'
X-Frame-Options: DENY
X-Content-Type-Options: nosniff
Referrer-Policy: same-origin
```

which is why `public/assets/panel.css` is the only stylesheet and there is no
inline JavaScript anywhere in the panel.

## Roles

`users.role` is `admin`, `site-manager` or `user`, and it now gates screens
instead of only decorating the topbar:

| Role | `/sites` | Dashboard |
| --- | --- | --- |
| `admin` | list, create, update, suspend/resume, delete | yes |
| `site-manager` | same as `admin` | yes |
| `user` | `403` with a message naming the role that is needed | yes |

The role check runs before the site router looks at the path, so a `/sites/...`
URL a `user` may not see answers `403` and not `404` — it never leaks whether a
domain exists. Every mutation additionally requires the CSRF token, and the
create/update/delete forms carry it in a hidden field.

A `site-manager` is scoped to the sites in `user_sites`: the list, the
dashboard counters and every detail/action route only see or accept assigned
sites. An unassigned site answers `403`, not `404`. `admin` sees every site. A
site created by a `site-manager` through the panel is assigned to that account;
assignment is managed from the CLI:

```bash
sudo ohctl user:site:assign --username=jane --domain=example.com
sudo ohctl user:site:list   --username=jane
sudo ohctl user:site:remove --username=jane --domain=example.com
```

## Two-factor authentication (TOTP)

TOTP is implemented end to end:

1. Open **2FA** in the top navigation. The panel generates a base32 secret and
   an `otpauth://` URI; add it to an authenticator app.
2. Enter the current six-digit code. The secret is encrypted with `APP_KEY`
   and stored in `users.totp_secret`; `users.totp_enabled` becomes `1`.
3. At the next sign-in, the password is verified first. The session then holds
   only a five-minute **pending** user id, not an authenticated session, until
   the code is accepted.
4. A wrong code increments the same lockout counter as a wrong password. A
   correct code writes `last_login_at` and rotates the session id.
5. Recovery is root-only: `sudo ohctl user:2fa:disable --username=jane
   --force`. Disabling from the panel requires the account password.

The verifier is RFC 6238 SHA-1, six digits, 30-second period, ±1 step; the
`TotpTest` vectors come from the RFC.

## Not implemented yet

* **Password reset by e-mail.** There is no outbound mail configuration; a
  forgotten password is an `ohctl user:create` or `ohctl user:password` away.
* **Valkey-backed per-IP rate limiting.** Per-IP abuse is handled by the
  fail2ban dashboard jail; per-account abuse by the lockout above.
* **A users screen.** Role changes and `user_sites` assignment are CLI-only for
  now; the panel enforces them.
