# P6 deployment preparation

Preparation only. Nothing here has been deployed, procured, registered or activated. Each step that changes a live system needs its own explicit approval from the owner at an exact commit. The general recipe is [the P5A runbook, section 12](p5a-operations.md#12-staging-and-deployment-recipe-private-manual). This document adds the release artifact, the host layout and the P6 checks.

Roles: the **business owner** approves and supplies facts. The **technical custodian** (Eraj) holds keys, recovery and backups and runs every host step. The **writer** (Claude Code) prepares tooling and evidence.

## 1. Host names (proposal)

getinverno.com is registered (owner-confirmed, planning 2026-12-18). The charged amount, renewal settings, DNS, TLS and registrar configuration are not yet verified, and brand clearance is not certified. DNS and deployment are not authorised. The host names below are the plan for that domain.

| Name | Use | Setting |
|---|---|---|
| `getinverno.com` | Shop, checkout, private status, `/health` | `SHOP_HOST` |
| `www.getinverno.com` | Redirect to `getinverno.com` at the web server. The application does not answer it | — |
| `studio.getinverno.com` | Studio and the passkey relying party | `STUDIO_HOST`. Final before the first owner enrolment (PK-01). A later change needs every passkey enrolled again |

DNS for both application names stays DNS-only by default, with TLS at the origin (build baseline B06). A public media name stays reserved for the separate R2 decision. This release does not use one.

## 2. Layout on a shared host

```
~/inverno/
  releases/<commit>-<UTC time>/   one freshly verified artifact per install run (read-only once staged)
  shared/.env            a regular file from application/.env.production.example, real values from the secret store
  shared/storage/        a real folder: storage/ for every release (private media, logs, framework cache)
  current -> releases/<commit>-<UTC time>
```

`releases/`, `shared/.env` and `shared/storage` must be real paths, not links: the installer refuses a link at any of them.

The document root for both host names is `~/inverno/current/public`. If the panel cannot point a domain outside `public_html`, replace `public_html` with a link to `~/inverno/current/public`, and first confirm that the host follows links there. `.env`, `storage/`, `BACKUP_PATH` and every release folder stay outside the document root.

`BACKUP_PATH` is a folder on a different disk or mount from the database and media (`ops:probe` reports `backup-device`).

## 3. Build the release artifact

From a clean checkout, at the reviewed commit:

```sh
sh dev/release.sh <commit>
```

It builds that commit's committed `application/` folder, never the working tree, in the pinned image (PHP 8.4.28, Node 24.24.0, npm 11.21.3). It installs the locked Composer packages without development packages and runs the platform and security audits, builds the assets, and removes `node_modules`, tests and every `.env` file. The output is `local-only/releases/inverno-<12 hex>.tar.gz` and its `.sha256`. Inside the archive, `RELEASE.json` names the commit, tree, runtime versions and lockfile hashes, and `SHA256SUMS` lists every file. Nothing is uploaded.

The script ends by printing the commit, the tree and the archive's SHA-256. Record all three with the owner's approval for that exact commit, somewhere that does not travel with the archive. That recorded SHA-256 is the **trusted digest**. The `.sha256` file next to the archive is only a transfer check: it moves with the archive, so whoever can change one can change the other.

## 4. Stage on the host

Copy the archive, its `.sha256` and `dev/install-release.sh` to the host over SSH or SFTP. Then run the following, typing the commit, tree and digest from the approval record, never from the copied `.sha256`:

```sh
INVERNO_APPROVED_COMMIT=<commit> INVERNO_APPROVED_TREE=<tree> INVERNO_TRUSTED_SHA256=<digest> \
  sh install-release.sh ~/inverno inverno-<12 hex>.tar.gz
```

Before unpacking anything, it copies the archive to a private staging folder. It refuses unless that copy's SHA-256 equals the trusted digest and the `.sha256` file agrees with it. It also refuses an archive that holds a link, a special file, an absolute path or a `..` path. After unpacking, it refuses unless `RELEASE.json` names exactly the approved commit and tree, the files present are exactly those in `SHA256SUMS` and each one matches, and no `.env` ships in the archive. It then links the shared `.env` and `storage/` and checks that these two links, pointing at the shared copies, are the only links in the release.

Each run installs a fresh folder, `releases/<commit>-<UTC time>`, and prints its path. It never reuses a release. If that path or `current.next` already exists in any form, including a dangling link, it refuses. Once the release is verified, it runs `php artisan ops:probe` from the new folder. The live release is not touched. On any refusal the staging folder is removed and `current` is unchanged (`dev/install-release-test.sh`). Remove old release folders by hand once they are no longer a rollback target.

## 5. Read-only host probe (HO-02, HO-06, RS-04)

```sh
php artisan ops:probe            # or --json for the evidence file
php artisan ops:probe --durability
```

Each line is `ok`, `gap` or `check`. The probe reads PHP, extensions, GD formats, process start, memory and post limits, the connect timeout, the database host lookup time, connect time, database version, the TRIGGER grant, engine and connection limits, free space and the backup disk's device, and the FFmpeg and ffprobe versions. A `check` line is something the CLI cannot see: the web server's PHP, cron, TLS and HTTP/2, where stderr goes, and the plan's limits. It exits 1 while any `gap` remains.

It writes nothing to the database, because its reads run in a `READ ONLY` transaction that is rolled back. It sends nothing anywhere except to the configured database, and it prints no key, password, user, host name, database name or path. Only `--durability` writes. It creates one 4 KiB file in a new folder inside `BACKUP_PATH`, syncs it, renames it, syncs the folder, removes both and reports whether each step worked (RS-04). It is not a load test (HO-04).

## 6. Database settings (HO-06)

- `DB_HOST=localhost`, or an address. The connect timeout does not cover a name lookup. In the B2 bench, a lookup of a stopped service took about 7.7 s per attempt. `ops:probe` reports `db-lookup`.
- `DB_CONNECT_TIMEOUT=3` (the default, inside the proposed 3–5 s). Without it the driver waits about 30 s per attempt.
- `FailFastConnector`: after one connect fails as unreachable, the rest of that request fails at once. Without it, Laravel's two retries made one query wait four timeouts, and `/health` took 12.2 s at a 3 s timeout. In the portable test, `/health`, `/shop` and a checkout placement each answer in about 3.1 s (503, 500, 500). The identical placement after recovery then creates exactly one order (`DatabaseOutageTest`).
- On the host, HO-06 is measured on isolated staging with its own database. Never stop a shared provider database.

## 7. Cron

```
* * * * * cd $HOME/inverno/current && php artisan schedule:run > /dev/null
```

Standard output is discarded. Errors still reach the cron mail of the custodian's account. Backups (`BACKUP_ENABLED`), the film worker (`FILM_WORKER`) and retention stay off until their own gates (RS-01, MD-01).

## 8. Deployment, only with approval

In the approved window, in this order:

1. Run `ops:backup`, then verify it off the server with `ops:restore --verify-only` (P5A section 10).
2. Run `php artisan down` from the current release.
3. Run `php artisan migrate --force` from the release staged in section 4, with the migration user's credentials supplied for that command only.
4. Set `APP_RELEASE=<commit>` in `shared/.env`. Then run the section 4 command again with `--switch` at the end. It verifies the same archive again, installs another fresh folder and repoints `current` at that folder, the one it has just verified, in one rename. It refuses, and leaves `current` unchanged, if any section 4 check fails or the probe reports a gap or cannot run (`dev/install-release-test.sh`).
5. Run `php artisan config:cache` and `php artisan up` from `current`.
6. Check `/health` (200), `php artisan ops:status` and `php artisan ops:probe`. From outside, run `curl -sS -o /dev/null -w '%{http_version} %{http_code}\n' https://getinverno.com/health`.

Deploy with `CHECKOUT_ENABLED=false` and `CHECKOUT_APPROVED_RELEASE` blank. Deploying the site and opening checkout are separate approvals.

### Checkout qualification and activation (LG-04)

- On the selected host, qualify the same release on access-restricted staging with its own hostnames, database, storage and keys. Use synthetic terms, delivery zones, stock and orders. Use production-mode configuration there to exercise the production checkout gate. Start with checkout closed. For the synthetic run only, set the staging switch to true and its approved release to the staged `APP_RELEASE`.
- Verify that checkout stays closed with the switch off, with a blank approval, and with an approval for a different release. On the restricted copy, verify mapped and unmapped delivery, the full COD order through Studio, private receipt and status, and a submit retry that produces only one order. Check that closing checkout blocks new orders while committed receipts remain reachable. Remove the staging approval and close checkout after the drill.
- On production, keep both defaults through deployment and host qualification. After LG-04 approval for the exact deployed commit, set `CHECKOUT_APPROVED_RELEASE` to that `APP_RELEASE` and `CHECKOUT_ENABLED=true` in production's shared environment. Rebuild the Laravel config cache from `current` and verify the active release and checkout. The gate still requires a valid guest key, restore epoch, unpaused service, order terms and a valid nonempty delivery map. A production release with a different commit stays closed until approved.
- To close production checkout, set `CHECKOUT_ENABLED=false`, clear `CHECKOUT_APPROVED_RELEASE`, rebuild the config cache, and verify the closed page. Apply the same closed configuration before switching or rolling back releases.

## 9. Rollback

If no migration ran, repoint `current` at the previous release folder in one rename (`ln -s releases/<previous folder> ~/inverno/current.next && mv -T ~/inverno/current.next ~/inverno/current`). Then set `APP_RELEASE` back and rerun `config:cache`. If a migration ran, follow P5A section 12.4: prefer a forward fix, or restore the pre-deploy backup into a new database. Never run `migrate:rollback` on populated data.

## 10. Still gated

DNS, TLS and registrar verification for the registered domain, host procurement (enquiries sent; replies pending), every G2 item on the host, devices (G3), owner facts and cutover (G4), and legal, payment, rights, activation and launch (G5). See [the checklist](p6-qualification.md).
