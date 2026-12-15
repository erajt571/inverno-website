# P4E2B1 — Canonical Instagram Promotional Override & Transactional Integration Review

## 1. Authorization, Scope, and Dependency
- **Consumed context baseline**: `context/live` commit `74c1aa87744c1063867fbb69666e65b4cd04aa47` (explicit P4E2B1 authorization and approved D3 commercial clarifications; Checkpoint 1 progress published at `1c3e288a6e1195fee14df4da9b7b6db74073ea5f`).
- **Branch / PR / Verified dependency**: `codex/p4-business-operations`, Draft PR `#10` (base `main` `9cac7cdb529b033b77dfae83b3826c97b6d901c9`), extending accepted P4E2A-R commit `b2c726b070691efd9fdbdd17ff6d491333434933`.
- **Checkpoints**:
  - **Checkpoint 1** (`3b26bc50b703ad5e91b971e4658d9913d2b7df9e`): Pure canonical foundation (`OverrideRequest`, `OverridePrice` `bdt-net-v4`, `AdvancedEvaluator::evaluateOverride()` / `eligibleOptions()` / `materializeDiscretionaryLines()`, `PricingException::conflict()`, `PromotionalOverrideFoundationTest`).
  - **Checkpoint 2** (final): Additive migration `020`, transactional integration (`Offers`, `Agreement`, `Quote`, `PendingOrders`, `Amendment`, `Lifecycle`, `StudioRead`, `CommerceController`), downstream D4 financial integration (`Obligations`, `RetainedPricing`, `Delivery`), `FinanceUpgradeTest`, `PromotionalOverrideIntegrationTest`, and this review document.
- **Explicit exclusions preserved**:
  - P4E2B2 presentation UI, Promotion Creator UI, and storefront redesign are NOT implemented.
  - P4F, P4G, production-host qualification/deployment, PR merge, real data/campaigns, and spend remain untouched.
  - Guarded activation: `config('commerce.advanced_promotions')` remains `false` by default (`Offers::overrideEnabled() === Offers::advancedEnabled()`), keeping override functionality inaccessible outside guarded synthetic verification until P4E2B2 approval.
  - Both mandatory P4 exit requirements remain open: (1) subsequent returns of accepted replacement merchandise; (2) expanded resolved-case receipt/refund corrections beyond bounded reviewed gross.

## 2. Canonical Pricing Representation (`bdt-net-v4`) & Replay Contract
- **Automatic parity**: Website orders and default Instagram orders (without `override`) continue emitting byte-identical `bdt-whole-v1`, `bdt-net-v2`, or `bdt-net-v3` records; existing historical replay and D4 records are untouched.
- **Additive versioned override document (`bdt-net-v4`, `OverridePrice`)**:
  - Top-level keys: `version` (`'bdt-net-v4'`), `currency` (`'BDT'`), `coupon`, `gross`, `applicable` (authoritative full published candidate set — never suppressed), `compatibility` (`version` + induced `pairs`), `selection_mode` (`'alternative'` | `'discretionary'`), `override`, `automatic` (`scenarios`), `scenarios` (effective agreed scenarios).
  - `override` keys: `mode`, `campaigns` (`[]` for discretionary; 1–4 sorted IDs for alternative), `discretionary_discount` (`null` for alternative; `0 <= d <= gross` whole-taka poisha for discretionary), `reason_code` (allowlisted: `customer_request`, `loyalty_goodwill`, `price_match`, `bundle_adjustment`, `service_recovery`, `other`), `reason_detail` (bounded <= 240 chars, control-char rejected, >= 3 trimmed chars required for `other`), `attestation` (`customer_agreed`, `higher_payable_agreed`, `delivery_benefit_loss_agreed`, `kind: 'owner_attested_customer_agreement'`, `actor: 'owner:1'`, `epoch`, server UTC microsecond `recorded_at`), and per-scenario `comparison` (`payable_delta`, `higher_payable`, `removes_delivery_benefit`, `delivery_benefit_lost`).
  - Effective agreed scenarios live at `$.scenarios` so D2 redemption counting (`Offers::used()`) uses `BINARY r.pricing_version IN ('bdt-net-v3', 'bdt-net-v4')`: genuine alternative campaigns count 1 slot per confirmed/packed/dispatched order; discretionary overrides (`campaigns: []`) consume zero capacity.
- **Deterministic discretionary allocation (`AdvancedEvaluator::materializeDiscretionaryLines`)**:
  - Exact 94-bit integer largest-remainder proportional allocation (`ExactMath::mulDivMod`) across all units in canonical `(sku_id ASC, edition_id ASC, ordinal ASC)` order; zero float arithmetic, never negative unit/order net, zero fictional campaign identities (`role: 'discretionary'` / `'unused'`, `campaign: null`, `version: null`).
  - Replaces the entire automatic promotional set (never stacks onto automatic offers or delivery benefits); removes any automatic delivery benefit with mandatory explicit disclosure.
