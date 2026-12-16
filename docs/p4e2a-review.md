# P4E2A — Advanced Pricing Transactional Integration Review

## 1. Scope and Authorization Boundary
- **Authorized scope**: P4E1 audit corrections (R1 deterministic unit-identity rounding, R2 exact workload accounting & rule-version/definition binding), additive canonical `bdt-net-v3` persistence and historical replay, D2 multi-campaign redemption accounting, server-side publication/compatibility validation, transactional lifecycle integration (quotes, confirmations, material amendments, packing, dispatch, pre-dispatch cancellation), downstream exact-money integration (`Delivery`, `CaseBook`, `Obligations`, `Ledger`, `RedxBook`), and safe guest/Studio read-path compatibility.
- **Explicitly kept inactive / out of scope**:
  - P4E2B advanced Promotion Creator Studio UI and customer-facing multi-offer merchandising presentation.
  - D3 discretionary/manual promotional override workflow and UI.
  - Both previously recorded mandatory P4 exit gaps remain open and outside P4E2A (subsequent returns of accepted replacement items; safe resolved-case receipt/refund corrections beyond bounded reviewed gross).
  - Public and Studio advanced authoring remain inactive by default (`config('commerce.advanced_promotions') === false`, hardcoded with no env switch; `Offers::advancedEnabled()` additionally requires isolated `testing` + `inverno_testing` + `sql`; `/desk/offer` and `/desk/sample` HTTP routes accept P4D simple types only).

## 2. P4E1 Audit Corrections (R1 & R2)
- **R1 (Deterministic unit-identity rounding)**:
  - Reconciled with D1 and P4D `NetPrice::allocate()` parity (see full proof in `docs/p4e1-review.md`).
  - Stage 1 preserves exact-integer rules at their exact benefit (`rem = 0`), ranks fractional rules by `rem DESC`, and breaks equal remainder ties strictly by earliest canonical incremental unit `(sku_id, edition_id, ordinal)` whose unit discount strictly increases from `floor` to `ceil` — never campaign priority or campaign ID.
  - Stage 2 distributes each rule's integer-taka share across its rewarded units via deterministic largest-remainder + `(sku_id, edition_id, ordinal)` tie-break, matching P4D `NetPrice::allocate()` identically.
  - Independent `BruteForceOracle` updated without sharing production allocation logic; 1,500-scenario differential suite passes with 0 mismatches alongside the mandatory reversed-priority `333 + 333 @ 10%` regression suite.
- **R2 (Exact workload accounting & compatibility binding)**:
  - `Workload::analyze()` accounts honestly for standalone `bxgy` flow reconstructions (`1` each), overlapping search evaluations, final lexicographic reconstruction (`1` direct lex for 0-repeatable percent components; `search + 1` for repeatable components) within `MAX_FLOW_SOLVES = 128`, and bounds cumulative standalone minimum-spend `bxgy` repetition scans to `MAX_STANDALONE_SPEND_BXGY_SCANS = 256` (reducing worst-case standalone spend-BxGy from `1,162.87 ms` unbounded to `157.442 ms` median at `256/256` scans).
  - `Compatibility` binds exact per-campaign `ruleVersions` and SHA-256 canonical `ruleFingerprints`; `assertMatchesRules()` fails closed (`compatibility_version_mismatch` / `compatibility_definition_mismatch`) on any stale or modified rule definition.
  - `AdvancedEvaluator::evaluateWithMetrics()` instruments actual runtime flow solves and spend scans and asserts runtime work never exceeds `WorkloadReport` bounds.

