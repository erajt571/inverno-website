# P5B B2 · Performance, load and resilience

Implementation evidence for independent review. Not an acceptance verdict, and not a production capacity or recovery claim. Sections 1–3 were written and committed before any measurement in them was taken. Results follow in section 4 and are reported against those rules as written.

## 1. Methodology (declared before measurement)

### 1.1 Environment

- A separate Compose project, `inverno-bench`, built from the pinned check image (`dev/Dockerfile`, PHP 8.4.28) and the pinned MariaDB 11.4 image. No other image is pulled.
- Application container: 1 CPU and 1 GiB (`--cpus 1 --memory 1g`), PHP `memory_limit` 128M as pinned. OPcache on with `validate_timestamps=0`. `APP_DEBUG=false`, and `config:cache`, `route:cache` and `view:cache` run before measuring. `APP_ENV` stays `testing`, with the `inverno_testing` database on the host `sql`. Checkout and the pending-rights Edition II manifest open only under exactly those conditions (`Checkout::open`, `Storefront::assets`), which is the product's guard against activation. The benchmark keeps that guard in force and changes no product code. Server: PHP's built-in server with `PHP_CLI_SERVER_WORKERS=4`, the only multi-process server in the pinned image.
- Database container: 1 CPU and 1 GiB, data on a Docker volume (not tmpfs), so writes reach disk as they would on a host.
- Load generator: Node in its own container from the same image, on the bench network and not resource-capped, with keep-alive connections. Requests go straight to the application container, so Docker Desktop's port forwarding is not in any server timing. The browser lab readings (LCP, CLS, interaction latency) run from the host through the published port, as the B1 harnesses do.
- Client addresses: the abuse limits are unchanged (operations runbook, section 2). Each virtual user is a distinct customer behind a trusted proxy: `TRUSTED_PROXIES` is set to the generator container's exact address, and each user sends an `X-Forwarded-For` address of its own from the documentation ranges (192.0.2.0/24, 198.51.100.0/24, 203.0.113.0/24), as the runbook describes for a reverse proxy. Any 429 is reported as an error and never filtered out. A single shared address hitting the limits is already covered by `OperationsSafetyTest` and is cited, not load-tested.
- Synthetic keys and synthetic data only: the 12-piece storefront fixture (`tests/edition.php --commerce`) and a synthetic stock pool for checkout races.
- Target guard: the load harness refuses any target other than the bench application service (`app` on the `inverno-bench` network). It also refuses to run outside the bench generator container, and unless `/health` answers 200 there. The browser lab harness accepts only `127.0.0.1` on the bench's published port, after Docker reports that port as published by the `inverno-bench` application container. A shared or remote host is never a target. Neither is the B1 or B2 fixture server.

### 1.2 What this stack does not represent

- The web-server tier: no nginx, Apache or LiteSpeed, no TLS, no HTTP/2, and no compression on the wire. Transfer budgets therefore use compressed sizes computed offline with zlib from the built files and the responses the harness captures: gzip level 6 and Brotli quality 5 (typical on-the-fly host settings), with Brotli 11 reported for reference.
- A real host's noisy neighbours, disk and network. Readings are relative to this declared stack only.
- Field Core Web Vitals. Field LCP, INP and CLS need real users and stay a P6 gate.
- Network timing in the lab. The storefront needs its `https://shop.inverno.test` origin, so, as in the B1 harnesses, the browser's requests are answered by the harness from the bench server (Playwright routing, with no response cache). The browser's network throttling does not apply to routed responses, so lab LCP includes server time and CPU throttling but no network delay. Transfer is measured in bytes. A network-dependent LCP is not claimed.

### 1.2a Lab procedure

- Browser: Playwright-core driving Microsoft Edge on Windows, as in B1. Each load uses a new browser context, so nothing is cached between loads.
- Mobile: 390×844 at device pixel ratio 3, touch and mobile emulation, CPU throttled 4× through the DevTools protocol. Desktop: 1440×900 at ratio 1, and again at ratio 2 for high-density transfer. No CPU throttling.
- Five loads of the home page per profile, after one discarded load that warms the server. LCP and CLS come from `PerformanceObserver`. Each load is reported, with the median and the maximum, and the budget applies to the maximum.
- Interaction latency (INP proxy): Event Timing durations for opening the quick view with a tap or click, and for closing it with Escape, five times per profile. The budget applies to the maximum.
- Initial transfer: every response from navigation until the network is idle after the load event, with the film counted separately. Text responses (HTML, CSS, JavaScript, JSON, SVG) are counted at their gzip-6 and Brotli-5 sizes, and images and fonts at their stored size. Public JavaScript: every script the storefront pages load, at the same compressed sizes.
- Film: the 480 cut is measured from the authorised prepared derivative (real asset). No placeholder film is measured, because a synthetic clip's size says nothing about the real one.

