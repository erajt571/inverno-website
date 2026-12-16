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

## 6. Key inventory

Every key lives in the host secret store, never in Git, the database or a backup. Test runs generate random synthetic values (`dev/test.sh`).

| Key | Protects | Rotation |
|---|---|---|
| `APP_KEY` (+ `APP_PREVIOUS_KEYS`) | Encryption only: order contacts and tracking, operation results, correction proofs, session payloads, cookies, Studio and guest status cookies, receipt proofs | Add the old key to `APP_PREVIOUS_KEYS` (decrypt-only) and set a new `APP_KEY`. Pin `INTEGRITY_KEY` first. Never remove a previous key while any sealed row, backup or open session still uses it. Open sessions, review proofs and previews issued under the old key simply ask for sign-in or review again |
| `INTEGRITY_KEY` | Stored digests that must never change: payment-correction seals, coupon digests, legacy `phone_index`, `order_names`, `orders.duplicate_key`; default passkey user handle | Never rotated. Before the first `APP_KEY` rotation set it to the original `APP_KEY` value. Boot refuses `APP_PREVIOUS_KEYS` without it |
| `PASSKEY_HANDLE_KEY` | WebAuthn user handle | Optional. Defaults to `INTEGRITY_KEY`, then `APP_KEY`. Never change it after enrolment |
| `LOOKUP_KEYS` (`version:base64:…`, comma separated) | Versioned search and duplicate projections (`lookup_digests`, `order_duplicates`) | New version, then `lookup:index create/build/activate` (section 7). Keep the active version configured; retired versions may be removed afterwards |
| `GUEST_COPY_KEY` (+ `GUEST_COPY_PREVIOUS_KEYS`) | Sealed copies of guest links; must differ from every other key | Add the old key to `GUEST_COPY_PREVIOUS_KEYS`, set the new key, run `guest:reseal` then `guest:reseal --apply`. Remove the previous key only after a run reports 0 unreadable |
| `GUEST_RESTORE_EPOCH` | Validity epoch of guest links | Raise it only after a restore. The database floor (`ops_state.guest_epoch_floor`) only rises, and a lower configured epoch pauses guest access with 503 |
| Short-lived proofs | Quote, edit, offer, site and ledger preview fingerprints stay on `APP_KEY` | Expire naturally; a rotation only asks for review again |

Boot (`Keys::check`) refuses malformed keys and any key reused across the encryption, guest and lookup domains. Sealed history is never re-encrypted or rewritten by any rotation.

## 7. Lookup generations (search and duplicate index)

Generation 0 is the legacy index under `INTEGRITY_KEY`; readers use it until a generation is active. A generation moves only forward (`building → active → retired`; SQL triggers refuse deletion or any other change).

1. Add the new version to `LOOKUP_KEYS` on every server, then `php artisan lookup:index create <v>`. It waits for open order writes; every later write also maintains the new generation.
2. `php artisan lookup:index build <v>` is a dry run: each sealed contact is decrypted and checked against its legacy index, and nothing is written. A wrong key or a mismatched row stops with the revision id only.
3. `php artisan lookup:index build <v> --apply [--batch=200] [--batches=50]` projects in bounded transactions from a stored cursor. Interrupted runs resume where they stopped. Repeat until `0 remaining`.
4. `php artisan lookup:index activate <v>` waits for open order writes, proves every revision and current order is projected, then switches search and the duplicate signal at once and retires the previous generation.

If the active key is missing or wrong, Studio search and order lists pause with 503 instead of falling back. Sealed revisions, legacy digests and creation flags are only read.

## 8. Owner emergency access

All actions run from a server shell after the custodian has verified the owner independently. No code, phone or password path signs anyone in. Each action is one transaction and is recorded in `security_events`.

- `php artisan owner:access list` shows passkey ids, names and dates, and the number of signed-in sessions.
- Phone lost, backup passkey still held: the owner uses Studio “revoke other keys and sessions” from the backup, or the operator runs `owner:access lock --keep=<backup id>`. Without `--keep`, `lock` revokes every session only and keeps all passkeys.
- Both devices lost: `owner:access recover` revokes every passkey and session, raises the owner epoch, and prints one enrolment grant valid for 10 minutes. Transfer it privately; the owner opens `/enrol` on a verified new device and adds a backup passkey straight away. A lost or expired grant needs another `recover`.
- Stop if the owner's identity cannot be established. A restored database never revives old sessions: a restore raises the owner epoch and cancels any open grant (section 9).