## 3. Additive Schema Evolution & Database Guards (`2026_12_15_000019_advanced_pricing.php`)
- **Zero historical rewrites**: `2026_12_15_000018_pricing.php` and all existing `bdt-whole-v1` and `bdt-net-v2` records remain untouched.
- **Immutable `offer_compatibilities` table**:
  - Columns: `version` (strict sequential PK `1, 2, ...`), `pairs` (active published compatible pairs), `declared` (owner-declared pairs retained across pause and pruned on end), `rules` (exact `[campaign, version]` list of all published heads), `digest` (`SHA2(CONCAT(pairs, ':', rules), 256)`), `operation_id` (unique FK to `operations`), `epoch`, `created_at`.
  - Triggers: `offer_compat_insert` verifies live `offer.change` operation + owner epoch + sequential version + every rule exists as `published` in `offer_versions` + every pair references two distinct listed rules in canonical order + exact SHA-256 digest; `offer_compat_update` and `offer_compat_delete` enforce immutability.
- **Extended `order_revisions.revision_amounts`**: Permits `bdt-net-v3` with valid JSON and whole-taka bounds (`<= 9007199254740991`), preserving `bdt-whole-v1` and `bdt-net-v2` clauses.
- **Extended `order_seals.net_seal` trigger**:
  - Preserves `bdt-whole-v1` and `bdt-net-v2` branches verbatim.
  - For `bdt-net-v3`: validates published `applicable` rules, `offer_compatibilities` version & exact `(campaign, version)` rule binding, authorized compatibility pairs (forbidding unanchored pairs with null compatibility version), D1 ceiling equation, selected campaign totals/uniqueness/pairwise compatibility, 1-to-1 `order_lines` match, window-function 1-based contiguous non-overlapping segment conservation (`unit_net + unit_discount = unit_price`, `SUM(qty) = line.quantity`, `SUM(qty * unit_net) = line.net`, `SUM(qty * unit_discount) = line.discount`), and per-campaign `qualifier_units` / `reward_units` / `discount` attribution.
- **Extended `financial_events.net_terms` trigger**: Enforces `allocation.version = 1` for `bdt-whole-v1`, `version = 2 + SHA2(pricing, 256)` for `bdt-net-v2`, and `version = 3 + SHA2(pricing, 256)` for `bdt-net-v3`.
- **Safe downgrade**: Refuses `down()` whenever any `offer_compatibilities` row, `bdt-net-v3` revision, or advanced `bxgy`/`mix_match` offer exists; cleanly restores `018` schema and triggers when only `v1`/`v2` history exists.

## 4. Canonical Replay, D2 Redemption, Amendments & Downstream Financial Contract
- **Canonical replay (`Agreement::replay()` + `Obligations::history()`)**:
  - Reconstructs `bdt-net-v3` solely from immutable `order_lines`, signed `editions`, published `offer_versions` (with sealed `start=null, end=null`), and immutable `offer_compatibilities` (verifying digest, exact rule-version binding, and exact induced compatibility subgraph — catching both forged and suppressed pairs).
  - Re-runs `AdvancedEvaluator::evaluate()` with explicit availability map and requires byte-identical canonical JSON and exact totals.
- **Server-side authority & safe JavaScript integer boundary**:
  - Internal `exact_discount_bps` / `exact_benefit_bps` can exceed `Number.MAX_SAFE_INTEGER` (`9,007,199,254,740,991`), and full 100-row `bdt-net-v3` JSON can exceed the 32 KB client request cap.
  - Authoritative `bdt-net-v3` JSON remains strictly server-side (`order_revisions.pricing`); quote and edit HMAC fingerprints bind `$price->seal()`; `AdvancedPrice::customerScenarios()` and `studioScenarios()` strip `segments`, `exact_discount_bps`, `exact_benefit_bps`, `applicable`, `compatibility`, and private coupon digests.
