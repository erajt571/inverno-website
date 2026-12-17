# P6 qualification checklist (prepared in P5B B2)

A plan for qualification, not a record of it. Nothing here has been carried out, procured, contacted or approved. Every item starts as **Not started**. Items move only with evidence, and a gated item moves only after its own explicit approval. P5 evidence is portable-lab evidence: it never closes an item below by itself.

## Gate categories

Each item belongs to exactly one category. A pass in one category never stands in for another.

| Category | Meaning | Who can close it |
|---|---|---|
| G1 · Portable lab | Synthetic, local evidence from P0–P5 (tests, harnesses, benchmark) | Independent review of the evidence |
| G2 · Qualified host and infrastructure | The chosen host, its web server, database, disks, cron, TLS, proxy and limits | The owner chooses and approves. Measured on the host with the provider's terms respected |
| G3 · Physical devices and media | Real phones, browsers, Instagram's in-app browser, passkeys, assistive technology, real media | The owner, with the devices in hand |
| G4 · Owner facts | Catalogue, actual sellable SKUs and stock (AUD-01), prices, cutover plan | The owner |
| G5 · Legal, rights, payment and activation | Terms, privacy, film and image rights, payment channel, commerce activation, launch | The owner, with professional advice where needed. Never by implementation evidence |

Responsible parties: **Owner** (approval authority and custodian), **Writer** (Claude Code, implementation and evidence tooling), **Auditor** (Gemini, independent packet review), **Coordinator** (ChatGPT, planning and final acceptance review).

## Physical devices (G3)

| ID | Item | Preconditions | Procedure | Expected outcome | Evidence | Responsible | Status |
|---|---|---|---|---|---|---|---|
| DV-01 | iPhone Safari storefront | Staging host qualified (HO-02). A current iPhone and iOS version, recorded. Synthetic data only | Open home, shop, a product, quick view, size guide, bag and checkout on mobile data and on Wi-Fi. Use the film with and without Low Power Mode, with Reduce Motion on and off | The film plays only after user activation, or stays a poster when refused. Reduced motion and Low Power show the poster. Drawer focus and close work. No layout overflow | Screen recordings, device and OS version, network, staging head | Owner (device), Writer (script) | Not started |
| DV-02 | Android Chrome storefront | As DV-01, with a mid-range Android phone recorded | As DV-01, plus Data Saver | As DV-01. Save-Data shows the poster | As DV-01 | Owner, Writer | Not started |
| DV-03 | Instagram in-app browser | DV-01 and DV-02. A test Instagram account linking to staging | Open the shop from the profile link on iOS and Android. Complete a synthetic checkout. Copy the private link, open it in Safari or Chrome, and redeem it | The receipt link survives the hand-off. Copy or manual selection works. The token never appears in the address bar | Recordings and each step's result | Owner, Writer | Not started |
| DV-04 | Screen readers and zoom | DV-01 and DV-02 | VoiceOver and TalkBack through home, a product, quick view and checkout. Text at 200 % | Every control is announced with its name and state. Headings and landmarks are navigable. Nothing is lost or overlapped at 200 % | Notes per screen, with recordings | Owner (devices), Writer (script) | Not started |
| DV-05 | Owner rehearsal on the owner's phone | Staging, enrolled passkey (PK-01), synthetic orders | The owner runs the seven owner tasks from Studio Home | Each task is completed without help. Any friction is recorded as a finding, not fixed on the spot | Owner's notes and timings | Owner | Not started |

## Passkeys (G3)

