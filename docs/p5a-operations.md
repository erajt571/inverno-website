# Operations reference (portable, pre-staging)

Installation, cron, updates and rollback on the host are in [the deployment runbook](deployment.md). This reference covers keys, cleanup, backup, restore and incidents. It covers synthetic, portable qualification only. It is not evidence for a real host, device, carrier or provider. Production deployment, real data, live payments, checkout activation and film publication stay separately gated.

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

Cron runs the cleanup every 15 minutes through `ops:cron` ([runbook section 7](deployment.md#7-cron)).

## 4. Diagnostics and status

- Logs keep only an exception class or an exact allowlisted code (`App\Logging\SafeLog::CODES`). Messages, context and extra fields are dropped.
- `security_tallies` holds hourly counts of refused sign-ins, throttled sign-in and enrolment windows and throttled shop windows: no address, device, token or payload.
- `ops_heartbeats` records the latest success and failure time of cleanup, backup and the backup copy, when each is next due, its attempts and its lease, using the database clock.
- `php artisan ops:status [--json]` reports clock skew, cleanup, backup, backup copy, recorded notices and refused access. Exit code 0 normal, 1 attention, 2 critical. A missing record is never reported as normal.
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

Order writes read the writable and active generations from the `lookup_state` row they share-lock (`create` and `activate` update it under their exclusive lock). That locking read is current even when the writer's own snapshot is older, so a write that began before a `create` or `activate` still maintains and checks the new generation, and stops with 503 if its key is missing. A build locks its batch of order headers before reading revisions. A missing or malformed `generations` value stops every order write with 503; only an empty list (before the first generation) uses the legacy index. An order edit, a build and an activation can meet in a lock cycle (and the edit's foreign-key check on the generation row can meet the build again); MariaDB rolls one back and its transaction retries, at most three attempts. A refused activation reports the generation incomplete: run `build` and `activate` again.

## 8. Owner emergency access

All actions run from a server shell after the custodian has verified the owner independently. No code, phone or password path signs anyone in. Each action is one transaction and is recorded in `security_events`.

- `php artisan owner:access list` shows passkey ids, names and dates, and the number of signed-in sessions.
- Phone lost, backup passkey still held: the owner uses Studio “revoke other keys and sessions” from the backup, or the operator runs `owner:access lock --keep=<backup id>`. Without `--keep`, `lock` revokes every session only and keeps all passkeys.
- Both devices lost: `owner:access recover` revokes every passkey and session, raises the owner epoch, and prints one enrolment grant valid for 10 minutes. Transfer it privately; the owner opens `/enrol` on a verified new device and adds a backup passkey straight away. A lost or expired grant needs another `recover`.
- Stop if the owner's identity cannot be established. A restored database never revives old sessions or passkeys: a restore removes every passkey in the copy, raises the owner epoch and cancels any open grant, and the owner re-enrols through `owner:access recover` (section 10).

## 9. Encrypted backup

`php artisan ops:backup` writes one backup folder. It runs every six hours from cron once `BACKUP_ENABLED=true`, aiming for a loss window of at most six hours. That is an aim, not a guaranteed recovery point: a failed or missed backup widens the window, so Status warns after 8 hours without a successful backup and is critical after 24, the maximum target.

- Content: one consistent `REPEATABLE READ` snapshot of every table's schema and rows, every trigger, the migration list and the release id (`APP_RELEASE`), plus every private media object the snapshot retains: each photo file in `media_files`, and each film in `studio_films`: its list of sizes and every size's clean copy. One digest must always have one length. Sessions, cache and cache locks are recreated empty, never copied. Views, routines or events stop the backup (`schema`) because the format does not cover them. Three kinds of file sit outside this content and are recovered differently (see "Recovery of files outside the backup" below).
- Encryption: a fresh random key per backup encrypts `database.bin` and `media.bin` as authenticated libsodium secretstreams, so tampering, reordering and truncation are all detected. Format 2 streams each media object as a header (digest and length) followed by 1 MiB chunks, hashed as they are read, so the largest accepted film (8 MiB) round-trips within the pinned 128 MiB PHP memory limit. That key is sealed to `BACKUP_PUBLIC_KEY` (X25519). `manifest.json` lists table row counts and hashes, media digests, part hashes and the sealed key, and is signed with `BACKUP_SIGNING_KEY` (Ed25519). The server can create backups but cannot read them: `BACKUP_SECRET_KEY` stays offline with the custodian, and Status is critical if it is ever configured on a server that runs backups.
- Atomic completion: everything is written to `.partial-<id>`, flushed, re-read and hash-checked, then published by one rename. A failure removes the partial folder, records a short code in `ops_backups` and the backup heartbeat, and never leaves a folder that looks complete.
- Fail safe: a second run while one holds the two-hour lease stops (`overlap`); a run that finds an earlier one killed marks it `interrupted` and removes its partial folder; a lost lease before publication stops (`lease`); a database clock earlier than the last backup stops (`clock`); a missing or unwritable destination, or free space below `BACKUP_MIN_FREE_MB` (default 512), stops (`disk`); a missing or damaged media object stops (`media`); a database user without the TRIGGER privilege on the schema stops (`grants`).
- Grants: without TRIGGER, MariaDB leaves trigger bodies unreadable and refuses `SHOW CREATE TRIGGER`, so a backup would fail or miss the immutability guards. The backup therefore checks the grant first. The user that runs `ops:backup` needs, directly on the schema (not through a role), select plus TRIGGER, and insert, update and delete for its own bookkeeping (`ops_backups`, heartbeats, the cache lock). TRIGGER also permits creating and dropping triggers, so use the dedicated backup user (`BACKUP_DB_USERNAME`), which only `ops:cron`, `ops:backup` and the probe adopt, rather than widening the website's user. Qualifying this on the chosen host is a separate step.
- Lock order: media objects are staged and written before the database transaction that references them, and never change afterwards. The backup reads the database snapshot without locking rows, so owner and guest writes continue; it then copies the referenced objects under the media store lock, which maintenance and quarantine also take first. No freeze is needed.
- Not backups: CSV or spreadsheet exports, a database dump without triggers, or any copy in a public or shared bucket.
- Manifest contents, exactly: format, backup id, snapshot time, release id, migration list, each table's row count and hash, each media object's digest and length, each part's hash and size, and the sealed key. No host names, configuration, versions or secrets are recorded. The guest restore floor and lookup generations are ordinary rows inside the encrypted database part; record the environment separately if a drill needs it.
- Destination: `BACKUP_PATH` is a folder on the server. A shared host has one disk, so the independent copy is a private R2 bucket (`BACKUP_COPY_*`, [runbook section 3](deployment.md#3-create-the-private-backup-bucket)). `ops:cron` sends the newest verified backup, only after its manifest signature, its id and both encrypted files check out: each part is sent once over HTTPS, and confirmed by R2's own MD5 and size. The manifest goes last, so a folder in the bucket without one is incomplete. An interrupted copy sends only the parts still missing. The files are already encrypted and signed, so R2 cannot read them.
- Disk use: nothing removes a backup by itself, on the server or after a copy. Free space by hand ([runbook section 7](deployment.md#7-cron)). The bucket keeps copies until its own lifecycle rule.
- Retention (provisional, subject to legal review): keep the newest verified backup of each of the last 14 days, 8 weeks and 3 months, and never the newest one. `ops:backup --prune` lists candidates. Deletion runs only with `--apply` and `BACKUP_RETENTION=true`, and only on backups recorded as verified.

Key setup on a trusted offline machine (once):

```sh
php -r '$b = sodium_crypto_box_keypair(); $s = sodium_crypto_sign_keypair();
echo "BACKUP_PUBLIC_KEY=", base64_encode(sodium_crypto_box_publickey($b)), "\n";
echo "BACKUP_SECRET_KEY=", base64_encode(sodium_crypto_box_secretkey($b)), "   # offline only\n";
echo "BACKUP_SIGNING_KEY=", base64_encode(sodium_crypto_sign_secretkey($s)), "\n";
echo "BACKUP_VERIFY_KEY=", base64_encode(sodium_crypto_sign_publickey($s)), "\n";'
```

Store the secret key in at least two offline places held by the custodian (for example a password manager and a printed sealed copy). Without it no backup can be restored.

Recovery of files outside the backup (corrected in P5B B2; the earlier text said prepared sources were rebuilt from Git, which is wrong):

| Kind | Examples | In Git | In the backup | Recovered by |
|---|---|---|---|---|
| Repository-derived artifacts | `vendor/`, `node_modules/`, `public/build/` | No (ignored), but fully determined by tracked files | No | Rebuilding from the reviewed commit: `composer install --no-dev`, `npm ci`, `npm run build` |
| Privately custodied prepared sources | `storage/app/prepared/` (prepared Edition II images and `sources.json`), `storage/app/edition/` (prepared Edition II cuts and `manifest.json`) | No (ignored by `storage/.gitignore`) | No | Only from the custodian's private, access-controlled copy, checked against the hashes in `sources.json` and `manifest.json`. They cannot be recovered from Git or from a backup. Losing every private copy loses them |
| Imported media | Photo files in `media_files`, every size of each film in `studio_films` | No | Yes, in `media.bin` | `ops:restore` (section 10) |

Imported media is the only one of the three that a backup restores. A photo imported from a prepared source is covered once imported, but the prepared source itself is not. The custodian keeps at least two private copies of the prepared sources, separate from the backups. Their location, access and rights are custody and rights gates that P5 has not qualified.

## 10. Isolated restore drill

Never restore over a live database or media folder. Use a separate host or at least a separate database and folder.

1. Create an empty database and a database user limited to it, and set `RESTORE_DB_DATABASE` (plus host and user if different) and `BACKUP_SECRET_KEY`, `BACKUP_PUBLIC_KEY` and `BACKUP_VERIFY_KEY` on the restore host only.
2. `php artisan ops:restore <folder> --verify-only` authenticates the signature, unseals the key and reads every byte, checking every row count, hash and media digest. Nothing is written. A wrong key (`key`), edited manifest (`signature`), changed or truncated file (`corrupt`, `truncated`) or missing file (`missing`) stops here.
3. Choose the guest epoch from the custodian's own record of every `GUEST_RESTORE_EPOCH` ever used: the next number above all of them, never one used before, even when restoring the same or an older backup again. Keep that record offline with the backup keys, and write the new number down before the restore.
4. `php artisan ops:restore <folder> --media=<empty folder> --guest-epoch=<next>` repeats the check, refuses the live database, a non-empty database and an unsafe media folder (`target`), and refuses an epoch that is not above every epoch in the snapshot and the `GUEST_RESTORE_EPOCH` the restore host runs (`epoch`). The media folder is compared as a canonical path, resolved through its deepest existing parent when it does not exist yet. It is refused when it is, contains or lies inside the live media root through any alias or link, when it is itself a link, or when it exists and is not an empty folder; a genuinely separate folder is accepted whether or not the live root exists. These checks run before anything is written. It then creates the tables, loads the rows with foreign-key checks deferred, and creates the triggers last, so historical rows are never re-validated as new writes. Each media object is written to a temporary file and published once its length and digest match; a refused object leaves no temporary file. The rows' retained objects must equal the restored objects.
5. Fencing happens as the rows are inserted, never afterwards, so no interruption can expose snapshot state. Sessions, cache, locks, heartbeats and every passkey are verified but not loaded. The state row enters paused, with the supplied epoch as its guest floor and no completion marker, even when the backup came from a copy that was itself restored and resumed. The owner epoch enters raised and any enrolment grant enters cancelled. Only after every row, trigger and object is verified does the last write record `restored_from`, the completion marker. Nothing issued before the snapshot works against the copy: owner sessions, passkeys (including one revoked after the snapshot), guest links, status cookies and receipt replays. Guest links are replaced by the owner after verifying the requester.
6. The command prints the elapsed time and the epoch. Set `GUEST_RESTORE_EPOCH` to exactly that epoch and move the media folder to `storage/app/private/catalogue`. After the custodian verifies the owner independently, run `php artisan owner:access recover` on the copy; the owner enrols a new passkey at `/enrol` and adds a backup straight away. Check Studio (orders, search, balances, settlements, stock, film and media rights), then run `php artisan ops:resume`. It checks for itself that `GUEST_RESTORE_EPOCH` equals the recorded epoch, that a passkey was enrolled after the restore with no grant outstanding, and that every retained media object is present and intact. It names the first step still outstanding, then asks for confirmation. Until then every write, retry and checkout answer 503 or stop, and Status is critical.
7. Reconcile anything after the snapshot from its source (Instagram messages, REDX records, payment evidence) by entering it again. A retry of an order already in the snapshot returns no second order; a lost order entered again is idempotent under its new key.

Synthetic drills restore the whole test history in seconds (`storage/logs/p5a-drill.json`). The target for a real operator is a restore within 4 hours, to be measured on the chosen host. After moving the media folder, run `php artisan catalogue:media-audit` (report only) before resuming.

An interrupted restore leaves a paused copy with no `restored_from` (or no state row at all). On it nothing signs in, `owner:access recover` and enrolment refuse, `ops:resume` refuses, guest epochs answer 503 and Status is critical. Drop that database and restore again. Run a timed drill at least monthly and after every schema change, and record the elapsed time.

## 11. Clock and resilience

- All times are UTC from the database clock. Studio shows dates in Asia/Dhaka and filters days by Dhaka midnight converted to UTC. Status is critical when application and database clocks differ by more than 5 seconds; keep NTP enabled on every host.
- A missed cron run shows as attention after the thresholds above, never as normal, and the next run catches up.
- REDX settlement rows already fail closed with 409 when their sequence is out of order (`RedxBook`); a restore preserves the sequences exactly, and a backward clock stops the next backup.

## 12. Staging and deployment recipe (private, manual)

There is no automatic deployment. Each step is run by the custodian, and production stays gated.

1. Three database users ([runbook section 2](deployment.md#2-create-the-databases-and-users)): a migration user (create, alter, drop, index, references, trigger on the application schema) used only while migrating, and an application user with select, insert, update and delete only. Neither has global privileges or access to other schemas. The restore user is limited to the restore schema. Cron and the backup run as their own user with select, insert, update, delete and TRIGGER on the schema (section 9).
2. Private staging uses its own database, media folder, keys and host names, synthetic data only, and `CHECKOUT_ENABLED`, `BACKUP_RETENTION`, `OPS_MONITOR` off unless that step is being qualified.
3. Deploy: [the deployment runbook](deployment.md), sections 5 and 6.
4. Rollback ([section 12](deployment.md#12-roll-back)): prefer a forward fix. Application code can return to the previous release when no migration ran. Migrations refuse to discard protected history, so a database rollback means restoring the pre-deploy backup into a new database (section 10) and switching to it, never `migrate:rollback` on populated data.
5. Monitoring: an external uptime check on `/health`, a daily look at `ops:status` (or `OPS_MONITOR=true` for the Studio line), and the cron email, which arrives only when a job failed.

## 13. Incident runbook (owner as custodian)

| Signal | First action |
|---|---|
| `/health` 503 | Check that the database is running and reachable; nothing else changes until it answers |
| Backup attention or critical | Run `ops:backup` by hand and read the short code; fix disk, path, keys or clock; check the cron entry |
| Clock critical | Fix NTP on the host before any other work |
| Sign-in refusals line | If it was not the owner, `owner:access lock`, then sign in again with a passkey |
| Lost phone | Use the backup passkey to revoke other keys and sessions, or `owner:access lock --keep=<backup id>` |
| Both passkeys lost | Verify identity independently, then `owner:access recover` (section 8) |
| Suspected key exposure | Rotate the affected key (section 6) and record it; for `BACKUP_SIGNING_KEY` also replace `BACKUP_VERIFY_KEY` on the restore host |
| Data loss or corruption | Stop writes (maintenance), restore the latest verified backup into a new database with the next custodied guest epoch (section 10), re-enrol the owner, reconcile from source records, then resume |

Stop and ask for help whenever the owner's identity or the integrity of a backup cannot be established.