- **SQL + PHP Defense-in-Depth (`2026_12_15_000020_promotional_overrides.php` + `Agreement::replayOverride()`)**:
  - Additive migration `020` upgrades `order_revisions.revision_amounts` (`TOTALS_V3 -> TOTALS_V4`), `order_seals.net_seal` (`SEAL_V3 -> SEAL_V4`), and `financial_events.net_terms` (`FINANCE_V3 -> FINANCE_V4`, `allocation.version = 4` sealed to `SHA2(r.pricing, 256)`). `bdt-net-v2` and `bdt-net-v3` SQL/PHP enforcement is preserved byte-identically without weakening M1.
  - `SEAL_V4` enforces in MariaDB: `orders.source = 'instagram'`, valid `selection_mode`/`reason_code`/`reason_detail`, live uncommitted `operations` (`order.pending` / `order.change`) + live `users.epoch` match, exact `DATE_FORMAT(rev_agreed_at, '%Y-%m-%d %H:%i:%s.%f')` match against `attestation.recorded_at`, M1 compatibility snapshot anchoring (`compatibility.version = null` allowed on `bdt-net-v4` ONLY when `pairs = []`, no `bxgy`/`mix_match` in `applicable`, and on `NEW.revision = 1` zero rows exist in `offer_compatibilities`), exact `automatic` vs `scenarios` vs `comparison` arithmetic, mandatory `higher_payable_agreed` / `delivery_benefit_loss_agreed` matching, and `DECIMAL(38,0)` exact integer `DIV` proportional floor/ceil bounds on discretionary segments.
  - `Agreement::replayOverride()` reconstructs the exact agreed override from immutable facts only (`offer_versions` with `start=null, end=null`, verified `offer_compatibilities`, signed `editions`, stored `OverrideRequest`, attested `actor`/`epoch`/`recorded_at`) and asserts byte-for-byte equality with `order_revisions.pricing`.

## 3. Transactional Workflow & Amendment Contract
- **Instagram-only & guarded**: Website-origin orders (both checkout and Studio amendments) reject `override` with `403`. Disabled `commerce.advanced_promotions` rejects all `override` inputs with `403`.
- **Authoritative fingerprints**:
  - Creation (`Quote::locked`): HMAC binds `['override_quote', actor, ownerEpoch, zone, lines, terms, price->proposalSeal()]`.
  - Amendments (`Amendment::propose`): HMAC binds `[reference, version, revision, finance, lines, terms, ['override_edit', actor, ownerEpoch, price->proposalSeal()], contact]`.
  - Staleness (price, stock, campaign, compatibility, order version/revision, finance version, owner epoch, or parameter tampering) fails closed with `409` (`Requote` / `Stale order` / `Stale payment`).
  - Commit enforces `OverrideRequest::assertCommitConsent()` (`customer_agreed`, `higher_payable_agreed`, `delivery_benefit_loss_agreed` -> `422` if omitted) and stamps server `UTC_TIMESTAMP(6)` simultaneously into `order_revisions.agreed_at` and `attestation.recorded_at`.
- **Pending vs Confirmed**:
  - Pending creation holds zero stock, guarantees no redemption slot, and consumes zero D2 capacity.
  - Direct confirmation and predispatch confirmation/amendments serialize under `users id=1 FOR UPDATE` + `Selection::lock()` + `orders FOR UPDATE`, atomically validating stock and D2 campaign capacity (`Offers::availableAll()`), and preserving exact 32-byte key committed retries before recomputation.
- **Amendment truth table for existing `bdt-net-v4` revisions**:
  - Explicit `override: {mode: 'automatic'}` clears the override and returns to live automatic pricing (`basis.mode = 'live_reprice'`).
  - Explicit `override` (`alternative` / `discretionary`) evaluates live active offers and requires fresh fingerprint + commit consent.
  - Without explicit `override`:
    - Unchanged items & fee subset (contact updates, resolving `Zone::Unknown -> Inside/Outside`) preserve the exact sealed override (`basis.mode = 'preserved_override'`) even after campaign expiry/pause (D2 snapshot entitlement).
    - For `alternative` overrides, adding unrelated SKUs on an unchanged fee preserves untouched selected alternative campaigns on original items and prices added SKUs at gross (`basis.mode = 'preserved_override_winners'`, `explicit_reprice_available = true`, `unpriced_added_skus`).
    - For `discretionary` overrides, ANY basket change or delivery zone change outside the sealed fee set fails closed (`409`) — never silently propagating a discretionary discount onto newly added items.
    - Coupon changes, touched alternative campaigns, or fee changes outside the sealed fee set fail closed (`409`) requiring explicit new `override` or `reprice: true`.
- **Unknown-zone handling**: Validly binds and compares both Inside/Outside scenarios on `Zone::Unknown`; delivery-offer alternatives require zone resolution (`422`) when any scenario fee yields zero benefit.