### 1.3 Measurement rules

- Each run records its provenance (head, tree, dirty list, build manifest hash, command, environment subset), as for the browser harnesses.
- Every request's timing is kept raw: start, time to first byte, time to the last byte, status and bytes. Results report the count, error count, minimum, p50, p90, p95, p99 and maximum from the raw list, which is written to `local-only/p5b-b2/perf/`.
- p95 uses the nearest-rank method on all requests of the measured window. Warm-up requests are recorded separately and excluded from the window.
- A run with any error (status 429 or 500 and above, a connection failure or a 10 s timeout) is reported with its errors and never counted as passing. In checkout races, a refusal of a buyer who lost the last unit is an expected outcome. It is counted separately by status and must leave nothing behind.
- Cold and warm are reported separately. Cold means the first request after the server restarted with an empty OPcache. Warm means after the declared warm-up.
- Results are never re-run selectively: when a run is repeated, every run is reported.

### 1.4 Budgets (A07) and headroom

| Budget | Value | Met with headroom when |
|---|---|---|
| Initial transfer (home, 390 and 1440, compressed) | about 600 KB | at most 420 KB |
| Public JavaScript (compressed) | 150 KB | at most 105 KB |
| Mobile film cut (480) | about 1.5 MB | at most 1.05 MB |
| Dynamic page TTFB, p95 under load | 600 ms | at most 420 ms |
| Cacheable response TTFB, p95 under load | 300 ms | at most 210 ms |
| Checkout write, p95 (place, and confirmation) | 1.5 s | at most 1.05 s |
| Lab LCP | 2.5 s | at most 1.75 s |
| Lab CLS | 0.1 | at most 0.07 |
| Lab interaction latency (INP proxy) | 200 ms | at most 140 ms |

"Met" means at or under the budget. "Met with headroom" means at or under 70 % of it. A result between the two is reported as met without headroom. Cacheable responses are the ones the application marks `public` (Surface): product images and other `shop.asset.*` routes. Their TTFB is measured at the origin with no CDN or proxy cache, the conservative case.

Placeholder and real-asset transfer are kept apart. Every transfer figure here is real-asset: the authorised Edition II prepared images and cuts, which stand in for FFmpeg output. The race SKUs have no images. No placeholder transfer is reported. Neither kind measures the owner's final media.

### 1.5 Workloads

Each workload is a closed loop of virtual users, each waiting for its response, with a uniform 1–3 s think time between page views.

| Workload | Users | Duration | Mix |
|---|---|---|---|
| W10, W25, W50 | 10, 25, 50 | 5 min each after a 30 s warm-up | Browse mix: home 25 %, shop 20 %, product 25 %, collection 15 %, care page 5 %, product image 10 % |
| Steady | 25 | 15 min after a 30 s warm-up | Browse mix |
| Burst | 0 to 50 at once, held 60 s, three times with 60 s at 5 users between | 6 min | Browse mix |
| Checkout races | 1, 2, 3, 4 and 5 at once | 10 rounds each | Each round uses a fresh synthetic SKU with one unit fewer than buyers (one unit for a single buyer). Stage 1: each buyer, with its own visit, loads checkout, quotes and places at the same moment, then replays the same placement. Stage 2: the owner confirms all of those orders at the same moment, from forked processes on separate database connections |
| Overlap | 25 browsing, plus a checkout every 30 s | 10 min after a 30 s warm-up | Browse mix and placements, with one `ops:backup` and one film worker pass started during the run |
| Cold | 1 | 5 server restarts | After each restart (empty OPcache), one request of each kind in mix order, then the same sequence again |

No 100-user run and no run against any shared or remote host.

### 1.6 Invariants checked after every write workload

From the database, after the workload stops:

- No SKU has negative availability. Reserved never exceeds physical.
- Stage 1: every placement is accepted as a pending order. Pending orders reserve nothing, so the SKU's stock and stock events are unchanged (INV-01, as `PendingOrderTest` asserts in-process). Each replay returns the original receipt and creates no second order.
- Stage 2: exactly as many confirmations succeed as there are units. Each reserves one unit, the rest are refused and stay pending, and availability ends at zero.
- Orders created equal accepted submissions. Each idempotency key produced at most one order. Refused submissions created nothing.
- Every order has exactly one first revision, and its lines and stock events match it.
- The protected-history triggers still refuse writes: an identity change on `orders`, and deletes or updates on `order_revisions`, `order_lines`, `order_events` and `stock_events`. Each probe runs in a transaction that is rolled back.
- The backup taken during overlap verifies (`ops:restore --verify-only`, with the synthetic offline key, which is never placed in the application environment).

Each invariant check has a negative control: the checker is run with one reading deliberately perturbed in memory (`--perturb`), and it must fail on that invariant.

### 1.7 Resilience and media boundaries

- Database restart during browse load: errors are expected during the restart. The service must recover without a manual step, and the invariants must hold.
- Database unavailable during a checkout: the submission fails cleanly (503 or 500 with no partial order) and a retry with the same key creates exactly one order.
- Disk-full and lost-lease backup failures are already covered by `BackupRestoreTest` and are cited, not repeated.
- Media boundaries: the approved clip served whole and by Range while 25 users browse, with its time. Upload limits: the 8 MiB image refusal (`PublicationTest`, 413) and the 32 MiB film round trip within the 128 MiB limit (`BackupRestoreTest`) are cited. A one-byte-over film refusal had no test, so B2 adds `test_a_film_one_byte_over_the_limit_is_refused_and_stores_nothing` (413, with no film row, no operation and no stored object), with negative control `media-film-limit`.
- No live restore, and no production RPO or RTO claim. The timed restore in `BackupRestoreTest` is a synthetic local reading only.

### 1.8 Corrections before measurement (2026-12-17)

Sections 1.1–1.7 were committed at 1de802d. The harness was then smoke-run at `BENCH_SCALE` 0.05 and 0.1. Smoke runs are marked `measurement: false`, kept in `local-only/p5b-b2/perf/smoke-*`, and not reported as results. They showed the following harness defects, corrected here before any measurement. No budget, workload, duration, user count or threshold changed.

1. **Cold readings.** The restart waited for readiness by requesting `/health`, which booted the framework and filled OPcache. The generator then crawled three pages to find links. Both ran before the "first" request (smoke 1: 17.7 ms for a "cold" home page). A cold restart now waits for the listener in the container's `/proc/net/tcp`, with no PHP request. Links are found once against the warm server before the restarts. Smoke 2 then read 254–311 ms for the first home page after each restart.
2. **Race and outage pieces.** The race fixture wrote a product edition directly. The storefront cannot render that shape, and every listing page returned 500 while it was published (smoke 3 and 4, during overlap browsing). The reviewed publish path (`Piece::needs`) cannot produce such a piece. It now goes through `Piece::validate` and `Catalogue::change` publish, as `tests/edition.php` does, and reuses one approved fixture photograph. This replaces "The race SKUs have no images" in 1.4: no image is added, and the lab readings run with no race piece published.
3. **Film.** The bench approves the opening film with `tests/film.php`, as the B1 fixture does, before the first workload. All workloads and lab loads therefore see the approved-film home page. The overlap's film worker pass finds no film waiting, because the prepared cuts stand in for the unqualified FFmpeg worker. It is reported as a no-op. Transcoding load is not represented (P6 MD-01).
4. **Resilience procedure, specified.**
   - Database restart: 25 users browse for 180 s after the warm-up. `docker compose restart sql` runs 60 s into the measured window. Recovery means no error in the final 60 s.
   - Database unavailable: one prepared placement is sent with the database stopped, under the 10 s rule. A diagnostic probe follows: `/health`, `/shop` and an empty checkout POST, with a 60 s limit, outside the 10 s rule. The database starts only after the probe ends, so no request is in flight when it returns. Then the identical retry and replay, with exactly one order and unchanged stock.
   - Clip: the whole file and `Range: bytes=65536-131071` every 5 s while 25 users browse for 120 s after the warm-up. Whole must return 200 and Range 206. The first Range was past the end of the 480 cut (705,086 bytes) and returned 416, which the error rule does not count, so the statuses are now asserted.
5. **Results recorded on failure.** Resilience steps write their result before their own check, so a failed check is still recorded.

The smoke runs also found an application defect, corrected in the same commit and described in [the P5B review](p5b-review.md): `SafeLog` did not implement Monolog's `ProcessorInterface`. Laravel could not build the only log channel and fell back to its emergency logger, which writes unfiltered messages, context and traces to `storage/logs/laravel.log`.

