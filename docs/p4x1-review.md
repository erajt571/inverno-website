# P4X1 — Subsequent Returns and Exchanges of Accepted Replacement Merchandise Review

## 1. Authorization, Context Provenance, and Checkpoints
- **Explicit authorization & initial consumed context**: `origin/context/live` commit `50d81771edfb7fd64682edcc927d60f0c39db017` (`docs/context/planning.md` entry `## 2026-12-16 — P4X1 explicitly approved (Antigravity Neon Extra High)` authorizing Antigravity Gemini 4 Neon Extra High as exclusive writer for P4X1 across two verified implementation checkpoints).
- **Latest synchronized `context/live` revision prior to final commit**: `0d85033302103570bb4a25788cc99b9971e02324` (Checkpoint 1 synced cleanly). All six normative context documents remained unchanged throughout P4X1:
  - `docs/context/protocol.md`: `d3b8b9249baca4f45ea0c0a0ae2968b3ed6efc57`
  - `docs/context/planning.md`: `05b588642cc18e94291b4055fabfd04a4674e869`
  - `docs/context/build-baseline.md`: `e934e815e8b5e2c375f1de3d63c57de8159ee419`
  - `docs/context/studio-specification.md`: `f400979ad796b54c13e8ec0f8e1c8287a94880ae`
  - `docs/context/technical-architecture.md`: `bc8774c5666a9941868aa41fe2aff02681874557`
  - `docs/context/integrated-preproduction-audit.md`: `4bbd80c440ee56e067ceb629852cd9e9e5b86050`
  - `docs/context/development.md` (pre-Checkpoint 2 final sync): `e8182ac4de1d387df6c3bc2b4e5b57ee6d9b4700` (initial read: `5456517c36e14a3a637407bdcad169e8f90d3a84`)
- **Branch / PR / Accepted Dependency**:
  - Implementation branch: `codex/p4-business-operations` (Draft PR `#10`, open/draft/unmerged, base `main` `9cac7cdb529b033b77dfae83b3826c97b6d901c9`).
  - Accepted P4E2B2 dependency SHA: `b4d4e7cb6be534a1d6e6758fae693993e3cdc4d2`.
- **Two verified P4X1 checkpoints**:
  - **Checkpoint 1** (`313f6b5b3e05ac35ae91f4d983de6ffe76eb5d6f`, remotely verified & synced at `0d85033302103570bb4a25788cc99b9971e02324`): Canonical source identity (`CaseOrigin`), deterministic replacement eligibility & hole-preserving unit ordinal allocation (`CaseBook`), source-specific liability & credit conservation, parent-child dependency protection, additive immutable `case_origins` schema + MariaDB SQL triggers (`2026_12_16_000022_replacement_returns.php`), `allocation.version = 5` replay, populated `021 -> 022` upgrade & downgrade refusal tests, while keeping incomplete live creation gated in `CaseStock::prepare()`.
  - **Checkpoint 2** (final P4X1 commit on `codex/p4-business-operations`; exact pushed remote SHA, exact-head hosted Foundation CI run/job IDs, and final `context/live` sync recorded in `docs/context/development.md`): Full transactional integration (`CaseStock`, `Ledger`), Inverno Studio mobile workflow (`Cases.vue`, `CaseDetail.vue`, `Inspection.vue`, `Delivery.vue`, `core.ts`), customer-safe order status (`guest.blade.php`), end-to-end integration/concurrency/rollback/retry/HTTP/WebAuthn/REDX tests (`ReplacementReturnIntegrationTest.php`), synthetic mobile browser verification (`p4x1Studio.mjs` at `390` and `320` CSS px), full pinned `dev/check.sh`, and this review document.