| ID | Item | Preconditions | Procedure | Expected outcome | Evidence | Responsible | Status |
|---|---|---|---|---|---|---|---|
| PK-01 | First enrolment on the owner's phone | Staging with TLS on its final Studio host name. Empty owner table | Run `studio:enrol` on the server. Enrol at `/enrol` with the phone's platform authenticator | One passkey is enrolled and sign-in works. The grant is spent | Server output (no secrets), timestamps, device model | Owner (custodian) | Not started |
| PK-02 | Backup passkey | PK-01 | Add a second passkey on another device or a security key. Sign in with each | Both sign in, and each can be revoked separately | As PK-01 | Owner | Not started |
| PK-03 | Revocation and supervised recovery | PK-02 | Revoke one passkey and confirm it is refused. Run `owner:access recover` after the custodian verifies the owner independently. Re-enrol | The revoked passkey is refused. Recovery issues one grant, and earlier sessions end | `security_events` extract (no secrets), timestamps | Owner (custodian) | Not started |
| PK-04 | Synced passkeys | PK-01 | Check whether the passkey syncs (iCloud Keychain or Google Password Manager) and signs in on a second device | Behaviour recorded. The owner decides whether synced passkeys are acceptable | The decision, recorded in planning | Owner, Coordinator | Not started |

## Media (G3, G5)