## 2. Harness

Set out in section 4 with the results, by file and command. Nothing in sections 1 and 3 changes after measurement. A correction would be a new, dated section that states what changed and why.

## 3. Gates that these measurements cannot close

Field Core Web Vitals, the chosen host's capacity, its web-server tier and limits, real networks and devices, real media and its rights, and a timed restore on the host. These stay P6 gates.

## 4. Results (measured at 92ca742)

Measured on 2026-12-17 at head `92ca742aa33887a17ce2e8b5b018629d0003c5bd` (tree `fe2bb53`), with sections 1–3 and the 1.8 corrections committed. Hosted Foundation run 50090163532 passed at that head. Every run below is reported, and none was repeated selectively. The tables are printed by `node dev/bench/report.mjs m1-92ca742 lab-92ca742` from the raw results. That script applies the rules in 1.3 and 1.4 and transcribes nothing by hand.

### 4.1 Harness and commands

| File | Role |
|---|---|
| `dev/bench/bench.yaml` | The `inverno-bench` stack: `sql` (1 CPU, 1 GiB, volume), `app` (1 CPU, 1 GiB, loopback port 18148), `load` (uncapped) |
| `dev/bench/prepare.sh` | Copies the committed application into the bench volume, applies OPcache settings, writes synthetic keys, migrates, seeds Edition II commerce and builds the production caches |
| `dev/bench/run.mjs` | Host driver. Guards the stack, sequences the steps, restarts the server, runs races, overlap and resilience, and checks invariants after each step |
| `dev/bench/load.mjs` | Generator in the `load` container: closed-loop users with their own documentation-range addresses, raw timings to JSONL |
| `dev/bench/race.php` | Race SKUs through the reviewed publish path, pending-order lookup, forked simultaneous confirmations, retirement |
| `dev/bench/invariants.php` | Database invariants, protected-history probes in rolled-back transactions, `--perturb` negative controls |
| `dev/bench/lab.mjs` | Browser lab: LCP, CLS, interaction latency, transfer and public JavaScript at gzip-6 and Brotli-5/11 |
| `dev/bench/report.mjs` | These tables |

```
docker compose -f dev/bench/bench.yaml -p inverno-bench up -d --build
sh dev/bench/prepare.sh
BENCH_RUN=m1-92ca742 node dev/bench/run.mjs serve film cold browse steady burst races overlap clip dbrestart controls
BENCH_RUN=m1-92ca742-dbdown node dev/bench/run.mjs dbdown
BENCH_RUN=lab-92ca742 node dev/bench/lab.mjs
```

Raw results are in `local-only/p5b-b2/perf/<run>/`: per-request JSONL, summaries, step results, the driver log and provenance. They are synthetic, and their SHA-256s are in the audit packet.

### 4.2 Measured readings

#### Server timing under load (TTFB, ms)

| Workload | Users | Requests (measured) | Errors | Dynamic p50 | Dynamic p95 | Dynamic max | Dynamic p95 vs 600 ms | Cacheable p95 | Cacheable p95 vs 300 ms |
|---|---|---|---|---|---|---|---|---|---|
| W10 | 10 | 1484 | 0 | 23.4 | 68.6 | 146.2 | met with headroom | 23.8 | met with headroom |
| W25 | 25 | 3681 | 0 | 24.0 | 75.4 | 344.1 | met with headroom | 24.3 | met with headroom |
| W50 | 50 | 7212 | 0 | 29.8 | 244.3 | 1142.6 | met with headroom | 91.7 | met with headroom |
| steady | 25 | 10976 | 0 | 23.7 | 76.7 | 554.8 | met with headroom | 24.3 | met with headroom |
| burst | 50 | 4834 | 0 | 29.6 | 234.4 | 1980.2 | met with headroom | 99.1 | met with headroom |
| overlap | 25 | 7362 | 0 | 23.6 | 74.4 | 412.3 | met with headroom | 23.1 | met with headroom |
| clip | 25 | 1514 | 0 | 24.4 | 83.6 | 259.7 | met with headroom | 22.5 | met with headroom |

#### Cold and warm (TTFB, ms, five restarts)

