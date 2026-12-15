# P4E1 review & P4E2 integration contract · advanced promotion evaluator (`bdt-net-v3`)

Draft [PR #10](https://github.com/erajt571/inverno-website/pull/10) extends `codex/p4-business-operations` from accepted AG-01–03 head `6177aeaf1d089fdb9931a2ae6e7b1ac3509324d7` (built atop accepted P4D `654376978a71a2c50e48b93301a26c6dfe05ee4f` and base `main` `9cac7cdb529b033b77dfae83b3826c97b6d901c9`). P4E1 delivers the isolated, pure, deterministic, versioned computational foundation for advanced promotions (`App\Pricing\Advanced\*`).

No existing P4D classes (`NetPrice`, `Rule`, `Agreement`, `Offers`), migrations (`001`–`018`), public/Studio routes, checkout/order writers, or UI files were modified. Historical `bdt-whole-v1` and `bdt-net-v2` semantics remain byte-identical.

## 1. Supported promotion and compatibility contracts

All definitions are validated via `RuleDefinition::fromArray()` (and `RuleDefinition::fromP4d()` for P4D simple rules):

| Type | Scope(s) | Benefit & threshold semantics | Overlapping stack eligibility |
|---|---|---|---|
| `percent` | Single `Scope` (inclusions + exclusions) | `value` in `1..10000` bps on assigned eligible units; optional `quantity` (`0..9999`), `spend` (whole-taka poisha). | Linear when `spend = 0` |
| `fixed` | Single `Scope` | `value` in whole-taka poisha (`min(assigned_subtotal, value)`); optional `quantity`, `spend`. | Disjoint merchandise scopes or delivery only |
| `delivery` | Single `Scope` (pre-discount qualifying merchandise) | `value` in whole-taka poisha (`min(fee, value)`); optional `quantity`, `spend`. Does not consume merchandise units. | Compatible with any merchandise clique; never with another `delivery` rule |
| `bxgy` | Independent `qualifier` and `reward` `Scope`s (each with product/SKU/collection inclusions & exclusions) | `buy_quantity` (`X >= 1`) qualifiers + `get_quantity` (`Y >= 1`) distinct rewards per repetition; `reward_type` = `percent` (`1..10000` bps) or `fixed` (whole-taka poisha per reward unit, capped at unit price); explicit bounded `max_repetitions`; optional `spend` on `Q ∪ R`. | Linear when `spend = 0` |
| `mix_match` | Single `Scope` | `bundle_quantity` (`M >= 2`) mixed eligible units per repetition; `reward_type` = `percent` (`1..10000` bps) or `fixed` (D6 aggregate cap: `min(combined_eligible_subtotal, k * value)`, with **no** individual per-bundle cap — must be accurately disclosed in Promotion Creator and storefront copy); explicit bounded `max_repetitions`; optional `spend`. | Linear when `reward_type = percent` and `spend = 0` |

### Compatibility contract (`Compatibility`)

- Stacking requires explicit **mutual symmetry** (`b ∈ compat[a] ⇔ a ∈ compat[b]`). Asymmetric declarations, self-compatibility, duplicates, and unknown campaign IDs are rejected (`422`).
- **Exact immutable rule-version and definition binding (R2)**: every `Compatibility` instance captures the exact `version` and canonical SHA-256 `RuleDefinition::fingerprint()` of every campaign at validation time. Both `Workload::analyze()` and `AdvancedEvaluator::evaluate()` call `Compatibility::assertMatchesRules($rules)` and fail closed (`compatibility_version_mismatch` / `compatibility_definition_mismatch`) if any campaign version or definition changes — preventing a compatibility graph validated against an earlier version from silently authorizing an incompatible update.
- **Delivery non-reuse**: two `delivery` campaigns cannot be declared compatible because the order delivery charge is a single reward target.
- **Merchandise unit non-reuse**: across all selected merchandise rules and repetitions, every physical basket unit `(sku_id, edition_id, ordinal)` is assigned to at most one role (`qualifier` for one rule, `reward` for one rule, or `unused`). No unit may qualify or be rewarded twice.
- **Exactness boundary for overlapping stacks**: two merchandise rules are considered statically disjoint only when `Scope::staticallyDisjointFrom()` proves disjointness across all six sound structural cases (disjoint products-only, skus-only, collections-only, or inclusions subset of peer exclusions). If two compatible merchandise rules may overlap on a line, neither may be `fixed`, `mix_match(fixed)`, or carry `spend > 0` — preventing NP-hard subset-sum/knapsack configurations from entering production rather than approximating them. Fixed-amount and minimum-spend merchandise offers remain fully stackable with `delivery` offers and with statically disjoint merchandise offers.
- **Schedule, coupon and D2 availability**: schedules use UTC timestamps converted from Asia/Dhaka via `RuleDefinition::dhakaToUtc()` (start inclusive, end exclusive); coupons are compared timing-safely as 64-hex HMAC digests; D2 campaign availability is accepted as a fail-closed `array<int, bool>` input (never mutated), and every selected stable campaign ID is returned once per order regardless of repetition count or rule version.

## 2. Exact solver architecture, D1 rounding and tie-breaking

### Optimization algorithm

1. **Line and rule canonicalization**: basket lines are validated against existing 100-row / 9,999-unit / `Funds::MAX` whole-taka limits and sorted by `(sku_id ASC, edition_id ASC)`; rules are sorted by `(priority DESC, campaign ASC)`.
2. **Fee-independent merchandise solving**: delivery rules depend only on pre-discount qualifying merchandise, so each merchandise candidate is solved once and reused across both scenarios of `Zone::Unknown`.
3. **Runtime connected-component decomposition**: each active compatible merchandise clique (size 2–3) is decomposed by actual basket-line overlap; isolated components reuse already-solved `SingleRuleSolver` results in `O(1)`.
4. **Standalone exact solver (`SingleRuleSolver`)**:
   - `percent` / `fixed`: exact `O(L)` covering all eligible units.
   - `mix_match`: uniquely optimal `k = K_top` in `O(L log L)`, with exact discrete-concave line-by-line binary search for lexicographic tie-breaking on capped `fixed` bundles.
   - `bxgy`: for `spend = 0`, exact discrete-concave bisection over `k ∈ [1..K_top]` in `O(log K * log N)` followed by a single `FlowSolver` reconstruction; for `spend > 0`, fast-path unconstrained optimality check with fallback exact scan and witness-anchored line-by-line lexicographic reconstruction.
5. **Overlapping multi-rule solver (`FlowSolver`)**:
   - Compressed bipartite line-to-role transportation network (`L <= 100` line nodes, `R <= 7` role nodes, capacities up to `9,999` units).
   - 2-stage Primal-Dual Min-Cost Max-Flow (Stage 1 satisfies mandatory lower bounds `T_req`; Stage 2 pushes remaining supply to flexible upper bounds `T_opt` with Stage-2 dual offset `M_opt[i]`, exact `O(E)` DAG initial potentials, inline binary-heap Dijkstra, Edmonds-Karp clamped Johnson potential updates, and Dinic level-graph tight-edge blocking flow — zero big-M, zero floats, 64-bit signed integer exactness up to `Funds::MAX`).
   - Exact repetition search across 1..3 overlapping repeatables exploits Total Unimodularity (discrete concavity in `k`) to bisect the largest repetition dimension.
   - Final winning repetition tuple runs exact complementary-slackness tight-BFS lexicographic refinement, guaranteeing the unique lexicographically smallest per-unit role assignment.

### Strict deterministic total order (D5 / L1)

For each delivery fee scenario, valid candidate combinations (where every selected rule contributes strictly positive benefit) are ranked by:

1. `total_payable` ASC (equivalently total effective whole-taka savings DESC).
2. `selected_campaign_count` ASC (when customer payable is identical, strictly prefers fewer campaigns to preserve single-offer simplicity and protect D2 campaign caps).
3. Canonical rule-key sequence `(-priority, campaign)` lexicographically ASC.
4. Exact pre-rounding rational merchandise benefit (`exact_discount_bps`) DESC (only breaks ties when payable, campaign count, and priority/campaign keys are identical — never overrides fewer campaigns or priority/rule-ID order).
5. Repetition count tuple `(k_0, k_1, ...)` lexicographically ASC.
6. Expanded per-unit role code vector (`2*j` qualifier, `2*j+1` reward, `2*p` unused across canonical units `(sku_id, edition_id, ordinal)`) lexicographically ASC.

### D1 / D5 exact rational arithmetic and two-stage deterministic allocation

- Exact merchandise benefits are tracked in integer `1/10,000` taka (`taka-bps`), bounded by `MAX_TAKA * 10,000 = 900,719,925,474,090,000 < PHP_INT_MAX / 10`.
- Aggregate merchandise discount rounds UP **once**: `ceil(sum(exact_benefit_bps) / 10000) * 100` poisha.
- **Approved D5 two-stage interpretation**:
  - Stage 1 (campaign distribution): Every exact-integer campaign (`rem = 0`, including all `fixed`, `mix_match(fixed)`, `bxgy(fixed)` and exact-integer percentage rules) keeps its exact whole-taka benefit untouched (`floor = ceil`). Fractional campaigns (`rem > 0`) start at `floor(E_j)` and receive the remaining `L = D_tot - sum(floor(E_j))` whole taka ranked by largest exact remainder (`exact_benefit_bps % 10000`) DESC, breaking equal-remainder ties **exclusively by stable unit identity `(sku_id ASC, edition_id ASC, ordinal ASC)` of the earliest unit whose whole-taka discount strictly increases when moving from `floor(E_j)` to `ceil(E_j)`** — never by campaign priority or campaign ID. This preserves every campaign's exact `[floor(E_j), ceil(E_j)]` bounds.
  - Stage 2 (within-campaign unit distribution): Within each campaign, whole-taka shares distribute proportionally across rewarded units via exact 94-bit-safe `ExactMath::mulDivMod` largest remainder with `(sku_id ASC, edition_id ASC, ordinal ASC)` tie-breaking (byte-identical to P4D `NetPrice::allocate()` for single simple rules; exact per-unit `min(price, value)` for `bxgy(fixed)`).
  - **Clarification**: Individual units are **not** promised independent `[floor, ceil]` bounds relative to their standalone unrounded percentages (e.g. `[1, 1, 1, 1, 97] @ 10%` allocates `[0, 0, 0, 0, 11]` matching P4D parity while preserving the campaign's `[10, 11]` bounds).
- Every line's units are encoded as compact contiguous 1-based ordinal segments (`role`, `campaign`, `version`, `unit_net`, `unit_discount`). `AdvancedPrice::verify()` mechanically enforces every conservation, contiguity, nonnegativity, D1 rounding, and D2 uniqueness invariant on every result.

## 3. Publication workload limits and pinned PHP 8.4.28 benchmarks (R2 corrected)

`Workload::assertValid($rules, $compatibility)` is designed for P4E2 to invoke inside `Offers::change()` before publishing, resuming, or altering compatibility of any campaign. `AdvancedEvaluator::evaluateWithMetrics()` instruments actual runtime execution and mechanically verifies `actualFlowSolves <= report.estimatedFlowSolves <= MAX_FLOW_SOLVES` and `actualSpendScans <= report.standaloneSpendScans <= MAX_STANDALONE_SPEND_BXGY_SCANS`.

| Limit | Constant | Value | Justification |
|---|---|---|---|
| Basket rows | `Workload::MAX_BASKET_ROWS` | `100` | Preserves existing `Quote::MAX_ROWS` unchanged |
| Basket units | `Workload::MAX_BASKET_UNITS` | `9,999` | Preserves existing `Quote::MAX_UNITS` unchanged |
| Published campaigns | `Workload::MAX_PUBLISHED_CAMPAIGNS` | `32` | Preserves existing `Offers::LIMIT` unchanged |
| Stacked merchandise rules | `Workload::MAX_STACK_MERCHANDISE_RULES` | `3` | Up to 3 merchandise + 1 delivery = 4 stacked offers; keeps flow role graph `<= 7` nodes |
| Compatible combinations | `Workload::MAX_COMPATIBLE_COMBINATIONS` | `64` | Bounds clique enumeration with fail-fast cutoff (rejects `K_32` in `< 0.25 ms`) |
| Total flow solves (standalone + search + final lex) | `Workload::MAX_FLOW_SOLVES` | `128` | Honestly counts 1 flow solve per standalone `bxgy`, plus deduplicated overlapping clique search solves **and** final lexicographic reconstruction (`1` direct lex solve for 0-repeatable overlapping percent components; `search + 1` for repeatable components), reused across both delivery fee scenarios and cached across overlapping components |
| Cumulative standalone spend-BxGy scans | `Workload::MAX_STANDALONE_SPEND_BXGY_SCANS` | `256` | Bounds cumulative `min(max_repetitions, floor(9999 / (buy+get)))` across active `bxgy` rules with `spend > 0` so adversarial minimum-spend scans stay bounded (`~157 ms` median at exact `256` boundary; rejects `K=4,999` in `< 0.01 ms`), while `spend = 0` BxGy, `mix_match`, and simple rules retain up to `K = 4,999` |

### Reproducible benchmark results

Executed on pinned container `inverno-p1-check` (`PHP 8.4.28`, `Linux x86_64`) via:

```sh
docker compose run --rm --no-deps check php tests/advanced-pricing-benchmark.php
```

Peak memory across the entire benchmark run: **6.65 MB real / 8.00 MB allocated**.

| ID | Workload (2 delivery fee scenarios `[8000, 12000]`) | Flow budget | Actual flows | Combos | Median | p95 | Max | Segments | JSON bytes |
|---|---|---:|---:|---:|---:|---:|---:|---:|---:|
| B1 | Representative storefront (5 rows, 12 units, 8 campaigns) | 2 | 2 | 18 | 0.402 ms | 0.602 ms | 0.898 ms | 7 | 4,247 |
| B2 | Max basket (100 rows, 9,999 units, 32 campaigns, K=4,999) | 8 | 8 | 5 | 33.841 ms | 40.423 ms | 40.423 ms | 101 | 46,084 |
| B3 | Single overlapping BxGy (100 rows, 9,999 units, K=4,999, spend=0) | 1 | 1 | 0 | 10.211 ms | 11.669 ms | 12.493 ms | 101 | 44,478 |
| B4 | Adversarial binding spend BxGy at K=256 boundary (256/256 scans, 100×9,999) | 1 | 1 | 0 | 157.442 ms | 400.152 ms | 400.152 ms | 104 | 44,485 |
| B5 | 3-merch + 1-del overlapping (`BxGy K=4,999 + 2xPct + Del`, 100×9,999) | 86 | 73 | 11 | 674.863 ms | 879.558 ms | 879.558 ms | 101 | 45,467 |
| B6 | Boundary: 2 overlapping BxGy (`K1=6, K2=500`, 100×9,999) | 117 | 105 | 1 | 202.360 ms | 232.421 ms | 232.421 ms | 106 | 45,729 |
| B7 | Boundary: 3 overlapping repeatables (`K=2,3,16`, 100×9,999) | 111 | 100 | 4 | 114.230 ms | 121.169 ms | 121.169 ms | 106 | 46,146 |
| B8 | Equal-price degeneracy tie-break stress (100×9,999, 3-merch+del) | 86 | 74 | 11 | 53.494 ms | 55.597 ms | 55.597 ms | 101 | 45,467 |
| B9 | Boundary: 32 campaigns, 64 compatible combos (100×9,999) | 13 | 13 | 64 | 10.345 ms | 10.719 ms | 10.719 ms | 101 | 46,130 |
| B10 | Adversarial `K_32` workload guard fail-fast rejection | rejected | 0 | rejected | 0.091 ms | 0.188 ms | 0.230 ms | 0 | 0 |
| B11 | Adversarial spend-BxGy `K=4,999` workload guard fail-fast rejection | rejected | 0 | rejected | 0.004 ms | 0.006 ms | 0.006 ms | 0 | 0 |

Note: these are lab benchmarks on the pinned Docker runtime, not target Bangladesh shared-host production latency claims (target-host qualification remains a P5 gate).

## 4. Versioned P4E2 integration contract (`bdt-net-v3`)

P4E2 integrates `App\Pricing\Advanced\*` without rewriting `bdt-whole-v1` or `bdt-net-v2` history:

1. **Canonical JSON payload (`AdvancedPrice::encode()`)**:
   - Top-level: `version` (`"bdt-net-v3"`), `currency` (`"BDT"`), `coupon` (HMAC digest or `null`), `gross`, `applicable` (sorted `{campaign, version}` list), `scenarios` (1 or 2 sorted fee scenarios).
   - Each scenario: `gross_fee`, `delivery`, `fee`, `discount`, `exact_discount_bps`, `net`, `total`, `campaigns` (sorted unique selected campaign IDs), `selected` (ordered merchandise rules then optional delivery rule with `campaign`, `version`, `type`, `scope`, `priority`, `coupon`, `repetitions`, `qualifier_units`, `reward_units`, `exact_benefit_bps`, `discount`), and `lines` (each with `sku`, `edition`, `qty`, `unit_price`, `gross`, `discount`, `net`, and contiguous 1-based `segments[]`).
2. **Schema & seal evolution (additive P4E2 migration)**:
   - Keep `order_revisions` historical `bdt-whole-v1` and `bdt-net-v2` rows, triggers, and `Agreement::replay()` untouched.
   - Extend `revision_amounts` CHECK constraint to permit `pricing_version = 'bdt-net-v3'`, extend `order_seals` trigger to validate `bdt-net-v3` scenarios/segments/selected campaigns against `offer_versions` and `order_lines`, and bind `financial_events.allocation` (`SHA2(r.pricing, 256)`).
   - Persist immutable compatibility pairs alongside `offer_versions` and enforce `Compatibility::fromAdjacency()` + `Workload::assertValid()` inside `Offers::change()` before publish/resume.
3. **D2 multi-campaign capacity accounting**:
   - Extend `Offers::used()` to count each confirmed/packed/dispatched order's current sealed revision once per campaign in `$.scenarios[0].campaigns[*]` for `bdt-net-v3` (while preserving `$.scenarios[0].campaign` for `bdt-net-v2`).
   - Under `Offers::lock()` / exclusive owner lock, build the fail-closed `array<int, bool> $availability` map (marking held campaigns `true` on edits) and pass it to `AdvancedEvaluator::evaluate()`.
   - Confirm/edit validates every newly consumed campaign in `$price->selectedCampaigns(0)` atomically with stock reservations; pre-dispatch cancellation releases all selected campaigns in the same status update; post-dispatch events never restore capacity.
4. **Immutable replay, quotes and D3 manual override**:
   - `Quote::locked()` binds `$price->seal()` and `$price->totals()` into the signed quote fingerprint; exact committed retries return stored results first.
   - Replay feeds immutable `applicable` rule versions + sealed compatibility snapshot to `AdvancedEvaluator::evaluate()` with `start = null, end = null, $availability = null` and verifies byte-identical `encode()` and `AdvancedPrice::verify()`.
   - D3 manual Instagram override in P4E2 defaults to `AdvancedEvaluator::evaluate()`, allowing explicit alternative valid offer selection or discretionary merchandise discount with displayed before/after, customer agreement, actor, timestamp, reason, and canonical `bdt-net-v3` allocations — never bypassing capacity, stock, compatibility, or nonnegativity.
5. **Downstream `Delivery` and `CaseBook` partial acceptance / return slicing**:
   - For `bdt-net-v3` shipped revisions, `Delivery::outcome()` calls `AdvancedPrice::sliceLine($line, 0, $accepted)` (keeping `NetPrice::slice()` for `bdt-net-v2` and `intdiv` for `bdt-whole-v1`).
   - `CaseBook::request()` calls `AdvancedPrice::sliceRanges($line, $claim['ranges'])` to recover exact original agreed net credits for non-contiguous returned ordinal ranges without averaging or current-catalogue substitution, and calls `AdvancedPrice::unitDetails($line, $offset, $length)` to expose exact campaign/version/role attribution for S06 owner promotional-return treatment approval.

## 5. Verification commands and remaining gates

```sh
# P4E1 unit, explicit, P4D parity and 1,500-scenario independent brute-force oracle suite (seed 20261215)
docker compose run --rm --no-deps check vendor/bin/phpunit --no-configuration --fail-on-warning --fail-on-risky --fail-on-skipped --testdox tests/AdvancedFoundationTest.php tests/AdvancedEvaluatorTest.php

# Reproducible pinned PHP 8.4.28 performance benchmarks
docker compose run --rm --no-deps check php tests/advanced-pricing-benchmark.php
```

**Genuine P4E2 and later dependencies**: additive migration & `bdt-net-v3` SQL seal, multi-campaign D2 `Offers::used()` / confirmation / amendment integration, D3 manual Instagram override UI and audit history, Studio Promotion Creator advanced UI (template-first, advanced collapsed), Edition II bag/checkout multi-offer presentation, both open P4 exit gaps (subsequent eligible returns of accepted replacements; safe resolved-case receipt/refund corrections beyond bounded reviewed gross), and all P5/P6 device, hosting, legal, inventory, and launch gates. Stop after P4E1 for independent ChatGPT review.