## 2. Canonical Source Identity & Parent-Child Lineage Design
- **Versioned canonical source identity (`application/app/Finance/CaseOrigin.php`)**:
  - Represents every accepted-replacement return/exchange origin with immutable version-1 canonical fields: `version` (`1`), `kind` (`replacement`), `order_id`, `parent_case`, `source_shipment` (handover entry), `source_outcome` (delivery outcome entry), `source_line` (anchored to handover entry), `sku_id`, `edition_id`, `unit_price`, `accepted_quantity`, `source_day`, and bounded `depth` (`1 <= depth <= 16`).
  - Never relies on bare SKU IDs, current product titles, current catalogue prices, or ambiguous line indices; multiple replacements and original lines sharing the same SKU remain strictly distinct by `(parent_case, source_shipment, source_outcome)` and independent ordinal ranges.
  - **Strict validation & anti-forgery invariants**:
    - Enforces same-order membership (`order_id`), existing dispatched parent case, actual recorded `source_outcome` with `accepted > 0`, `parent_case < source_shipment < source_outcome < case_no`, strict acyclicity (`depth = parent.depth + 1`, bounded at `MAX_DEPTH = 16`), exact historical `sku_id`, `edition_id`, `unit_price`, `accepted_quantity`, and `source_day`.
    - Cross-order, nonexistent, unaccepted, future, self-referential, cyclic, and forged origin fields are rejected deterministically (`409` / `422`).
    - Canonical `origin_seal` binds `SHA-256` over `(order_id, case_no, origin_version, parent_case, source_shipment, source_outcome, source_line, sku_id, edition_id, unit_price, accepted_quantity, source_day, depth, parcel_reports.details)` in both PHP (`CaseOrigin::record()` / `verifyCanonical()`) and MariaDB (`origin_INSERT` trigger).

## 3. Eligibility, Commercial Policy, & Source-Specific Liability Conservation
- **Accepted vs unaccepted replacement separation (`CaseBook.php`)**:
  - `CaseBook::eligibleReplacements()` exposes only successfully accepted units (`accepted > 0`) on delivered/partially delivered replacement shipments.
  - Unaccepted (`returning` / `missing` / `refused`) replacement units continue strictly through the existing `receive_back` / `inspect_back` workflow; partial replacement acceptance preserves disjoint eligible quantities with zero overlap.
  - `CaseBook::eligible()` and `CaseBook::ranges()` remain isolated to original-parcel cases (never confusing replacement `source_line` IDs with `order_lines.id`), while `CaseBook::replacementRanges()` allocates deterministic, hole-preserving ordinal unit slices per parent replacement across active and resolved child claims.
  - Declined or safely cancelled claims release only unused eligibility; resolved or inspected/consumed units are never released.
- **Commercial policy & 72-hour window**:
  - Preserves existing 72-hour exchange/return assessment calculated from the **source replacement's recorded receipt timestamp** (not the original order's delivery), mandatory customer rights exception checks (`late` + `exception: true`), merchant-fault (`wrong` / `defect`) zero-fee protection, customer agreement requirements, inspection-before-restock rules, and existing 48-hour case refund deadlines.
  - Child claims are permitted cleanly even when the parent case is already `resolved`, without reopening the parent case; opening a child case never resets an existing outstanding refund deadline.
- **Source-specific liability & credit conservation (`CaseBook::sourceLiabilities()`, `liabilities()`)**:
  - Each finalized case deducts its credit strictly from its own source liability bucket (`$source = $c['origin']['parent_case'] ?? 0`): original returns deduct from bucket `0`; child claims against parent case `P` deduct from bucket `P`.
  - Source delivery fees are never credited as merchandise; subsequent replacement charges (and approved new delivery fees) accrue in the child case's own bucket under existing lifecycle timing.
  - Nonnegative invariants (`merchandise >= 0` and `total >= 0` per source bucket) are enforced in both PHP and MariaDB.
