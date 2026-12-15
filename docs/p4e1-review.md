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
| `mix_match` | Single `Scope` | `bundle_quantity` (`M >= 2`) mixed eligible units per repetition; `reward_type` = `percent` (`1..10000` bps) or `fixed` (`min(bundle_subtotal, k * value)`); explicit bounded `max_repetitions`; optional `spend`. | Linear when `reward_type = percent` and `spend = 0` |

### Compatibility contract (`Compatibility`)

- Stacking requires explicit **mutual symmetry** (`b ∈ compat[a] ⇔ a ∈ compat[b]`). Asymmetric declarations, self-compatibility, duplicates, and unknown campaign IDs are rejected (`422`).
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

### Strict deterministic total order

For each delivery fee scenario, valid candidate combinations (where every selected rule contributes strictly positive benefit) are ranked by:

1. `total_payable` ASC (equivalently total effective whole-taka savings DESC).
2. `selected_campaign_count` ASC (preserves single-offer preference and protects D2 campaign caps when an extra rule adds zero post-rounding savings).
3. Canonical rule-key sequence `(-priority, campaign)` lexicographically ASC.
4. Exact pre-rounding rational merchandise benefit (`exact_discount_bps`) DESC.
5. Repetition count tuple `(k_0, k_1, ...)` lexicographically ASC.
6. Expanded per-unit role code vector (`2*j` qualifier, `2*j+1` reward, `2*p` unused across canonical units `(sku_id, edition_id, ordinal)`) lexicographically ASC.

### D1 exact rational arithmetic and two-stage allocation

- Exact merchandise benefits are tracked in integer `1/10,000` taka (`taka-bps`), bounded by `MAX_TAKA * 10,000 = 900,719,925,474,090,000 < PHP_INT_MAX / 10`.
- Aggregate merchandise discount rounds UP **once**: `ceil(sum(exact_benefit_bps) / 10000) * 100` poisha.
- **Stage 1** distributes the aggregate whole-taka merchandise discount across selected merchandise rules using largest fractional remainder (`exact_benefit_bps % 10000`), breaking ties by `(priority DESC, campaign ASC)`. Exact-integer rules (`rem = 0`) keep their exact benefit untouched.
- **Stage 2** distributes each rule's whole-taka share across its rewarded units proportionally to unit price via exact 94-bit-safe `ExactMath::mulDivMod` largest remainder with `(sku_id ASC, edition_id ASC, ordinal ASC)` tie-breaking (matching P4D `NetPrice::allocate()` identically for single simple rules; exact per-unit `min(price, value)` for `bxgy(fixed)`).
- Every line's units are encoded as compact contiguous 1-based ordinal segments (`role`, `campaign`, `version`, `unit_net`, `unit_discount`). `AdvancedPrice::verify()` mechanically enforces every conservation, contiguity, nonnegativity, D1 rounding, and D2 uniqueness invariant on every result.

## 3. Publication workload limits and pinned PHP 8.4.28 benchmarks

`Workload::assertValid($rules, $compatibility)` is designed for P4E2 to invoke inside `Offers::change()` before publishing or resuming any campaign.

| Limit | Constant | Value | Justification |
|---|---|---|---|
| Basket rows | `Workload::MAX_BASKET_ROWS` | `100` | Preserves existing `Quote::MAX_ROWS` unchanged |
| Basket units | `Workload::MAX_BASKET_UNITS` | `9,999` | Preserves existing `Quote::MAX_UNITS` unchanged |
| Published campaigns | `Workload::MAX_PUBLISHED_CAMPAIGNS` | `32` | Preserves existing `Offers::LIMIT` unchanged |
| Stacked merchandise rules | `Workload::MAX_STACK_MERCHANDISE_RULES` | `3` | Up to 3 merchandise + 1 delivery = 4 stacked offers; keeps flow role graph `<= 7` nodes |
| Compatible combinations | `Workload::MAX_COMPATIBLE_COMBINATIONS` | `64` | Bounds clique enumeration with fail-fast cutoff (rejects `K_32` in `< 0.2 ms`) |
| Overlapping flow solves | `Workload::MAX_FLOW_SOLVES` | `128` | Deduplicated across delivery variants; keeps 100-row / 9,999-unit worst-case evaluations below A07 checkout targets (standalone & disjoint rules cost `0` solves and support up to `K = 4,999`) |

### Reproducible benchmark results

Executed on pinned container `inverno-p1-check` (`PHP 8.4.28`, `Linux x86_64`) via:

```sh
docker compose run --rm --no-deps check php tests/advanced-pricing-benchmark.php
```

Peak memory across the entire benchmark run: **6.47 MB real / 8.00 MB allocated**.

| ID | Workload (2 delivery fee scenarios `[8000, 12000]`) | Flow budget | Combos | Median | p95 | Max | Segments | JSON bytes |
|---|---|---:|---:|---:|---:|---:|---:|---:|
| B1 | Representative storefront (5 rows, 12 units, 8 campaigns) | 0 | 18 | 0.349 ms | 0.870 ms | 1.082 ms | 7 | 4,247 |
| B2 | Max basket (100 rows, 9,999 units, 32 campaigns, K=4,999) | 0 | 5 | 33.369 ms | 55.891 ms | 55.891 ms | 101 | 46,084 |
| B3 | Single overlapping BxGy (100 rows, 9,999 units, K=4,999, spend=0) | 0 | 0 | 10.156 ms | 14.155 ms | 16.984 ms | 101 | 44,478 |
| B4 | Single overlapping BxGy (100 rows, 9,999 units, K=4,999, spend>0) | 0 | 0 | 10.332 ms | 11.128 ms | 11.128 ms | 101 | 44,478 |
| B5 | 3-merch + 1-del overlapping (`BxGy K=4,999 + 2xPct + Del`, 100×9,999) | 82 | 11 | 707.503 ms | 913.163 ms | 913.163 ms | 101 | 45,467 |
| B6 | Boundary: 2 overlapping BxGy (`K1=6, K2=500`, 100×9,999) | 114 | 1 | 212.814 ms | 239.158 ms | 239.158 ms | 106 | 45,729 |
| B7 | Boundary: 3 overlapping repeatables (`K=2,3,25`, 100×9,999) | 127 | 4 | 142.123 ms | 169.360 ms | 169.360 ms | 106 | 46,146 |
| B8 | Equal-price degeneracy tie-break stress (100×9,999, 3-merch+del) | 82 | 11 | 52.056 ms | 156.529 ms | 156.529 ms | 101 | 45,467 |
| B9 | Boundary: 32 campaigns, 64 compatible combos (100×9,999) | 1 | 64 | 9.664 ms | 11.425 ms | 11.425 ms | 101 | 46,130 |
| B10 | Adversarial `K_32` workload guard fail-fast rejection | rejected | rejected | 0.034 ms | 0.147 ms | 0.154 ms | 0 | 0 |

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
