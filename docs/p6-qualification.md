# P6 qualification checklist (prepared in P5B B2, reconciled in P6)

A plan for qualification, not a record of it. Nothing here has been carried out, procured, contacted or approved. Every item starts as **Not started**. Items move only with evidence, and a gated item moves only after its own explicit approval. P5 evidence is portable-lab evidence: it never closes an item below by itself.

Reconciled with the P5 acceptance carry-forward (planning, 2026-12-18 "P5B B2 portable acceptance" and "Immediate P6 execution scope approved"). Where they differed, the accepted planning text supersedes the B2 draft: DV-05, DV-01, MD-05 (build baseline B07), OF-04 (04-03), LG-06 (01-06), the role separation below, and the sequencing of HO-01 and HO-06. The portable P6 corrections are listed in [G1](#portable-lab-g1-p6-corrections).

## Gate categories

Each item belongs to exactly one category. A pass in one category never stands in for another.

| Category | Meaning | Who can close it |
|---|---|---|
| G1 · Portable lab | Synthetic, local evidence from P0–P6 (tests, harnesses, benchmark) | Independent review of the evidence |
| G2 · Qualified host and infrastructure | The chosen host, its web server, database, disks, cron, TLS, proxy and limits | The owner chooses and approves. Measured on the host with the provider's terms respected |
| G3 · Physical devices and media | Real phones, browsers, Instagram's in-app browser, passkeys, assistive technology, real media | The independent tester and the technical custodian, with the devices in hand; the business owner's own device only where named |
| G4 · Owner facts | Catalogue, actual sellable SKUs and stock (AUD-01), prices, delivery zones, cutover plan | The business owner |
| G5 · Legal, rights, payment and activation | Terms, privacy, film and image rights, payment channel, promotion and commerce activation, launch | The business owner, with professional advice where needed. Never by implementation evidence |

Responsible parties:

- **Business owner**: approval authority, business facts, rights, and the owner's own phone and passkey.
- **Technical custodian** (Eraj, distinct from the business owner): host and registrar access, keys, the guest epoch record, backups, restore, and supervision of passkey enrolment and recovery.
- **Independent tester**: runs the device and Studio task scripts. There is no mandatory business-owner rehearsal.
- **Writer** (Claude Code): implementation, scripts and evidence tooling.
- **Auditor** (Gemini): independent packet review.
- **Coordinator** (ChatGPT): planning and final acceptance review.

## Physical devices (G3)

| ID | Item | Preconditions | Procedure | Expected outcome | Evidence | Responsible | Status |
|---|---|---|---|---|---|---|---|
| DV-01 | iPhone Safari storefront | Staging host qualified (HO-02). A current iPhone and iOS version, recorded. Synthetic data only | Open home, shop, a product, quick view, size guide, bag and checkout on mobile data and on Wi-Fi. Load the film with Low Power Mode on and off, and with Reduce Motion on and off | Where the browser permits, the film plays muted, inline and automatically, with a discreet pause and play control. Where autoplay is refused (for example in Low Power Mode), the poster stays with the control. Reduce Motion shows the poster with a visible, labelled play control and requests no video until the visitor presses it (P6 CR-01, below; supersedes "poster, no control" pending planning reconciliation). No browser restriction is bypassed. Drawer focus and close work. No layout overflow | Screen recordings, device and OS version, network, staging head | Independent tester (device), Writer (script) | Not started |
| DV-02 | Android Chrome storefront | As DV-01, with a mid-range Android phone recorded | As DV-01, plus Data Saver | As DV-01. Save-Data shows the poster with the play control and requests no video until it is pressed (CR-01) | As DV-01 | Independent tester, Writer | Not started |
| DV-03 | Instagram in-app browser | DV-01 and DV-02. A test Instagram account linking to staging | Open the shop from the profile link on iOS and Android. Complete a synthetic checkout. Copy the private link, open it in Safari or Chrome, and redeem it | The receipt link survives the hand-off. Copy or manual selection works. The token never appears in the address bar | Recordings and each step's result | Independent tester, Writer | Not started |
| DV-04 | Screen readers and zoom | DV-01 and DV-02 | VoiceOver and TalkBack through home, a product, quick view and checkout. Text at 200 % | Every control is announced with its name and state. Headings and landmarks are navigable. Nothing is lost or overlapped at 200 %. Interaction latency is noted on the real devices (B2 lab maximum 216 ms on the first load, HO-05) | Notes per screen, with recordings | Independent tester (devices), Writer (script) | Not started |
| DV-05 | Seven Studio tasks on a real phone | Staging, a passkey enrolled on the tester's phone for the synthetic staging owner, synthetic orders | An independent tester runs the seven owner tasks from Studio Home on a real phone, from the B1 task scripts. No mandatory business-owner rehearsal | Each task is completed without help, about 3 screens and 6 taps for an ordinary task (not a rigid cap). Any friction is recorded as a finding, not fixed on the spot | Tester's notes, timings and recordings | Independent tester | Not started |

## Passkeys (G3)

| ID | Item | Preconditions | Procedure | Expected outcome | Evidence | Responsible | Status |
|---|---|---|---|---|---|---|---|
| PK-01 | First enrolment on the business owner's phone | Staging with TLS on its final Studio host name. Empty owner table | The technical custodian runs `studio:enrol` on the server. The business owner enrols at `/enrol` with the phone's platform authenticator | One passkey is enrolled and sign-in works. The grant is spent | Server output (no secrets), timestamps, device model | Technical custodian (server), business owner (device) | Not started |
| PK-02 | Backup passkey | PK-01 | Add a second passkey on another device or a security key held by the business owner. Sign in with each | Both sign in, and each can be revoked separately | As PK-01 | Business owner, technical custodian | Not started |
| PK-03 | Revocation and supervised recovery | PK-02 | Revoke one passkey and confirm it is refused. The technical custodian verifies the business owner independently, then runs `owner:access recover`. The owner re-enrols | The revoked passkey is refused. Recovery issues one grant, and earlier sessions end | `security_events` extract (no secrets), timestamps | Technical custodian, business owner | Not started |
| PK-04 | Synced passkeys | PK-01 | Check whether the passkey syncs (iCloud Keychain or Google Password Manager) and signs in on a second device | Behaviour recorded. The business owner decides whether synced passkeys are acceptable | The decision, recorded in planning | Business owner, Coordinator | Not started |

## Media (G2, G3, G5)

| ID | Item | Category | Preconditions | Procedure | Expected outcome | Evidence | Responsible | Status |
|---|---|---|---|---|---|---|---|---|
| MD-01 | FFmpeg worker on the host | G2 | HO-02 shows FFmpeg can run within the host's limits (`ops:probe` lines `ffmpeg`, `ffprobe`, `proc-open`) | Upload a rights-confirmed original to staging Studio and let `catalogue:film` prepare it. Within the provider's permission, also run the worker while low-rate synthetic browsing continues, run `ops:prune` meanwhile, and interrupt the worker mid-job so the lease expires and another run resumes it | Derivatives are produced, hashed and served. The 480 cut is at most about 1.5 MB (A07). The overlap stays within the host's limits (HO-04), and the interrupted job is resumed once, never duplicated or lost | Worker log, derivative sizes and hashes, resource readings | Writer, technical custodian | Not started |
| MD-02 | Real-image transfer | G3 | Final images supplied with rights (MD-03) | Run the B2 lab procedure on staging with the real images | Initial transfer about 600 KB or less, and public JS at most 150 KB compressed. Decide which film cut a high-density phone receives. In B2 the 390 px ratio-3 profile fetched the 720 cut (1,391,769 bytes), which meets 1.5 MB without the 30 % margin, and 1440 at ratio 2 read 697,797 bytes, over budget ([B2 results](p5b-performance.md#47-not-met-and-other-observations)) | Lab report, with head and asset hashes | Writer | Not started |
| MD-03 | Film and image rights | G5 | The business owner has the rights documentation | The business owner approves each film and image in Studio with its proof | Each published asset has a recorded approval. Nothing is approved by implementation | Studio rights records | Business owner | Not started |
| MD-04 | Contrast follow-up | G3 | Final opening frames chosen | Review "Inverno / A knitwear study" at 1440 (minimum 4.22:1 in B2, 5th percentile 4.57:1) and the bright Bolero frames by eye, on real screens | The business owner and designer accept or adjust the frames. Any change goes through review | Annotated captures and the decision | Business owner | Not started |
| MD-05 | Ten real iPhone files (B07) | G3 | Staging (HO-02), Studio signed in (PK-01 or DV-05), ten real iPhone files cleared for testing: HEIC photos, HEVC video, a Live Photo, portrait and landscape orientation, and files with EXIF GPS | Upload each through Studio on a real iPhone | Each file is converted, or refused with an actionable message. Orientation, dimensions and colour are correct. The original is kept privately. No EXIF or GPS data reaches any public derivative. Nothing is faked as uploaded | Per-file results, derivative metadata dumps, recordings | Independent tester, Writer | Not started |

## Hosting (G2)

| ID | Item | Preconditions | Procedure | Expected outcome | Evidence | Responsible | Status |
|---|---|---|---|---|---|---|---|
| HO-01 | Host choice within the BDT 5,000 per year target | Public research. Then, with the owner's approval to contact providers, written answers to the HO-02 questions and a trial or documentation. Procurement is a separate approval | The business owner compares the qualified providers against HO-02 and the all-in yearly cost | One provider chosen by the owner, with its plan, limits, renewal price and tax recorded. Purchase only after its own approval | The owner's decision in planning | Business owner, technical custodian | In progress: enquiries sent to two shortlisted providers, replies pending, no order (planning 2026-12-18). getinverno.com registered (owner-confirmed; DNS, TLS and registrar settings not verified) |
| HO-02 | Host capability | HO-01 contact approval (provider answers), then the chosen staging | Confirm PHP 8.4 with intl, gd, exif, pcntl, pdo_mysql, sodium and OPcache, for the web server and the CLI. MariaDB 11.4 or a compatible version, with TRIGGER for the backup user. Cron every minute. A backup folder on a separate disk or mount. TLS, HTTP/2 and compression. Process, memory and entry-process limits. Where PHP stderr, which carries the SafeLog channel, is written and how long it is kept, and that only SafeLog's allowlisted codes reach it. Run `php artisan ops:probe --json` ([deployment](p6-deployment.md#5-read-only-host-probe-ho-02-ho-06-rs-04)) | Every requirement met, or a recorded gap with its decision | Provider documentation and the probe's output | Writer (probe), technical custodian | Not started |
| HO-03 | Proxy and client address | HO-02 | Set `TRUSTED_PROXIES` to the exact proxy address. Confirm the proxy overwrites `X-Forwarded-For`. Check carrier CGNAT behaviour | Abuse limits apply to the real client address | Header captures from staging | Writer, technical custodian | Not started |
| HO-04 | Performance and resource headroom on the host | HO-02, HO-03 | Low-rate synthetic probes only: TTFB and lab LCP readings at the B2 lab procedure's rates. Read the host's CPU, memory, entry-process and database-connection use during those probes, within what the provider permits. No load test on shared hosting without the provider's written permission | p95 TTFB and lab readings within A07, reported with the same rules as B2. Resource use recorded separately: B2's latency margin is not resource headroom (M-02) | Probe results, raw timings and resource readings | Writer | Not started |
| HO-05 | Field Core Web Vitals | Privacy review (LG-02) | Decide whether to collect field LCP, INP and CLS, and how. Real-device interaction latency is noted in DV-04 | Either a privacy-reviewed collection method or a recorded decision not to collect | The decision | Business owner, Coordinator | Not started |
| HO-06 | Database failure behaviour | HO-02, isolated staging with its own synthetic database. Never stop a shared provider database | Make the staging database unreachable briefly. Time `/health`, a storefront page and a checkout placement. Set `DB_HOST` to localhost or an address (`ops:probe` line `db-lookup`) and keep `DB_CONNECT_TIMEOUT` at 3 s | Each fails with 500 or 503 within 10 s. The identical retry after recovery creates exactly one order. In B2 the bench took 15–31 s, because of name lookups with no connect timeout. Portable P6 reading: about 3.1 s each, then one order ([G1](#portable-lab-g1-p6-corrections)) | Timings and statuses | Writer, technical custodian | Not started |

## Backup and restore (G2)

| ID | Item | Preconditions | Procedure | Expected outcome | Evidence | Responsible | Status |
|---|---|---|---|---|---|---|---|
| RS-01 | Backup on the host | HO-02, a dedicated backup user | Enable the scheduled backup with synthetic data. Check Status after 8 and 24 hours | Backups run every six hours, verify, and Status stays OK | `ops_backups` rows, Status output | Writer, technical custodian | Not started |
| RS-02 | Key custody | — | The technical custodian stores `BACKUP_SECRET_KEY` in two offline places and keeps the record of every guest epoch | Keys and the epoch record are held offline and are never on the server | The custodian's confirmation (no keys) | Technical custodian | Not started |
| RS-03 | Timed restore on the host | RS-01, RS-02 | Restore the latest backup into a new database and an empty media folder with the next epoch. Re-enrol (PK-03), check Studio, resume | Restore completes. The elapsed time is recorded as a reading, not a guarantee, against the ≤ 4 h RTO and ≤ 24 h RPO targets (6 h aim) | Command output, timings, checks | Technical custodian, Writer | Not started |
| RS-04 | Directory sync on the host filesystem | HO-02 | Run `php artisan ops:probe --durability` on the host's backup disk | File and folder sync behaviour recorded. The probe leaves nothing behind | Probe output | Writer | Not started |

## Owner facts (G4)

| ID | Item | Preconditions | Procedure | Expected outcome | Evidence | Responsible | Status |
|---|---|---|---|---|---|---|---|
| OF-01 | AUD-01 actual SKUs and stock | Owner's stock count | Count each sellable SKU. Enter it through Studio's verified count | Every SKU has a verified count. Unknown stays unknown, never zero | Studio stock records | Business owner | Not started |
| OF-02 | Catalogue, prices and copy | OF-01 | The owner enters and approves the catalogue, prices and the home page description | Published through the reviewed Site path | Publication records | Business owner | Not started |
| OF-03 | Cutover plan | All G2 items | Plan the switch from Instagram-only orders, including in-flight orders | A written, owner-approved plan | The plan | Business owner, Coordinator | Not started |
| OF-04 | Delivery zones and REDX timing (04-03) | — | Map Dhaka and outside-Dhaka delivery by verified area identifiers (district, area, thana), with exceptions, and verify REDX fees and timing | `CHECKOUT_ZONES` holds the verified map. Unmapped areas stay an estimate that needs owner agreement. No unverified delivery time is published | The verified map and REDX evidence | Business owner, technical custodian | Not started |

## Legal, payment and activation (G5)

| ID | Item | Preconditions | Procedure | Expected outcome | Evidence | Responsible | Status |
|---|---|---|---|---|---|---|---|
| LG-01 | Terms, returns and delivery copy | Professional advice as the owner decides | Replace the placeholder policy text | Approved legal copy | The approved text | Business owner | Not started |
| LG-02 | Privacy notice and data handling | LG-01 | Review what is collected, retained and exported | An approved privacy notice and retention rules | The approved notice | Business owner | Not started |
| LG-03 | Payment channel | LG-01 | Choose a compliant channel. Personal bKash stays disabled | A recorded decision | The decision | Business owner | Not started |
| LG-04 | Commerce activation | Every item above that applies | Separate, explicit owner approval at an exact head | Checkout opens only after that approval | The approval record | Business owner | Not started |
| LG-05 | Launch | LG-04 | Separate, explicit owner approval (E10) | Launch only after that approval | The approval record | Business owner | Not started |
| LG-06 | Promotion activation (01-06) | LG-04 for public promotions | Separate, explicit owner approval for each promotion before it is activated | No promotion is active without its own approval | The approval record | Business owner | Not started |

## Portable lab (G1): P6 corrections

Carried forward from the P5 acceptance (planning, 2026-12-18). These are synthetic, local corrections. None of them closes a G2–G5 item.

| Item | Disposition |
|---|---|
| m-01 network database timeout (HO-06) | `DB_CONNECT_TIMEOUT`, default 3 s, on both connections. `FailFastConnector`: after one connect fails as unreachable, the rest of that process's connects to the same server fail at once for 10 s, so a request waits for one timeout instead of four. `DatabaseOutageTest`: `/health` 503, `/shop` 500 and a checkout placement 500, each in about 3.1 s against a listener that drops connections. The identical placement after recovery and its replay create exactly one order, and stock is unchanged. The name lookup is outside the timeout and stays a host setting (HO-06, `db-lookup`) |
| m-02 fault hardening | `Archive::create` releases its handle when the header cannot be written. `Backup::database` starts the snapshot inside the guarded block, so a failure to start releases the archive. `catalogue:media-audit` reports JSON the decoder refuses as damaged media, never as an unhandled exception. Each has a focused fault test. The negative-control results are in the development record |
| m-03 benchmark offset | No rerun solely for the offset. The omitted per-request traces are inventoried but were not independently inspected |
| m-04 counts and labels | The traceability counts are marked as counts at a named head ([traceability](p5b-traceability.md)). Interaction latency follows in DV-04 and HO-05 |
| m-05 CI memory ceiling | The 128M limit is unchanged. P6 tests run in their own process (`p6` group). The single restore-safety process exceeded the limit after the full suite in P6 (124.5 MB alone, also at d7dae13), so it is split into `p5-restore-safety` and `p6-restore-safety`, each from a fresh database in `dev/restore-safety.sh` (95.0 MB and 106.5 MB alone). Peak memory per process is recorded in the development record. MD-02 and MD-04 carry the high-density transfer, cut and contrast items |
| M-02 resource headroom | Carried to HO-04 and MD-01 above. It is not measurable in the portable lab |
| HO-02 probe and SafeLog | `php artisan ops:probe` (read-only; `--durability` for RS-04). The SafeLog production check is part of HO-02 |

## Portable lab (G1): P6 device-qualification corrections

Owner change requests and defects from the local Android/PC qualification session (2026-12-18), approved for implementation by reference in planning ("Device correction approval by reference"). Synthetic, local corrections. They close no G3 item: the owner re-checks them on the phone after merge approval, and iPhone, Instagram and staging checks stay open.

| Item | Disposition |
|---|---|
| CR-01 film under conserve preferences | Reduced motion, Save-Data and reduced data keep the poster and now show the labelled play control (`Play opening film`). No film is requested until it is pressed; it then plays, without the reveal animation under reduced motion. Muted autoplay where permitted and refused autoplay are unchanged. Changes the DV-01/DV-02 expectation above: **planning reconciliation required** |
| CR-05 resting poster on phones | When the film will not start by itself (a conserve preference, refused autoplay, or no film), the poster sits beside the still instead of under it, so the split covers neither subject. The opening before autoplay is unchanged. The poster moves there with a transform, so a late switch is not a layout shift. The owner's focal points are kept |
| CR-02 "A diamond, twice" | The right photograph starts at the left one's closest zoom (1.82) and opens out to 1 at the rate the left closes in, for both crochet colours, photograph 201 included |
| CR-03 "In good company" | Wider screens pin the three frames, which rise into place one after another. Phones move about twice as far as before |
| CR-04 pacing | Both chapters use a pinned distance of 1.1 screen heights, the last fifth holding the finished state. Shown progress follows the scroll position at a capped rate and finishes about a second after a fast flick. Scrolling is never held or slowed. Reduced motion keeps the static chapters; landscape phones stay static as before |
| DF-01 "Out of doors" controls | The arrows keep one place for all five pieces at every width. The co-ords colours sit to their right and are hidden but still laid out on the other pieces, so nothing moves |
| DF-02 diamond at 200 % text | Chrome on Android applies the text size as page zoom, which made the layout viewport shorter than 550 CSS px and switched the chapter to its static landscape form. The static form is now for landscape only, and the section is sized from the measured pinned block. A block taller than the screen is held with its lower edge at the bottom of the screen |
| Favicon | `public/favicon.ico` (a neutral monogram until the owner supplies a brand icon), served by the host for both host names |
| CR-06 checkout district and area (04-03, OF-04) | District is a drop-down of the districts in `CHECKOUT_ZONES`. A district maps to one zone (`"inside"` or `"outside"`) or to its listed areas; only a district with listed areas shows the area drop-down, and then requires it. Names are shown as the operator writes them and matched without regard to case. An unlisted pair still gets an estimate that needs agreement. No zones or fees are supplied: the verified Dhaka-city areas and the REDX fees stay with OF-04 before activation. Server-side quoting changed (separate commit). **Planning reconciliation required:** 04-03 names verified area identifiers with unmapped areas as an estimate; CR-06 lets a whole district take one zone |