- **D2 multi-campaign redemption accounting (`Offers::used()`, `activeSet()`, `availableAll()`)**:
  - Unions `bdt-net-v2` (`$.scenarios[0].campaign`) and `bdt-net-v3` (`JSON_TABLE` over `$.scenarios[0].campaigns[*]`) with `COUNT(DISTINCT order_id)` across `confirmed`, `packed`, and `dispatched` current revisions.
  - Live evaluation paths always receive an authoritative locked `array<int, bool>` availability map (never `null`).
  - Multi-campaign confirmations and edits check all newly consumed campaigns atomically inside the locked transaction (`users id=1 FOR UPDATE` → `order_policy` → `Selection::lock` → `orders`), preventing partial consumption or stock reservation on single-campaign exhaustion.
  - Pre-dispatch cancellation releases all selected campaigns once (idempotent on retry); post-dispatch partial acceptance and returns never restore capacity.
- **Publication & compatibility guards**: `Compatibility::fromPairs()` + `Workload::assertValid()` execute across `draft`, `publish`, `resume`, `pause`, `end`, and `setCompatibility()`, preventing version revisions or pause/resume cycles from bypassing compatibility or workload limits.
- **Material amendments (`Agreement::amend()`)**:
  - Unchanged items/fees subset (including `Zone::Unknown` resolution) replays the exact sealed rules and immutable `compatibility.version` even after expiry or pause.
  - Edits that touch no winning rules retain only winning rules and their original `compatibility.version` (never reviving expired losing rules).
  - Partial edits touching some winners while leaving others untouched verify that live recalculation preserves every untouched winner's exact version, discount, and line-level segments; otherwise fail closed (`409`) requiring explicit `reprice: true` plus renewed customer agreement (`agreed: true` + matching `fingerprint`).
- **Downstream exact-money integration (`Delivery`, `CaseBook`, `Ledger`, `RedxBook`)**:
  - `Delivery` slices accepted ordinals via `AdvancedPrice::sliceLine($line, 0, $accepted)` — never averaging heterogeneous units or consulting current catalogue prices.
  - `CaseBook` computes non-contiguous returned ordinal ranges via `AdvancedPrice::sliceRanges()` and records exact Studio `unit_details` (`from`, `qty`, `unit_net`, `unit_discount`, `role`, `campaign`, `version`) without leaking them into `GuestAccess::status()`; retains mandatory `'treatment' => 'original_net'` owner confirmation and original-vs-replacement parcel separation.
  - Exact integer-poisha obligations, partial/fractional actual receipts and refunds, refundable balances, no duplicate advance allocation, and strict REDX bank-settlement isolation from customer balances remain conserved.

## 5. Independently Calculated Financial Reference Example (Verified in `AdvancedIntegrationTest`)
- **Basket & offers**: 5 × SKU A @ BDT 1,200 (`600,000` poisha gross) + inside delivery BDT 80 (`8,000`); compatible `bxgy` (Buy 1 Get 1 80% off, max 2 reps, cap 1) + `delivery` (BDT 80 off, cap 1).
- **Agreed ordinal unit net values**: `[120,000 (qual), 120,000 (qual), 24,000 (reward), 24,000 (reward), 120,000 (unused)]` → merchandise net `408,000`, fee `0`, total `408,000`.
- **Fractional advance + handover**: verified bank advance `100,001` → dispatch COD = `307,999` (`exact_agreed = true`).
- **Partial acceptance (3 accepted, 2 returning, agreed fee `8,000`)**:
  - Exact accepted ordinals 1..3 = `120,000 + 120,000 + 24,000 = 264,000` (distinct from naive average `3 × 81,600 = 244,800`).
  - Revised obligation = `264,000 + 8,000 = 272,000`; verified REDX original gross = `171,999` (`100,001 + 171,999 = 272,000`, `due = 0`).