| Kind | First after restart (5 readings) | Second request (5 readings) |
|---|---|---|
| home | 359.8, 316.2, 330.8, 435.9, 304.5 | 47.6, 43.9, 41.6, 57.1, 43.7 |
| shop | 16.4, 23.4, 20.1, 24.6, 15.5 | 21.7, 17.6, 16.3, 20.5, 19.8 |
| product | 15.9, 27.8, 21.0, 21.2, 16.1 | 23.2, 21.3, 14.5, 16.1, 15.2 |
| collection | 21.8, 21.2, 15.4, 28.4, 19.7 | 14.9, 20.1, 15.7, 22.7, 16.1 |
| care | 10.2, 16.1, 8.5, 22.4, 9.0 | 9.2, 10.2, 9.4, 12.9, 9.3 |
| image | 14.1, 15.6, 17.6, 21.2, 14.9 | 8.0, 11.9, 8.2, 12.6, 8.7 |

#### Checkout writes (ms)

| Write | Count | p50 | p95 | max | p95 vs 1.5 s |
|---|---|---|---|---|---|
| Placement, race stage 1 (1–5 at once) | 150 | 195.8 | 444.6 | 619.4 | met with headroom |
| Confirmation, race stage 2 (1–5 at once) | 150 | 279.5 | 498.6 | 572.3 | met with headroom |
| Placement during overlap (every 30 s) | 20 | 128.9 | 178.2 | 265.7 | met with headroom |

Race rounds: 1 buyers 10/10 passed, 2 buyers 10/10 passed, 3 buyers 10/10 passed, 4 buyers 10/10 passed, 5 buyers 10/10 passed.

#### Lab readings (home page, five loads per profile, budget on the maximum)

| Profile | LCP median | LCP max | LCP vs 2.5 s | CLS max | CLS vs 0.1 | Interaction max | Interaction vs 200 ms | Errors |
|---|---|---|---|---|---|---|---|---|
| mobile | 1512.0 | 1880.0 | met, without headroom | 0.0000 | met with headroom | 216.0 | not met | 0 |
| desktop | 588.0 | 700.0 | met with headroom | 0.0001 | met with headroom | 72.0 | met with headroom | 0 |
| desktop-2x | 528.0 | 676.0 | met with headroom | 0.0001 | met with headroom | 160.0 | met, without headroom | 0 |

#### Transfer (bytes; 1 KB = 1,000 bytes)

| Item | Raw | gzip-6 | Brotli-5 | Brotli-11 | Budget | Verdict (gzip-6 / Brotli-5) |
|---|---|---|---|---|---|---|
| Initial transfer, mobile | 588909 | 510851 | 509212 | 507066 | 600 KB | met, without headroom / met, without headroom |
| Initial transfer, desktop | 448219 | 370161 | 368522 | 366376 | 600 KB | met with headroom / met with headroom |
| Initial transfer, desktop-2x | 775855 | 697797 | 696158 | 694012 | 600 KB | not met / not met |
| Public JavaScript (2 files) | 18995 | 7633 | 7301 | 6725 | 150 KB | met with headroom / met with headroom |
| Mobile film cut (480, prepared real asset c3e70839c1e8…) | 705086 | — | — | — | 1.5 MB | met with headroom |

Film bytes fetched during the lab loads, counted separately from initial transfer: 1391769, 3054180.


### 4.3 Film as a phone fetches it

The declared item is the prepared 480 cut, 705,086 bytes, which meets the budget with headroom. The lab's 390 px phone profile, at device pixel ratio 3, fetched the 720 cut instead: 1,391,769 bytes in each of its five loads. `resources/js/public.ts` chooses 480 only for a viewport of 480 px or less at pixel ratio 1, 720 up to 1024 px, and 1080 above that. That meets the ~1.5 MB budget, without headroom. Both desktop profiles fetched the 1080 cut, 3,054,180 bytes, for which A07 sets no budget. The film is counted apart from initial transfer, as declared. Whether a phone should receive the 480 cut is a P6 media decision (MD-02). B2 changes nothing.

### 4.4 Races and invariants

- 50 rounds, 10 for each of 1–5 simultaneous buyers. All passed every check in 1.6:
  - every placement accepted and its replay answered;
  - stage 1 left stock and stock events unchanged, with nothing reserved;
  - stage 2 confirmed exactly as many orders as units, refused the rest, and left them pending.
- The result is 150 orders, 110 confirmed and 40 pending, which matches the unit counts (10 + 10 + 20 + 30 + 40 confirmed).
- `invariants.php all` passed after every step: cold, browse, steady, burst, races, overlap, clip and the database restart.
- Each of the seven `--perturb` controls made the checker fail on its own invariant:
  - negative availability;
  - over-reservation;
  - a pending reservation;
  - a missing first revision;
  - an empty first revision;
  - an unreserved confirmed order;
  - writable protected history.