## 4. Downstream Financial Integration (D4 & Accounting Isolation)
- **`RetainedPricing::fromRevision()`**:
  - For `bdt-net-v4` `alternative`, evaluates D4 retained-basket strictly using the **actual selected sealed merchandise campaign(s)** in `scenarios[0].selected` — never the discarded automatic winners in `automatic.scenarios`.
  - For `bdt-net-v4` `discretionary`, returns `null` so partial acceptance and partial/full returns use exact original allocated net amounts (`original_net`) without fictional campaign recalculation; attempting `treatment: 'retained_basket'` fails closed (`422`).
- **`Delivery::__construct()`**: Populates `$this->units` and `$this->advancedPricing = true` for `bdt-net-v4` whenever `campaigns !== [] || discount > 0`, ensuring discretionary partial acceptance and `CaseBook` partial/full returns consume disjoint ordinal unit slices and conserve cumulative merchandise liability to exact `0`.
- **Accounting separation**: Delivery adjustments, replacement shipments, fractional actual receipts/refunds (`exact_agreed`), and REDX settlement fees remain completely isolated from customer merchandise debt and from each other.

## 5. P4E2B2 Studio Presentation & Customer-Safe Contracts
- **Owner-only Studio contracts** (exposed when `Offers::overrideEnabled()` is active, or on sealed `bdt-net-v4` reads; zero unsafe JS integers such as `exact_*_bps` and zero private coupon secrets):
  - `POST /desk/quote`: returns `lines`, `terms`, `fingerprint`, `price`, plus `selection_mode`, `override` (`OverridePrice::studioSummary()`: `comparison` with structured `automatic` & `proposed` subtotals/discounts/delivery/fees/totals/selected/lines, `any_higher_payable`, `any_removes_delivery_benefit`, `requires_*_acknowledgment`, `reason_code`, `reason_detail`, `attestation`, `attestation_notice`), and `override_options` (`reason_codes`, `max_discretionary_discount`, `attestation_notice`, `eligible_alternatives`).
  - `POST /desk/pending` / `POST /desk/direct`: `409 Requote` returns `['reason' => 'Review changed terms', 'quote' => <fresh Studio quote payload>]`.
  - `POST /desk/preview` (`edit`): returns current `override` (if sealed `bdt-net-v4`) plus `proposal.selection_mode`, `proposal.override`, `proposal.override_options`, and `proposal.pricing_basis` (L2 preserved-winner vs explicit repricing explanation).
  - `POST /desk/read` (`screen: 'order'`): exposes `order.override`.
- **Customer-safe read projections** (`GuestAccess::receipt()`, `GuestAccess::status()`, HTTP `GET /order/status`): route through `OverridePrice::customerScenarios()` -> `AdvancedPrice::customerScenarios()`, returning agreed totals/discounts/fees only with zero leakage of private override reasons, attestation metadata, automatic comparisons, applicable/compatibility graphs, internal segments, private coupons, or unsafe integer bps values.

## 6. Verification Evidence (Pinned Local Pipeline)
Executed cleanly from a fresh Docker stack (`docker compose down -v; docker compose run --rm check`) on pinned **PHP `8.4.28`**, **MariaDB `11.4.14`**, **Node `v24.24.0`**, **npm `11.21.3`**, **Composer `2.11.3`**:
- `composer validate --strict`, `composer check-platform-reqs`, `composer audit --locked`: **PASS** (`0` advisories).
- `npm ci --ignore-scripts`, `npm audit --audit-level=moderate`: **PASS** (`0` vulnerabilities).
- `vendor/bin/pint --test`: **PASS** (`165` files).
- `vendor/bin/phpstan analyse --no-progress --memory-limit=512M`: **PASS** (`[OK] No errors`).
- Intentional failing PHPUnit assertion negative control: **PASS** (`exit 1`, `Failures: 1`).
- `vue-tsc --noEmit` & `vite build`: **PASS** (`639` modules).
- Migrations `001`–`020` up -> full rollback `020`–`001` -> up `001`–`020`: **PASS**.
- PHPUnit (`--fail-on-warning --fail-on-risky --fail-on-skipped --fail-on-empty-test-suite`):
  - `empty-order-history`: **1 test, 9 assertions** — PASS.
  - `studio-upgrade`: **1 test, 14 assertions** — PASS.
  - `finance-upgrade`: **1 test, 48 assertions** — PASS (populated `v1`+`v2`+`v3` upgrade `019 -> 020`, `020` partial trigger refusal, `bdt-net-v4` creation & downgrade refusal).
  - Main suite (including `PromotionalOverrideFoundationTest` and `PromotionalOverrideIntegrationTest` covering all 20 mandatory scenarios, real two-connection last-slot & last-stock races, mid-transaction `outbox` trigger rollback, committed retries, 10+ MariaDB `SEAL_V4` & PHP replay tampering negative controls, D4 selected-vs-discarded campaigns, discretionary returns, fractional money/REDX isolation, Studio HTTP routes, and customer-safe read leakage guards): **221 tests, 29,198 assertions** — PASS.
  - **Combined total**: **224 tests, 29,269 assertions** (`0` failures, `0` errors, `0` warnings, `0` risky, `0` skipped).