- **D4 promotional & historical format isolation**:
  - Preserves `bdt-whole-v1`, `bdt-net-v2`, `bdt-net-v3`, `bdt-net-v4`, `bdt-net-v5`, and existing D4 retained-basket records unchanged.
  - Replacement-origin child cases never enter `CaseBook::evaluateAcceptedCase()`, `activeUnitNets`, or `approvedSequence`; submitting `treatment` or `adjustment_version` on a replacement child case is rejected (`422`), and `case_origin_guard` rejects any `promotion_adjustment` on child cases in SQL.

## 4. Historical Replay, Persistence & Migration `022` Design
- **Additive migration `application/database/migrations/2026_12_16_000022_replacement_returns.php`**:
  - Adds immutable `case_origins` table with foreign keys to `parcel_reports`, `skus`, `editions`, `operations`, plus SQL CHECK constraints (`parent_case < source_shipment < source_outcome < case_no`, `origin_version = 1`, `accepted_quantity >= 1`, `depth BETWEEN 1 AND 16`).
  - Adds immutable SQL triggers `origin_INSERT`, `origin_UPDATE`, `origin_DELETE` (enforcing exact seal integrity, parent lineage, and append-only immutability) and `case_origin_guard` (`BEFORE INSERT ON financial_events`, enforcing `allocation.version = 5`, source non-oversubscription, no `promotion_adjustment`, and blocking parent `outcome` corrections once a committed child exists).
  - Leaves all existing `001`–`021` tables, rows, triggers, and historical seals untouched.
  - Downgrade (`down()`) refuses removal with `Preserve replacement return history.` whenever any `case_origins` row or `allocation.version = 5` event exists (also empirically confirmed during local verification).
- **Deterministic replay (`Ledger.php`)**:
  - `allocation.version = 5` (carrying canonical `origin` + `source_liabilities`) is emitted **strictly** for replacement-origin child case events and refunds targeting child cases; all historical `v1`–`v4` records and ordinary original-parcel cases replay byte-identically without mutation.
  - `Ledger::read()` and `CaseStock::lock()` guard `case_origins` access with `Schema::hasTable('case_origins')` so pre-022 databases upgrade and replay cleanly (`FinanceUpgradeTest`).

## 5. Stock, Concurrency, Financial & REDX Settlement Safeguards
- **Stock & lock ordering (`CaseStock.php`, `Ledger.php`)**:
  - `CaseStock::lock()` gathers and sorts all original order SKUs, active case SKUs, `case_origins.sku_id`, and incoming `$payload['origin']['sku_id']` / proposed replacement SKU before acquiring `Selection::lock()` and `orders` `FOR UPDATE`, eliminating lock-inversion deadlocks.
  - Request and approval never restock merchandise; only verified inspection (`inspect`) restocks sellable units of the actual source replacement SKU (or verified `actual_sku` on wrong-item returns), while damaged and lost units stay out of sellable stock.
  - Subsequent replacement approval reserves stock, packing validates reservation, dispatch deducts stock, and safe cancellation releases only genuinely unused eligibility and reservations.
- **Atomicity, concurrency & idempotency**:
  - `Ledger::record()` canonicalizes `origin`, inserts `parcel_reports`, inserts and verifies `case_origins`, inserts `financial_events` (guarded by `case_origin_guard`), writes `redx_snapshots`, applies `CaseStock`, writes `case_tasks`, and writes `outbox` inside one single-level MariaDB transaction.
  - Proven via real two-connection independent PHP worker processes (`lifecycle-worker.php`) against MariaDB: competing claims against the same accepted replacement unit serialize cleanly (`1` succeeds, `1` fails `409`); competing reservations for the last scarce replacement SKU serialize cleanly (`1` succeeds, `1` fails `409`); mid-transaction failure via SQL `outbox` trigger rolls back all linked rows atomically; exact committed retries return identical responses without duplicating events, `case_origins`, stock movements, snapshots, or outbox rows.