- The probes ran in rolled-back transactions. A later unperturbed check passed.

### 4.5 Overlap

- 25 users browsed for 10 minutes and a placement ran every 30 s: 7,342 page and image responses with status 200, and 20 placements with 204. There were no errors.
- `ops:backup` ran 120 s in and took 4,663 ms: 59 tables, 3,916 rows, 702 media objects, 162,979,224 bytes. The backup verified with `ops:restore --verify-only` and the synthetic offline key.
- The film worker pass took 997 ms and reported "No film waiting". It was a no-op, as declared in 1.8.

### 4.6 Resilience and media

- **Database restart.** 25 users browsed. 60 s into the measured window, `docker compose restart sql` took 1,532 ms, and the database was healthy 5,678 ms after the command. The run had 2,565 requests. 34 errors, all fast 500s, fell between 89.9 s and 93.4 s. The final 60 s had 742 requests and no errors. The service recovered without a manual step, and the invariants held.
- **Database unavailable during a checkout: not met as declared.**
  - With the database stopped, the prepared placement got no response within the 10 s rule.
  - The diagnostic probe, outside the rule, read `/health` 503 at 15,407 ms, `/shop` 500 at 15,376 ms and the checkout POST 500 at 30,788 ms.
  - In this stack each lookup of the stopped database's name takes about 3.9 s before failing (`local-only/p5b-b2/perf-dbdown-diagnostic.log`). The application sets no database connect timeout. So a request that tries to connect several times takes 15–31 s to fail.
  - Every other check held: no order was created during the outage, and the identical retry placed with 204 in 171.6 ms. The replay answered 204 in 79.7 ms. Exactly one order exists, the stock is unchanged, and the invariants pass.
  - On a host whose database is local, a stopped server usually refuses connections at once. That is not measured here. It becomes P6 item HO-06, with a connect timeout if the database is remote.
- **Clip under load.** While 25 users browsed, the approved 480 clip was fetched 24 times whole and 24 times by Range. Whole: 200, 705,086 bytes, total time p95 118.4 ms. Range: 206, p95 106.7 ms. No errors.
- **Upload limits.** Cited as declared: the 8 MiB image refusal and the 32 MiB film round trip. The new one-byte-over film refusal is in `p5-restore-safety`, with control `media-film-limit`.

### 4.7 Not met, and other observations

- **Initial transfer at 1440, device pixel ratio 2: not met.** 697,797 bytes at gzip-6 and 696,158 at Brotli-5, against ~600 KB. Images make up about 600 KB, mostly the two 1440-wide opening photographs (251,724 and 217,712 bytes). These are the authorised Edition II images, not the owner's final media. At ratio 1 the same page reads 370,161 bytes, with headroom. The phone reads 510,851, met without headroom. This goes to MD-02, with no design change in B2.
- **Interaction latency, phone profile: not met on the maximum.** The highest of five loads read 216 ms, the first load, with its click at 216 ms. The other four read 88–152 ms, and the median is 120 ms. This is a lab proxy under 4× CPU throttling, not field INP (HO-05).
- **Phone LCP:** 1,880 ms maximum, met without headroom. Lab LCP has no network delay (1.2), so it understates a real phone on a mobile network.
- **Tail latency at 50 users.** The p95s stay within budget with headroom. The maxima were 1,142.6 ms (W50) and 1,980.2 ms (burst), single slow responses on one CPU.
- **Cold start.** The first home page after each restart read 304.5–435.9 ms, and the second read 41.6–57.1 ms. Other kinds were already warm from the shared framework code.
- **Smoke runs found a product defect.** See 1.8 and the review (SafeLog).

### 4.8 Provenance

- The main sequence (`m1-92ca742`) recorded `exactHead: true` with nothing dirty.
- The database-unavailable step (`m1-92ca742-dbdown`) and the lab run (`lab-92ca742`) recorded two uncommitted documentation edits: `docs/p5b-traceability.md` and `docs/p6-qualification.md`. `application/` and `dev/` were identical to 92ca742.
- The bench serves the copy that `prepare.sh` made from that tree before the run.
- The smoke runs (`smoke-*`, `smoke-lab-1`) are not measurements.

### 4.9 What this does not show

These are readings of one portable stack on one Windows machine running Docker Desktop. Section 3 applies in full. They are not host capacity, field Core Web Vitals, a timed restore on a host, or a production RPO or RTO.
