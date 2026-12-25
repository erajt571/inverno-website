# Deployment runbook: shared cPanel hosting (Rabbie)

The one runbook for installing, checking, updating and rolling back Inverno on Rabbie's shared cPanel hosting. Nothing here has been deployed, purchased or activated. Buying hosting, changing DNS, deploying and opening checkout each need the owner's separate, explicit approval.

- What the provider must supply: [the Rabbie checklist](rabbie-checklist.md).
- Keys, cleanup, backup format, restore steps and incidents: [the operations reference](p5a-operations.md).
- What must still be proven on the real host and devices: [the qualification checklist](p6-qualification.md).

Roles: the **business owner** approves and supplies facts. The **technical custodian** (Eraj) holds keys, recovery and backups and runs every host step.

Every command below runs in cPanel's Terminal or over SSH. cPanel's plain `php` is often another version, so set the PHP 8.4 program once per session. The usual cPanel path is shown; confirm it with `-v`:

```sh
PHP=/usr/local/bin/ea-php84; $PHP -v
```

## 1. Names and folders

| Name | Use | Setting |
|---|---|---|
| `getinverno.com` | Shop, checkout, private order status, `/health` | `SHOP_HOST` |
| `www.getinverno.com` | Redirected to `getinverno.com` by `public/.htaccess` | — |
| `studio.getinverno.com` | Studio and its passkeys | `STUDIO_HOST`. Final before the first enrolment (PK-01): a later change needs every passkey enrolled again |

```
~/inverno/
  releases/<commit>-<UTC time>/   one verified artifact per install
  shared/.env                     configuration and keys (a regular file, mode 600)
  shared/storage/                 private media, logs and caches, used by every release
  current -> releases/<commit>-<UTC time>
~/inverno-backups/                encrypted backups (mode 700)
```

Both names use the same document root: `~/inverno/current/public`. Nothing else is ever inside a web root. `releases/`, `shared/.env` and `shared/storage` must be real, not links: the installer refuses links there.

## 2. Create the databases and users

In cPanel, open **Database Wizard** (or Manage My Databases). cPanel puts the account name in front of each name.

| User | Privileges on the Inverno database | Used by |
|---|---|---|
| `account_app` | SELECT, INSERT, UPDATE, DELETE | The website (`DB_USERNAME`) |
| `account_backup` | SELECT, INSERT, UPDATE, DELETE, TRIGGER | Cron and backups only (`BACKUP_DB_USERNAME`) |
| `account_migrate` | ALL PRIVILEGES | Typed for `migrate` only. Never stored on the server |

The database's character set must be `utf8mb4` with collation `utf8mb4_unicode_ci`. Check and, on a new empty database, set it in phpMyAdmin (Operations, Collation).

## 3. Create the private backup bucket

A shared host has one disk, so a backup kept only there is lost with the server.

**Approval first.** Backups hold customer names, phones and addresses. They are encrypted before they leave the server, but R2 stores them outside Bangladesh. Before any real customer data exists, the owner must approve that location after the legal review (LG-02). Until then use the bucket with synthetic data only, or leave `BACKUP_COPY_ENDPOINT` blank. If it is not approved, the custodian downloads each day's backup folder to an approved place in Bangladesh, and old ones on the server are removed by hand ([section 7](#7-cron)).

In Cloudflare R2:

1. Create a bucket for backups only. Leave public access (custom domain and r2.dev) off. Never reuse a bucket that serves public images.
2. Create an API token with **Object Read & Write**, limited to that one bucket.
3. Recommended: add a bucket lock rule of 30 days, so a stolen server key cannot delete or replace recent backups, and a lifecycle rule that deletes objects after the retention period the owner approves.

Each backup is a full copy, up to four a day. Expected storage is about the size of one backup × 4 × the days kept. Read the real size from the first backup and check R2's current price before choosing the days.