- **Parent dependency protection & REDX settlement conservation**:
  - Once a committed child claim exists (`hasCommittedChild()`), direct parent `outcome` edits, direct parent `collection` corrections, and reviewed collection withdrawals are blocked cleanly with explicit dependency errors (`409`).
  - `CaseBook::ancestorCollectionsVerified()` prevents dispatching or resolving a child case while any ancestor shipment's gross collection remains unverified (`null`).
  - Each shipment (original, first replacement, subsequent replacements) retains its own independent immutable booking, COD, gross collection, and REDX receivable key; adding a child return or subsequent exchange creates zero duplicate courier receivables, expenses, or bank receipts.
  - Existing resolved-case receipt/refund guards remain intact; broader resolved-case corrections remain strictly out of scope for P4X2.

## 6. Independently Calculated Verification Examples
1. **Mandatory Example 1 — First Exchange + Subsequent Defect Return (`ReplacementReturnFoundationTest` & `ReplacementReturnIntegrationTest`)**:
   - Original order: merchandise BDT 1,200 + delivery BDT 80 = **BDT 1,280**; verified original collection = **BDT 1,280**.
   - First exchange (`fit`): credits original merchandise once (**−BDT 1,200**), adds first replacement BDT 1,000 + agreed delivery BDT 80 = **BDT 1,080** -> revised obligation **BDT 1,160**, refund due **BDT 120**. After recording verified refund BDT 120, verified net receipts = **BDT 1,160**, parent resolved.
   - Subsequent defect return against accepted BDT 1,000 replacement (no replacement, merchant-fault fee BDT 0): credits source replacement bucket once (**−BDT 1,000**), original bucket remains **BDT 80** (original delivery), parent bucket remains **BDT 80** (first replacement delivery) -> revised obligation **BDT 160**, refund due **BDT 1,000** (not auto-transferred). After recording verified refund BDT 1,000, verified net receipts = **BDT 160**, due = **BDT 0**, refund due = **BDT 0**.
2. **Subsequent Exchange with Second Replacement at Different Agreed Price (`ReplacementReturnFoundationTest` & `ReplacementReturnIntegrationTest`)**:
   - Continuing from accepted BDT 1,000 replacement (`T = BDT 1,160`, `C = BDT 1,160`): child exchange credits first replacement **−BDT 1,000**, adds second replacement **BDT 1,500** + agreed delivery **BDT 80** -> revised obligation **BDT 1,740**, additional COD due **BDT 580**. Verified second replacement collection **BDT 580** brings net receipts to **BDT 1,740** (`due = 0`, `refund = 0`), with chained depth-2 grandchild return against the BDT 1,500 replacement conserving cleanly to **BDT 240** (`refund due = BDT 1,500`).
3. **Synthetic Mobile Browser Examples (`p4x1Studio.mjs`, `advanced_promotions = false`)**:
   - Journey 1 (Defect return): Original `Sora Knit Top` BDT 1,200 + 80 = **BDT 1,280** -> Exchange 1 for `Linen Wrap Scarf` BDT 600 + 80 -> `T = BDT 760`, refund **BDT 520** paid, parent resolved -> Subsequent defect return of `Linen Wrap Scarf` -> `T = BDT 160`, refund due **BDT 600** -> verified refund BDT 600 & resolved.
   - Journey 2 (Subsequent exchange): Same Exchange 1 (`T = BDT 760`, `C = BDT 760`) -> Subsequent exchange for `Velvet Drape Jacket` BDT 1,800 + 80 -> credit **−BDT 600**, new charges **+BDT 1,880**, additional COD **BDT 1,280** -> `T = BDT 2,040`, verified net receipts **BDT 2,040** (`BDT 1,280 − 520 + 0 + 1,280`), chained `"Later replacement"` eligibility verified.
4. **Additional Verified Arithmetic & Policy Scenarios**:
   - Partial accepted-replacement returns (e.g., 2 accepted of 3 shipped: 1 returning stays on parent `back`, 2 accepted split across two independent child cases without overlap), fractional actual receipts/refunds (`BDT 120.55` / `BDT 59.45` exact integer poisha), same-SKU distinction across original + two distinct replacements, discretionary `bdt-net-v4` & BOGO D4 original-order isolation, and un-reset existing refund deadlines.

