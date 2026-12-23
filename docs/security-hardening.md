# Security hardening (OpenHack triage item 109)

This document records the defensive changes made from the OpenHack triage and the
operator actions that remain because they need staging, Docker, or production access.

## 1. Explicit administrator provisioning

The `is_admin` migration no longer promotes the first user automatically on any database.
New installations create the administrator explicitly with:

```bash
php artisan app:create-admin admin@example.com --name="Admin"
```

The migration only promotes an existing account when `INITIAL_ADMIN_EMAIL` is set to that
account's email before running migrations (`config('auth.initial_admin_email')`). Matching is
case-insensitive and only targets that one email. Without the setting, no account is promoted.

### Existing deployments

A deployment that already ran the old migration keeps whatever `is_admin` value it had. Do not
assume the first user is still the intended administrator. After verifying the owner's identity,
review and correct roles manually with normal database administration (this change does not touch
production data):

```sql
SELECT id, email, is_admin FROM users ORDER BY id;
-- After owner verification, for example:
UPDATE users SET is_admin = false WHERE id = <old-id>;
UPDATE users SET is_admin = true WHERE email = '<verified-admin-email>';
```

## 2. Example seeder restricted to local/testing

`DatabaseSeeder` skips the example `test@example.com` account outside `local` and `testing`
environments and prints a warning when skipped. Production/staging seeding no longer creates a
predictable account.

### Operator follow-up

If staging or production was ever seeded with the old seeder, check deployment/seed history and
remove or disable any `test@example.com` account, then rotate any credentials that were used:

```sql
SELECT id, email, created_at FROM users WHERE email = 'test@example.com';
```

## 3. Password change/reset session revocation

- `auth.session` (`AuthenticateSession` middleware) is enabled for the `web` group. It compares
  the session/remember password hash against the current password hash.
- Password reset (`ResetUserPassword`) saves the new password and revokes stored sessions; Fortify
  rotates the remember token.
- Password change in Settings (`SecurityController`) revokes other sessions and keeps the current
  session active. It does not refresh or reissue remember cookies; an existing remember cookie is
  rejected fail-safe on its next use by the password-hash check in the guard/`auth.session`.
  `remember_token` is not rotated on a settings password change to avoid disturbing the current
  session; password reset continues to rotate it through Fortify.

Driver behavior:

| Session driver            | Revocation behavior                                                                                                                                                              |
| ------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `database`                | Matching rows in the session table are deleted immediately (all sessions on reset; all except the current session on password change). `auth.session` also rejects stale hashes. |
| `file`, `array`, `cookie` | Sessions cannot be selectively deleted by user; the old session and remember cookie are rejected on the next request by the `auth.session` password-hash check.                  |
| `redis`/custom            | No direct row deletion in this implementation; relies on `auth.session` hash validation. Session storage must be shared and consistent across replicas.                          |

Deployment dependency: every web replica must use the same session store and `APP_KEY` so the
password-hash check and remember cookies are evaluated consistently. Tests cover the `database`
driver with two sessions and old remember cookies.

## 4. CSP: Report-Only first

`SecurityHeaders` now emits a configurable CSP header. Defaults:

- `CSP_ENABLED=true`
- `CSP_MODE=report-only` (emits `Content-Security-Policy-Report-Only`)
- `CSP_MODE=enforce` emits `Content-Security-Policy`
- `CSP_REPORT_URI` appends `report-uri <url>`
- `CSP_POLICY` overrides the policy string in `config/security.php`

Default policy:

```text
default-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'; object-src 'none'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob: https:; font-src 'self' data:; connect-src 'self'; media-src 'self' blob: https:
```

`style-src 'unsafe-inline'` is required because Svelte components use inline `style` attributes.
Fonts are self-hosted; images may be uploaded local assets or external `https:` URLs. The browser
test exercises the real Inertia/Svelte page under the enforcing policy locally.

Rollout plan:

1. Deploy with the default Report-Only header, configure a report endpoint (`CSP_REPORT_URI`),
   and watch violations on public, auth, and settings pages in staging.
2. Adjust `CSP_POLICY` if a legitimate feature (for example an embedded media source) needs an
   explicit allowance; do not add `unsafe-eval`/broad `script-src` unless justified.
3. Switch `CSP_MODE=enforce` in staging, verify hydration, login, portfolio media, blog editor,
   and uploads.
4. Move production to `enforce` and keep monitoring reports.

## 5. Pinned Docker image digests and update schedule

Resolved from Docker Hub for the tags already in use:

- `postgres:18-alpine@sha256:8b91ad9fee480dd9c050dd82285299bd6922db2a7cf19afb00fdb936ec561ce5`
- `composer:2@sha256:e9b7acaf51666397cca0df2e570b7e1bf01a3bb8154737244025b6e215baaa0e`
- `node:22-bookworm-slim@sha256:c88745c2d38bc82ba20d2bdfdb18423b1d2b8968dbcfc6dbae140044ed14b31e`
- `php:8.5.13-fpm-bookworm@sha256:b339335d5afbf13a15433bfb93fc3030942c7f922b512fe4dd2341854c825daa`

`.github/dependabot.yml` now covers `docker`, `composer`, `npm`, and `github-actions` weekly with a
5-day cooldown. Digest updates require a deliberate review: let Dependabot open the PR, or resolve
the tag digest again from the registry, then run CI and stage a build. For PostgreSQL major-version
changes, dump/restore and verify volume compatibility before rollout. Do not invent digests if the
registry is unreachable.

Local Docker daemon was unavailable, so image pulls/builds and PostgreSQL restore were not run
locally; they remain staging checks.

## 6. Supervisor and runtime user

- `php-fpm` master runs as root via `docker/supervisord.conf` so it can open `/proc/self/fd/2`
  for stderr; forcing it to `www-data` fails with `Permission denied (13)` (exit 78). Its pool
  workers still drop to `www-data`.
- Nginx workers already drop to `www-data`; the Nginx master and `supervisord` remain root because
  the container listens on privileged port 80 and the entrypoint needs root to fix volume
  ownership. Fully non-root Supervisor would require an unprivileged Nginx/high port and changing
  the compose/domain port contract, so it was not done here.
- The entrypoint chowns `storage` and `bootstrap/cache` to `www-data` before and after
  `php artisan optimize`; the mounted `storage` volume must remain writable by `www-data`.

Staging verification: start the container with the `storage` volume, confirm PHP-FPM/Nginx start,
uploads and sessions write successfully, logs appear on stdout/stderr, and `/up` is healthy.

## 7. Multi-replica migrations

The entrypoint calls `php artisan app:migrate-locked` instead of `migrate`. On PostgreSQL it takes
an advisory lock (`pg_advisory_lock(831627487392615041)`) before running migrations and releases it
afterward; on other drivers it falls back to normal `migrate --force`. Replicas starting together
wait instead of racing, and a crashed process releases the lock when its DB session ends.
`RUN_MIGRATIONS=false` still disables startup migrations if release orchestration runs them
separately; `docker-compose.yml` now reads `${RUN_MIGRATIONS:-true}` and therefore honors
`RUN_MIGRATIONS=false` from `.env` (it is no longer hardcoded in the compose file). A static test
guards this interpolation, and `docker compose config` with a dummy `.env` verifies the resolved
value. The command was covered by a SQLite smoke test locally; concurrent replicas on
PostgreSQL require staging verification. `migrate --isolated` was not used because its cache lock
table may not exist on a fresh database.

## 8. Admin CLI password input

`app:create-admin` no longer accepts `--password` (shell history/process-list exposure). It uses a
hidden interactive prompt by default. Automation can use:

```bash
# Preferred for scripts/pipelines: pipe through stdin
printf '%s' "$ADMIN_PASSWORD" | php artisan app:create-admin admin@example.com --password-stdin

# Or environment injection; avoid putting the literal password in shell history
php artisan app:create-admin admin@example.com
```

`ADMIN_PASSWORD` is accepted for platforms that inject secrets as environment variables. In
non-interactive mode, or when standard input is not a TTY, the command fails fast without creating
an account or hanging; the hidden prompt only runs for an interactive TTY. Automation should pass
`--no-interaction` with `--password-stdin`/`ADMIN_PASSWORD` (or pipe `--password-stdin`) rather than
an open stdin pipe. Existing scripts using `--password=...` must be updated.

## 9. Remaining staging/manual checks

- Audit existing `is_admin` accounts and correct only after owner verification.
- Check production/staging seeding history and remove/rotate any example accounts.
- Build/push the Docker image with pinned digests (including PHP) and verify PostgreSQL 18 backup/restore.
- Test Supervisor/Nginx/PHP-FPM startup and volume write permissions in the container.
- Test concurrent migrations with more than one replica against PostgreSQL.
- Collect CSP Report-Only reports and stage the enforcing switch.
- Verify session revocation behind the real HTTPS proxy/session driver instead of only locally.
