# P5A operations runbook (portable, pre-staging)

This runbook covers synthetic, portable qualification only. It is not evidence for a real host, device, carrier or provider. Production deployment, real data, live payments, checkout activation and film publication stay separately gated.

## 1. Reverse proxies and forwarded headers

- The application trusts no forwarded header by default, including on hosts where the framework would otherwise trust every caller (`App\Http\Proxies`).
- Set `TRUSTED_PROXIES` only to the exact addresses or bounded ranges of the reverse proxy that connects to PHP, comma separated: for example `127.0.0.1` for a local web server proxy. IPv4 ranges must be /8 or narrower and IPv6 ranges /32 or narrower. `*`, `**`, `REMOTE_ADDR`, hostnames, malformed entries and /0 ranges stop the application at boot.
- From a trusted proxy only `X-Forwarded-For` (client address, rightmost untrusted hop) and `X-Forwarded-Proto` are used. `X-Forwarded-Host`, `-Port` and `-Prefix` are ignored, so the shop and Studio hosts always come from the real `Host` header and the HTTPS origin check in `Surface` still applies.
- The proxy must overwrite, not append to, any client-supplied `X-Forwarded-For` when it is the first hop. Confirm this on the real host before staging, together with CGNAT behaviour of the actual carrier networks.
- Configure the proxy and any CDN not to log query strings, cookies, `Authorization`, `X-CSRF-Token`, `X-Operation` or request bodies, and not to cache any response that lacks `Cache-Control: public`. Shop asset and page caching is opt-in per response; everything else is `no-store, private`.

## 2. Abuse limits (unchanged budgets)

| Surface | Limit | Notes |
|---|---|---|
| Studio sign-in page | 20 per minute per client address, before any session row | First refusal in each window is counted in `security_tallies` |
| Studio enrolment | 12 per minute per client address | Only before the first owner exists |
| Passkey assertion | 10 per minute | Failed verifications are counted per hour |
| Shop guest routes | 120 per minute per client address | Applies before any per-visit counter |
| Guest place/redeem | 20 per minute per address, 6 per visit proof | A shared carrier address supports 20 honest submissions per minute |
| Guest other writes | 60 per minute per address, 30 per visit proof | |

Rejected cookieless requests add only the address counter (two cache rows) and no session rows. Counters expire after the window and are removed by cleanup.

## 3. Bounded transient cleanup

`php artisan ops:prune` reports eligible rows. `php artisan ops:prune --apply [--batch=500] [--batches=20]` removes them in bounded `DELETE … LIMIT` batches, each in its own short transaction with deadlock retry. Each statement re-evaluates its predicate on the rows it locks, so a concurrent renewal or login is never removed.

Removed: expired cache entries and cache locks; anonymous sessions idle for an hour (sign-in ceremonies expire after 60 seconds); owner sessions idle for 14 days (already refused by `OwnerOnly`); refused-access counts older than 90 days.

Never touched: orders, revisions, seals, operations and their results, outbox, financial, stock, REDX, case, link, security and media history, guest credentials, passkeys and media files.

The scheduler runs `ops:prune --apply` every 15 minutes without overlap. A host must run `php artisan schedule:run` every minute from cron.

## 4. Diagnostics and status

- Logs keep only an exception class or an exact allowlisted code (`App\Logging\SafeLog::CODES`). Messages, context and extra fields are dropped.
- `security_tallies` holds hourly counts of refused sign-ins, throttled sign-in and enrolment windows and throttled shop windows: no address, device, token or payload.
- `ops_heartbeats` records the latest success and failure time of cleanup, backup and the film worker, using the database clock.
- `php artisan ops:status [--json]` reports clock skew, cleanup, backup, film worker, recorded notices and refused access. Exit code 0 normal, 1 attention, 2 critical. A missing record is never reported as normal.
- `GET https://<shop>/health` returns `OK` with 200 only when the database answers, otherwise `Unavailable` with 503. It sets no cookie and shows no detail. Use it for external uptime checks.
- Studio Home shows one plain line only when `OPS_MONITOR=true` and a check is not normal, or when refused sign-ins in 24 hours reach 10.

## 5. Notices (outbox)

Outbox rows are append-only. A row can be marked processed once, and never deleted, unmarked or changed. No consumer or external transport exists: Studio queues remain authoritative, and nothing is reported as delivered. Push, email, SMS and analytics stay disabled.