The server never holds the decryption key. Create the backup keys offline as in [operations section 9](p5a-operations.md#9-encrypted-backup).

## 4. Write the configuration

```sh
mkdir -p ~/inverno/shared/storage/{app/private,framework/views,framework/cache,logs} ~/inverno-backups
chmod 700 ~/inverno/shared ~/inverno-backups
```

Copy `application/.env.production.example` to `~/inverno/shared/.env`, fill it in, then `chmod 600 ~/inverno/shared/.env`. The key table is in [operations section 6](p5a-operations.md#6-key-inventory). Generate each 32-byte key separately:

```sh
$PHP -r 'echo "base64:".base64_encode(random_bytes(32)), PHP_EOL;'
```

- `APP_RELEASE` is the approved commit.
- `DB_HOST=localhost`. A name lookup is not covered by the connect timeout.
- `BACKUP_PATH`, `BACKUP_DB_*` and `BACKUP_COPY_*` come from steps 2 and 3.
- `CHECKOUT_ENABLED=false` and `CHECKOUT_APPROVED_RELEASE` blank.

## 5. Build and stage the release

The server installs a finished artifact. It needs no Composer, Node or build tools. On the custodian's computer, at the reviewed commit:

```sh
sh dev/release.sh <commit>
```

This builds the committed `application/` folder, never the working tree, in the pinned image: locked packages without development packages, security audits and built assets. It prints the commit, the tree and the archive's SHA-256. Record all three with the owner's approval, somewhere that does not travel with the archive. That recorded SHA-256 is the **trusted digest**. The `.sha256` file beside the archive is only a transfer check.

Copy the archive, its `.sha256` and `dev/install-release.sh` to the home folder (SFTP or File Manager). Then, typing the three values from the approval record:

```sh
INVERNO_PHP=$PHP INVERNO_APPROVED_COMMIT=<commit> INVERNO_APPROVED_TREE=<tree> INVERNO_TRUSTED_SHA256=<digest> \
  sh install-release.sh ~/inverno inverno-<12 hex>.tar.gz
```

It verifies a private copy of the archive before unpacking it, refuses links, special files and outside paths, and refuses unless the release names exactly the approved commit and tree and every file matches `SHA256SUMS`. Each run makes a fresh `releases/<commit>-<UTC time>` folder. Nothing live changes, and any refusal leaves `current` as it was.

It ends with the read-only host probe. Every line is `ok`, `gap` or `check`. **Fix every `gap` before going on**: the switch in step 6 refuses while one remains. Then test the two things that write:

```sh
cd ~/inverno/releases/<folder> && $PHP artisan ops:probe --durability --copy
```

`--durability` writes and removes one small file in `BACKUP_PATH`. `--copy` sends one small object to the bucket, which proves outbound HTTPS and the token.

## 6. Install the database and go live

First installation, or an update inside the approved window:

1. **Update only.** Run `$PHP artisan down` in `~/inverno/current`, [drain the background work](#drain-background-work-before-a-deployment-or-migration), then run `$PHP artisan ops:backup`. Verify that backup off the server with `ops:restore --verify-only` ([operations section 10](p5a-operations.md#10-isolated-restore-drill)).
2. Migrate from the staged folder with the migration user. The leading space and `read` keep the password out of the shell history:

   ```sh
   cd ~/inverno/releases/<folder>
   read -rs MIGRATE_PASSWORD
    DB_USERNAME=account_migrate DB_PASSWORD="$MIGRATE_PASSWORD" $PHP artisan migrate --force
   unset MIGRATE_PASSWORD
   ```

3. Check that `APP_RELEASE` in `shared/.env` is this commit. Repeat the step 5 command with `--switch` at the end. It verifies the archive again, installs another fresh folder, probes it and points `current` at it in one rename.
4. In `~/inverno/current` run `$PHP artisan config:cache`. For an update, **wait three minutes**, then run `$PHP artisan up`. PHP remembers for about two minutes where `current` pointed, so an earlier `up` could let the old release answer on the new database. Repeat `config:cache` after every later change to `shared/.env`.

First installation only, after step 4:

5. In cPanel, open **Domains**. Create `studio.getinverno.com` and set the document root of both names to `inverno/current/public`. Do this only now: cPanel creates a missing folder, which would take the place of the `current` link. If the main domain's root cannot be changed, ask Rabbie to set it, or replace an empty `public_html` with a link to `~/inverno/current/public`.
6. In **MultiPHP Manager** select PHP 8.4 for both names.
7. DNS, only with approval: point both names and `www` at the server, DNS-only (grey cloud) in Cloudflare. Run **SSL/TLS Status → AutoSSL** and wait for valid certificates on all three names. If the Cloudflare proxy is ever turned on, use Full (strict), never cache HTML, and set `TRUSTED_PROXIES` first ([operations section 1](p5a-operations.md#1-reverse-proxies-and-forwarded-headers)).

`public/.htaccess` sends HTTP and `www` to the HTTPS shop name, hides dot files and folder lists, and caches and compresses built assets. `public/.user.ini` asks for the PHP limits the website needs. No `php artisan storage:link`, queue worker or public storage folder is used.

## 7. Cron

One entry, in cPanel **Cron Jobs**, every five minutes. Write the PHP path in full:

```
*/5 * * * * cd $HOME/inverno/current && /usr/local/bin/ea-php84 artisan ops:cron
```

Each run does whatever is due, in one short process, and ends. There is no worker to keep alive, and nothing starts another process.

| Job | Due | Only when |
|---|---|---|
| Cleanup of expired sessions, locks and counters | Every 15 minutes | Always |
| Encrypted backup | Every 6 hours | `BACKUP_ENABLED=true` |
| Copy of the newest backup to the bucket, after checking its signature, name and encrypted files | Within 15 minutes of a backup | `BACKUP_COPY_ENDPOINT` is also set |

- Any interval works. A missed run is caught up by the next one, whatever the minute.
- Overlapping runs never do a job twice: one of them claims it in the database.
- A failed job is tried again after 5, 10, 20 minutes and so on, up to its normal interval.
- If the host kills a run, its claim expires (cleanup 10 minutes, backup and copy about 2 hours) and the next run does the job again. A half-written backup is removed first.
- It prints nothing when all is well. Set the cron email in cPanel, so a message always means a failure. `$PHP artisan ops:status` names it.

**The server removes no backup by itself.** Each backup is a full copy, up to four a day, so watch the free space (`$PHP artisan ops:probe`). Below `BACKUP_MIN_FREE_MB` no new backup is written and Status reports it. To free space, by hand:

1. For each folder to remove, download its four files, from the server or the bucket, and check them off the server with `ops:restore --verify-only`.
2. Remove that folder. Never remove the two newest. After the retention period has legal approval, `ops:backup --prune --apply` (with `BACKUP_RETENTION=true`) removes those outside it instead. It does not check the bucket, so step 1 comes first.

Only the newest backup is copied. One that a newer backup overtook before it was copied stays on the server only. `ops:status` gives the age of the data in the newest backup here and in the newest confirmed copy: attention after 8 hours, critical after 24. A copy is confirmed when it is sent and is not checked again.

A backup is published, confirmed as copied or deleted by hand only while its run holds a two-hour lease. A run that lost it stops and is tried again.

### Drain background work before a deployment or migration

`artisan down` stops cron starting work. It does not stop a run that has already begun.

1. In `~/inverno/current`, run `$PHP artisan down`.
2. Run `ps x | grep '[a]rtisan ops:'` until it prints nothing. Do not rely on a fixed wait: a backup or a copy can take long. Also let any restore or upload in progress finish.
3. Only then back up, migrate, switch or roll back, and keep the site down until `artisan up`.

If a run must be stopped, `kill` its process. Nothing half-written is published: the next run removes it and starts again, up to two hours later when its lease has expired. Until then `ops:backup` may answer that another backup holds the lease.

## 8. Enrol the owner's passkeys

On the final Studio name, over HTTPS, with the owner's phone in hand:

1. `$PHP artisan studio:enrol` in `~/inverno/current` prints one short-lived grant. Pass it to the owner privately.
2. The owner opens `https://studio.getinverno.com/enrol` on the phone, enters it and creates the passkey.
3. The owner adds a second passkey on another device at once.

A lost phone or lost passkeys: [operations section 8](p5a-operations.md#8-owner-emergency-access).

## 9. Verify

```sh
cd ~/inverno/current && $PHP artisan ops:probe && $PHP artisan ops:status
```

From outside the server:

- `https://getinverno.com/health` answers 200. `http://getinverno.com` and `https://www.getinverno.com` redirect to `https://getinverno.com`.
- `https://getinverno.com/.env`, `/storage/logs/` and `/RELEASE.json` answer 403 or 404.
- `/checkout` says that checkout is closed.
- In Studio, upload one 8 MB photo and one prepared film. A refusal with no reason shown usually means the host's firewall (ModSecurity) limits request bodies: ask Rabbie to allow 16 MB bodies on the Studio name.
- After the first backup, find its four files in the bucket. Download them, and verify them off the server with `ops:restore --verify-only`.

Logs are in `~/inverno/shared/storage/logs/inverno-<date>.log`, two weeks, with error types and codes only. Add an external uptime check on `/health`.

## 10. Films

The website stores films as uploaded. It never converts video.

- Upload an **upright MP4 in H.264**, 1–20 seconds, 480 to 1080 pixels wide, up to 8 MB. Phones, Instagram's browser and computers all play it.
- iPhone: before filming, choose Settings → Camera → Formats → **Most Compatible**. A clip filmed as HEVC (High Efficiency) is refused with that instruction. To use an existing clip, export it from a video editor as MP4 (H.264), 1080p.
- Export the clip fresh from a video editor if it was ever trimmed on a phone (see section 15).
- For the fastest opening on mobile data, upload the same film in several sizes together, one of them 480 wide and about 1.5 MB. `scripts/Prepare-InvernoFilm.ps1` makes the three Edition II sizes on the custodian's computer. It needs FFmpeg there, never on the server.
- Studio keeps only the picture. Sound, location, device, dates and titles are removed, and a clip that hides more than about half a second of trimmed-away footage is refused.
- Keep the original file. Studio does not store it.
- A film stays private until the owner confirms permission. Withdrawing permission shows the poster at once. A replaced film stays in private storage for the published history.

## 11. Restore

Follow [operations section 10](p5a-operations.md#10-isolated-restore-drill). On this host:

- Download the backup's folder from the bucket: `database.bin`, `media.bin`, `manifest.json` and `manifest.sig`, into one folder named with the backup id. A folder without `manifest.json` is an incomplete copy.
- Practise on the custodian's computer or another isolated MariaDB 11.4 server, never over the live database. For a real recovery, create a new empty database and a user limited to it with ALL PRIVILEGES, and run the restore from a staged release folder that has no cached configuration.
- Type `BACKUP_SECRET_KEY` for that one command, as in step 6.2. Never write it into `shared/.env`: Status turns critical if it is there.
- Afterwards change `DB_DATABASE` in `shared/.env`, move the restored media into `shared/storage/app/private/catalogue`, run `config:cache` and continue at the re-enrolment step.

## 12. Roll back

Run `$PHP artisan down` in `current` first, [drain the background work](#drain-background-work-before-a-deployment-or-migration), and run `$PHP artisan up` at the end. If the new release ran **no migration**, point `current` back at the previous folder in one rename. That folder was verified when it was installed:

```sh
cd ~/inverno && ls -d releases/*/
ln -s releases/<previous folder> current.next && mv -T current.next current
```

Set `APP_RELEASE` back to that commit in `shared/.env`, run `$PHP artisan config:cache` in `current`, wait three minutes and repeat section 9. Checkout closes by itself, because its approval names another commit.

If a migration ran, prefer a forward fix. Otherwise restore the backup from step 6.1 into a new database (section 11). Never run `migrate:rollback` on real data: migrations refuse to discard protected history.

Keep the previous release folder until the new one is accepted. Delete older ones by hand.

## 13. Open checkout (LG-04), a separate approval

Checkout opens only when `CHECKOUT_ENABLED=true`, `CHECKOUT_APPROVED_RELEASE` equals the deployed `APP_RELEASE`, and the guest key, restore epoch, order terms and delivery zones are all valid. A new release is closed until it is approved itself.

- First drill the same release on access-restricted staging: its own name, database, storage and keys, and synthetic orders only. Verify that checkout stays closed with the switch off, with a blank approval and with another commit's approval. Then verify mapped and unmapped delivery, one full cash-on-delivery order through Studio, the private receipt, and that a repeated submit makes one order. Close it again.
- In production, after the owner approves that exact commit, set both values, run `config:cache` and check `/checkout`.
- To close it: `CHECKOUT_ENABLED=false`, clear `CHECKOUT_APPROVED_RELEASE`, `config:cache`, check the closed page. Do this before every update and rollback.

## 14. Rehearse without a host

```sh
sh dev/release.sh <commit> && sh dev/shared-host/run.sh <commit>
```

This installs the real artifact with these steps in throwaway containers that act like a shared host: one ordinary account, Apache with PHP-FPM, no FFmpeg or pcntl, process functions disabled, cPanel's starting limits, the three limited users and the binary log on. It proves the steps, not the provider. Only section 9 on the real account does that.

## 15. Known limitations and precautions

Deferred from the 2026-12-23 review of PR #17 by the owner's direction. Deferring them does not accept the risk for launch.

| Limitation | Precaution until fixed |
|---|---|
| A film's decoder settings and picture units are copied without being decoded or validated as H.264. | Upload only films you exported yourself. Watch each one in Studio before confirming permission. |
| A clip trimmed by up to about half a second can keep those frames in the file. | Export a fresh, fully trimmed file from a video editor. Never rely on a phone's trim to remove something private. |
| Permission is not confirmed separately for each size, and Studio does not check that the sizes show the same picture. | Make all sizes from one source and watch each before confirming. |
| `ops:probe` does not strictly require PHP 8.4.28 or later with MariaDB 11.4.14, nor prove every grant, path and setting. | Check the versions and section 9 by hand on the real account. |
| The web rules are not limited to a fixed list of redirect hosts. | Set `SHOP_HOST` and `STUDIO_HOST` exactly and check the redirects in section 9. |
| Migrations were restored to MariaDB 11.4 in place. Only a new, empty MariaDB 11.4 database is supported; upgrading an existing or partially migrated database is untested. | Never point this release at an existing, partially migrated or demonstration database. |
| A rollback after a migration has not been rehearsed between two different releases. | Roll back only releases without a migration; otherwise fix forward or restore into a new database. |
| The lease check and the publication that follows it are two steps, not one. | Do not run `ops:backup` by hand while cron is running it, and drain before changes. |