## 7. Studio & Customer-Safe Presentation
- **Inverno Studio (`Cases.vue`, `CaseDetail.vue`, `Inspection.vue`, `Delivery.vue`, `core.ts`)**:
  - Ordinary original-order returns remain fast and unchanged (no `"Delivered parcel"` picker is shown unless eligible accepted replacements exist).
  - When accepted replacements exist, `"New return or exchange"` offers plain-language parcel choices (`Original delivery`, `First replacement`, `Later replacement`, piece name/variant, delivery date, remaining eligible count, agreed historical price) with zero internal shipment IDs, ordinal ranges, or ledger bucket names.
  - Child cases display a calm origin tag (`From First replacement (Case N) · Delivered YYYY-MM-DD`), accurate source-replacement credit summaries, sealed item labels during inspection, and open-case visibility in `/cases` even after the parent case is resolved.
  - `Delivery.vue` locks parent replacement outcome edits and directs parent collection corrections to REDX settlement review with a clear explanation once a committed child exists.
- **Private Customer Order Status (`guest.blade.php`)**:
  - Extends existing Edition II private status minimally to show `"Return of replacement"` / `"Exchange of replacement"`, `"Returned piece · <name>"`, agreed credit/charges, replacement tracking, current total, verified receipts/refunds, and refund deadlines.
  - Verified zero leakage of internal `case_origins`, `source_liabilities`, `source_shipment`, `source_outcome`, `parent_case`, `origin_seal`, owner notes, receipt proofs, or promotional internals.

## 8. Actual Verification Results
### Pinned Local Verification Pipeline (`dev/check.sh`)
Executed cleanly on a fresh ephemeral MariaDB container (`docker compose -p inverno-p1 -f compose.yaml rm -f -s sql` -> `docker compose -p inverno-p1 -f compose.yaml run --rm -T check`) using pinned **PHP `8.4.28`**, **MariaDB `11.4.14`**, **Node `v24.24.0`**, **npm `11.21.3`**, **Composer `2.11.3`**:
- `composer validate --strict`, `composer install --no-interaction --prefer-dist --no-progress`, `composer check-platform-reqs`, `composer audit --locked`: **PASS** (`0` advisories).
- `npm ci --ignore-scripts`, `npm audit --audit-level=moderate`: **PASS** (`0` vulnerabilities).
- `vendor/bin/pint --test`: **PASS** (`174` files).
- `vendor/bin/phpstan analyse --no-progress --memory-limit=512M` (level 6): **PASS** (`[OK] No errors`).
- Intentional failing assertion negative control: **PASS** (`Intentional failing assertion correctly rejected (1).`).
- `npm run typecheck` (`vue-tsc --noEmit`) & `npm run build` (`vite build`): **PASS** (`640 modules transformed`).
- Migrations `001`–`022` up -> full rollback (`022`–`001`) -> up (`001`–`022`): **PASS**.
- PHPUnit (`--fail-on-warning --fail-on-risky --fail-on-skipped --fail-on-empty-test-suite`):
  - `empty-order-history` (`Tests\Inventory`): **1 test, 9 assertions — OK**.
  - `studio-upgrade` (`Tests\StudioUpgrade`): **1 test, 14 assertions — OK**.
  - `finance-upgrade` (`Tests\FinanceUpgrade`, including `021 -> 022` populated upgrade & partial DDL/trigger refusals): **1 test, 73 assertions — OK**.
  - Main suite (including `ReplacementReturnFoundationTest` 6 tests + `ReplacementReturnIntegrationTest` 5 tests, plus all existing P4B2/P4C/P4D/P4E2A-R/P4E2B1/P4E2B2/D4/oracle/security/workflow tests): **238 tests, 29,944 assertions — OK**.
  - **Combined local pipeline total**: **241 tests, 30,040 assertions — OK**.