- **Non-contiguous accepted returns + paid replacement**:
  - Case 1 claims `[0, 1]` (`120,000`), Case 2 claims `[1, 1]` (`120,000`), Case 1 declined → hole `[0, 1]` freed without shifting Case 2.
  - Case 3 claims 2 accepted units → non-contiguous `[[0, 1], [2, 1]]` = `120,000 + 24,000 = 144,000` (`qualifier` + `reward`), approved with `treatment = 'original_net'` + replacement SKU R (`150,000 + 8,000 = 158,000`).
  - Original liability = `272,000 - 144,000 = 128,000`; replacement liability = `158,000`; total = `286,000`; replacement COD = `286,000 - 272,000 = 14,000` (zero duplicate advance allocation).
  - Replacement delivered & collected (`14,000`) → total collected = `286,000` (`due = 0`).
  - Case 2 approved (`120,000` refund) and paid in two fractional partial refunds (`59,999 + 60,001 = 120,000`) → final customer net = `166,000`, `due = 0`, `refund = 0`.
  - REDX batch settles both shipments separately (`171,999 + 14,000 = 185,999`) with zero change to customer balances; both campaign capacities remain `used = 1`.

## 6. Pinned Lab Performance & Lock-Duration Measurements
Measured on pinned local Docker runtime (`PHP 8.4.28`, `MariaDB 11.4.14-MariaDB-ubu2404`, representative 5-row / 12-unit / 8-campaign advanced workload with `BxGy` + `MixMatch` + `Percent` + `Delivery` + 5 compatible pairs):

| Operation & Lock Profile | Runs | Median (ms) | p95 (ms) | Max (ms) |
| --- | ---: | ---: | ---: | ---: |
| `PendingOrders::quote` (`Zone::Unknown`, 2 scenarios, `users id=1 FOR SHARE`) | 15 | 10.078 | 20.727 | 21.604 |
| `PendingOrders::quote` (`Zone::Inside`, 1 scenario, `users id=1 FOR SHARE`) | 15 | 10.684 | 18.247 | 22.183 |
| `PendingOrders::submit` (`bdt-net-v3`, `net_seal` + `Agreement::replay` + `net_terms`) | 15 | 48.202 | 75.566 | 81.288 |
| `Lifecycle::confirm` (`users id=1 FOR UPDATE` + D2 `used()` + stock + replay) | 15 | 28.190 | 49.519 | 58.141 |
| `Delivery::outcome` + `CaseBook::request` (partial acceptance + ordinal return) | 5 | 45.656 | 58.910 | 74.968 |

- Peak memory: `30.00 MB`.
- Computational worst-case bounds (`advanced-pricing-benchmark.php`, B1–B11): documented in `docs/p4e1-review.md` (peak `6.65 MB` real / `8 MB` alloc).
- **Qualification limitation**: These timings are pinned local Docker lab measurements only; production-host qualification on target shared hosting remains a separate later gate.

## 7. Explicit P4E2B Integration Dependencies
P4E2B (only after separate explicit owner authorization) can build directly on these verified server-side contracts without altering core invariants:
1. **Studio authoring & compatibility routes**: Expose `Offers::changeAdvanced()` and `Offers::setCompatibility()` behind owner-authorized Studio `/desk/*` routes with full Promotion Creator validation feedback (displaying `WorkloadReport` limits & actionable 422 reasons) and compatibility pair editor.
2. **Studio multi-offer order/case/delivery presentation**: Render `order.price[*].selected` (all winning campaigns, versions, repetitions, and discounts) in `Summary.vue`, exact ordinal qualifier/reward unit breakdown (`c.items[*].unit_details`) in `CaseDetail.vue`, and server-computed ordinal acceptance preview in `Delivery.vue` (server `Delivery::outcome()` already enforces exact `AdvancedPrice::sliceLine()`).
3. **Customer-facing presentation**: Enhance storefront/checkout/status copy (`savings.blade.php`, `bag.ts`, `guest.ts`, `guest.blade.php`) for multi-offer / BxGy / Mix-and-Match savings using only bounded customer-safe `AdvancedPrice::customerScenarios()` fields.
4. **Activation switch**: Govern public/Studio activation through an explicitly reviewed release/activation gate replacing the isolated test-only `Offers::advancedEnabled()` check after P4E2B independent audit and production-host qualification.
