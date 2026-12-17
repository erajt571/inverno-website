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