| ID | Item | Category | Preconditions | Procedure | Expected outcome | Evidence | Responsible | Status |
|---|---|---|---|---|---|---|---|---|
| MD-01 | FFmpeg worker on the host | G2 | HO-02 shows FFmpeg can run within the host's limits | Upload a rights-confirmed original to staging Studio and let `catalogue:film` prepare it | Derivatives are produced, hashed and served. The 480 cut is at most about 1.5 MB (A07) | Worker log, derivative sizes and hashes | Writer, Owner | Not started |
| MD-02 | Real-image transfer | G3 | Final images supplied with rights (MD-03) | Run the B2 lab procedure on staging with the real images | Initial transfer about 600 KB or less, and public JS at most 150 KB compressed. Decide which film cut a high-density phone receives. In B2 the 390 px ratio-3 profile fetched the 720 cut (1,391,769 bytes), and 1440 at ratio 2 read 697,797 bytes, over budget ([B2 results](p5b-performance.md#47-not-met-and-other-observations)) | Lab report, with head and asset hashes | Writer | Not started |
| MD-03 | Film and image rights | G5 | Owner has the rights documentation | The owner approves each film and image in Studio with its proof | Each published asset has a recorded approval. Nothing is approved by implementation | Studio rights records | Owner | Not started |
| MD-04 | Contrast follow-up | G3 | Final opening frames chosen | Review "Inverno / A knitwear study" at 1440 (minimum 4.22:1 in B2, 5th percentile 4.57:1) and the bright Bolero frames by eye, on real screens | The owner and designer accept or adjust the frames. Any change goes through review | Annotated captures and the decision | Owner | Not started |

## Hosting (G2)

| ID | Item | Preconditions | Procedure | Expected outcome | Evidence | Responsible | Status |
|---|---|---|---|---|---|---|---|
| HO-01 | Host choice within the BDT 5,000 per year target | Owner approval to procure. Not authorised in P5 | The owner compares providers against HO-02 | One provider chosen by the owner, with its plan and limits recorded | The owner's decision in planning | Owner | Not started |
| HO-02 | Host capability | HO-01 | Confirm PHP 8.4 with intl, gd, exif, pcntl, pdo_mysql, sodium and OPcache. MariaDB 11.4 or a compatible version, with TRIGGER for the backup user. Cron every minute. A backup folder on a separate disk or mount. TLS, HTTP/2 and compression. Process, memory and entry-process limits. Where PHP stderr, which carries the SafeLog channel, is written and how long it is kept | Every requirement met, or a recorded gap with its decision | Provider documentation and a read-only probe script's output | Writer (probe), Owner | Not started |
| HO-03 | Proxy and client address | HO-02 | Set `TRUSTED_PROXIES` to the exact proxy address. Confirm the proxy overwrites `X-Forwarded-For`. Check carrier CGNAT behaviour | Abuse limits apply to the real client address | Header captures from staging | Writer, Owner | Not started |
| HO-04 | Performance on the host | HO-02, HO-03 | Low-rate synthetic probes only: TTFB and lab LCP readings at the B2 lab procedure's rates. No load test on shared hosting without the provider's written permission | p95 TTFB and lab readings within A07, reported with the same rules as B2 | Probe results and raw timings | Writer | Not started |
| HO-05 | Field Core Web Vitals | Privacy review (LG-02) | Decide whether to collect field LCP, INP and CLS, and how | Either a privacy-reviewed collection method or a recorded decision not to collect | The decision | Owner, Coordinator | Not started |
| HO-06 | Database failure behaviour | HO-02, staging with synthetic data | Stop the database briefly. Time `/health`, a storefront page and a checkout placement. If the database is reached over the network, set a connect timeout | Each fails with 500 or 503 within 10 s. The identical retry after recovery creates exactly one order. In B2 the bench took 15–31 s, because of name lookups with no connect timeout | Timings and statuses | Writer, Owner | Not started |

## Backup and restore (G2)

| ID | Item | Preconditions | Procedure | Expected outcome | Evidence | Responsible | Status |
|---|---|---|---|---|---|---|---|
| RS-01 | Backup on the host | HO-02, a dedicated backup user | Enable the scheduled backup with synthetic data. Check Status after 8 and 24 hours | Backups run every six hours, verify, and Status stays OK | `ops_backups` rows, Status output | Writer, Owner | Not started |
| RS-02 | Key custody | — | The custodian stores `BACKUP_SECRET_KEY` in two offline places and keeps the record of every guest epoch | Keys and the epoch record are held offline and are never on the server | The custodian's confirmation (no keys) | Owner (custodian) | Not started |
| RS-03 | Timed restore on the host | RS-01, RS-02 | Restore the latest backup into a new database and an empty media folder with the next epoch. Re-enrol (PK-03), check Studio, resume | Restore completes. The elapsed time is recorded as a reading, not a guarantee | Command output, timings, checks | Owner (custodian), Writer | Not started |
| RS-04 | Directory sync on the host filesystem | HO-02 | Run the backup durability probe on the host's backup disk | Directory fsync behaviour recorded | Probe output | Writer | Not started |

## Owner facts (G4)

| ID | Item | Preconditions | Procedure | Expected outcome | Evidence | Responsible | Status |
|---|---|---|---|---|---|---|---|
| OF-01 | AUD-01 actual SKUs and stock | Owner's stock count | Count each sellable SKU. Enter it through Studio's verified count | Every SKU has a verified count. Unknown stays unknown, never zero | Studio stock records | Owner | Not started |
| OF-02 | Catalogue, prices and copy | OF-01 | The owner enters and approves the catalogue, prices and the home page description | Published through the reviewed Site path | Publication records | Owner | Not started |
| OF-03 | Cutover plan | All G2 items | Plan the switch from Instagram-only orders, including in-flight orders | A written, owner-approved plan | The plan | Owner, Coordinator | Not started |

## Legal, payment and activation (G5)

| ID | Item | Preconditions | Procedure | Expected outcome | Evidence | Responsible | Status |
|---|---|---|---|---|---|---|---|
| LG-01 | Terms, returns and delivery copy | Professional advice as the owner decides | Replace the placeholder policy text | Approved legal copy | The approved text | Owner | Not started |
| LG-02 | Privacy notice and data handling | LG-01 | Review what is collected, retained and exported | An approved privacy notice and retention rules | The approved notice | Owner | Not started |
| LG-03 | Payment channel | LG-01 | Choose a compliant channel. Personal bKash stays disabled | A recorded decision | The decision | Owner | Not started |
| LG-04 | Commerce activation | Every item above that applies | Separate, explicit owner approval at an exact head | Checkout opens only after that approval | The approval record | Owner | Not started |
| LG-05 | Launch | LG-04 | Separate, explicit owner approval (E10) | Launch only after that approval | The approval record | Owner | Not started |