- Default-disabled guard verified: `application/config/commerce.php` retains `'advanced_promotions' => false`.

### Synthetic Mobile Browser Journeys (`application/tests/p4x1Studio.mjs`)
Executed locally against isolated `inverno_testing` via Playwright + Edge Chromium (`channel: msedge`) with virtual WebAuthn passkey authentication and `commerce.advanced_promotions = false` at both **`390×844`** and **`320×640`** CSS px:
- **0 console errors**, **0 page errors**, **0 horizontal overflow** (`scrollWidth <= innerWidth`) across every Studio and customer status screen tested.
- Covers ordinary original-return fast path, resolved-parent subsequent defect return, `/cases` open-queue visibility, Studio approval/inspection/refund/resolution, parent `Delivery.vue` dependency lock, subsequent exchange with higher-priced second replacement, chained `"Later replacement"` eligibility, and private customer `/order/status` verification with zero private-data leakage.
- **Gitignored local visual captures** (inspected locally, intentionally outside Git under `local-only/p4x1/`):
  - `local-only/p4x1/p4x1-request-390.png`
  - `local-only/p4x1/p4x1-approve-390.png`
  - `local-only/p4x1/p4x1-guest-return-390.png`
  - `local-only/p4x1/p4x1-parent-locked-390.png`
  - `local-only/p4x1/p4x1-chained-exchange-390.png`
  - `local-only/p4x1/p4x1-guest-exchange-390.png`

### Hosted CI & Secret Scanning
- Pre-commit Gitleaks secret scanning remains enabled locally (`0` leaks verified).
- Final Checkpoint 2 commit is pushed to `codex/p4-business-operations` without `[skip ci]`; exact remote SHA, exact-head hosted Foundation CI run/job status (Gitleaks + detection proof, locked build + SQL checks, Chrome Studio session, Chrome storefront regression guard), worktree cleanliness, and final `context/live` sync SHA are recorded in `docs/context/development.md` on `context/live`.

## 9. Remaining Limitations, Unexecuted Verification, and Scope Boundaries
- **Browser emulation vs physical device**: Local mobile journeys used Playwright + Edge Chromium (`390×844` and `320×640` CSS px with virtual WebAuthn), not physical iPhone / Safari WebKit hardware qualification. Real iPhone testing remains an open staging/pre-launch gate.
- **Legacy manual script note**: The non-CI historical P4B2 manual script `application/tests/studioCommerce.mjs` (line 889) previously asserted that `New return or exchange` disappeared immediately after resolving a first exchange; it was left untouched as out-of-scope legacy test script, while P4X1 synthetic journeys live in `application/tests/p4x1Studio.mjs`.
- **Mandatory P4 exit requirement still outstanding — P4X2**: Broader resolved-case receipt and refund corrections (**P4X2**) were explicitly excluded from P4X1 and **remain an outstanding mandatory P4 exit requirement**.
- **Other excluded & preserved gates**: P4F (insights/alerts/reports/settings), P4G (content operations), P5 (production-host qualification), P6 (production launch), deferred P4-exit promotional copy corrections, `commerce.advanced_promotions = false` default, and all staging, device, backup/recovery, security, legal, inventory, performance, and launch gates remain intact. PR `#10` remains open/draft and unmerged.

## 10. Readiness Statement
- **P4X1 (first mandatory P4 exit requirement — subsequent returns and exchanges of accepted replacement merchandise)** is implemented, locally verified across the full pinned pipeline and synthetic mobile browser journeys, and ready for independent ChatGPT review upon exact-head hosted Foundation CI verification.
- **P4X2** remains explicitly retained as an outstanding mandatory P4 exit requirement.
- Implementation stops here pending independent ChatGPT review and subsequent explicit owner authorization.
