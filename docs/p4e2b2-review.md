# P4E2B2 — Promotional Integrity Corrections, Studio Integration & Edition II Commerce Presentation Review

## 1. Authorization, Context Provenance, and Checkpoints
- **Explicit authorization & initial consumed context**: `origin/context/live` commit `0aa2ecc5833e094bc91d621ff6a0f6b6d937484c` (authorizing Antigravity Gemini 4 Neon Extra High as exclusive writer for P4E2B2 across three verified checkpoints).
- **Latest synchronized `context/live` revision prior to final commit**: `65f8d171c8411b42919dbf5d88cba8438d40d73f` (Checkpoint 1 synced at `1b69c599d6c7bf2e382a0d42b370598e2ed92d77`; Checkpoint 2 synced at `65f8d171c8411b42919dbf5d88cba8438d40d73f`). All six normative context documents remained unchanged throughout P4E2B2:
  - `docs/context/protocol.md`: `d3b8b9249baca4f45ea0c0a0ae2968b3ed6efc57`
  - `docs/context/planning.md`: `506c0612bf848f77885e61efc547e86a290c9ecc`
  - `docs/context/build-baseline.md`: `e934e815e8b5e2c375f1de3d63c57de8159ee419`
  - `docs/context/studio-specification.md`: `f400979ad796b54c13e8ec0f8e1c8287a94880ae`
  - `docs/context/technical-architecture.md`: `bc8774c5666a9941868aa41fe2aff02681874557`
  - `docs/context/integrated-preproduction-audit.md`: `4bbd80c440ee56e067ceb629852cd9e9e5b86050`
  - `docs/context/development.md` (pre-Checkpoint 3): `9370b8c4a96fd4f4f3ab3bc6d025fe0d6d0af82a`
- **Branch / PR / Verified dependency**:
  - Implementation branch: `codex/p4-business-operations` (Draft PR `#10`, base `main` `9cac7cdb529b033b77dfae83b3826c97b6d901c9`).
  - Conditionally accepted P4E2B1 dependency SHA: `cee9634f80319f2ec93d01a390d979ebc00fc8ba`.
- **Three verified P4E2B2 checkpoints**:
  - **Checkpoint 1** (`5357c5006f90f014025aaf6abe1849b6f3ab58a9`, remotely verified & synced): R1 truthful preserved-override comparison & provenance (`bdt-net-v5`, migration `021`) and R2 single-campaign manual alternative selection, preserving pre-R2 historical replay.
  - **Checkpoint 2** (`9bdc6a8b3fad2e696809a595794dcad9ca968fc9`, remotely verified & synced): Inverno Studio template-first advanced promotion authoring, compatibility management, Instagram D3/R1/R2/L2 order creation & amendments, D4 partial delivery & returns presentation, and synthetic mobile browser journeys.
  - **Checkpoint 3** (final commit on `codex/p4-business-operations`; exact pushed SHA, exact-head hosted Foundation CI run/job IDs, and final `context/live` sync recorded in `docs/context/development.md`): Edition II customer-facing promotion presentation, responsive synthetic customer QA (`320` / `390` / `430` / `1440` px + reduced motion + keyboard + AG-01/02/03), full pinned `dev/check.sh`, and this review document.

## 2. Checkpoint 1 — R1 & R2 Canonical Corrections
### R1 — Truthful Preserved-Override Comparison & Provenance (`bdt-net-v5`)
- **Defect resolved**: Previously, `Agreement::amendOverride()` on the `preserved_override_winners` path passed only the untouched winning campaign subset into `AdvancedEvaluator::evaluateOverride()`, causing `automatic.scenarios` to be regenerated from the restricted winner alone rather than preserving truthful provenance of the original full automatic baseline.
- **Canonical versioned representation (`PreservedOverridePrice`, `bdt-net-v5`)**:
  - Preserves immutable historical `bdt-net-v4` records untouched (never rewriting prior sealed rows).
  - Explicitly separates:
    1. **`provenance`** — immutable origin evidence (`origin_revision`, `origin_pricing_version`, `origin_pricing_hash`, `origin_mode`, `origin_attestation`, `preserved_campaigns`, `unpriced_added_skus`, `carried_from_revision`, `carried_from_pricing_version`, `carried_from_pricing_hash`, `amendment_kind: 'preserved_override_winners'`).
    2. **`historical_automatic`** — the full original sealed automatic comparison carried forward faithfully alongside added gross items (`gross_added`, full original automatic scenarios + added gross, and true delta versus preserved payable — e.g. Product A BDT 1,200 with original C1 20% vs selected C2 10% + unrelated Product B BDT 600 + delivery BDT 80 shows preserved payable **BDT 1,760** vs historical full-offer comparison **BDT 1,640**, delta **+BDT 120**, never fabricating a BDT 1,760 automatic baseline).
    3. **`scenarios`** — proposed preserved amendment terms (existing unit allocations untouched, unrelated new items at gross, unaffected cap accounting, deterministic replay, HMAC proposal integrity).
    4. **`live_automatic` (optional, read/preview-only)** — newly calculated live automatic comparison (`Agreement::liveAutomaticComparison()`) computed strictly on explicit request, clearly distinguished from preserved historical entitlement.
  - **No fictitious fresh attestation**: Preserved historical amendments keep `origin_attestation` with original actor/epoch/timestamp rather than minting a synthetic new customer agreement to an undisclosed higher amount or lost delivery benefit. Changing commercial terms (new explicit override or `reprice: true`) requires fresh owner attestation under the current owner authorization epoch.
  - **SQL + PHP defense-in-depth (`2026_12_16_000021_preserved_override_provenance.php`)**:
    - Additive migration `021` upgrades `order_revisions.revision_amounts` (`TOTALS_V5`), `order_seals.net_seal` (`SEAL_V5`), and `financial_events.net_terms` (`FINANCE_V5`, `allocation.version = 5` sealed to `SHA2(r.pricing, 256)`), while preserving `v1`–`v4` enforcement byte-identically.
    - `SEAL_V5` enforces in MariaDB: parent revision provenance hash/version linkage, origin attestation immutability, exact `historical_automatic` arithmetic, `scenarios` preservation, and `r.order_id`-aware `Obligations` / `Agreement::replayPreservedOverride()` deterministic replay across `v4 -> v5` and chained `v4 -> v5 -> v5` edits.
    - `Offers::used()` counts `BINARY r.pricing_version IN ('bdt-net-v3', 'bdt-net-v4', 'bdt-net-v5')`; `Delivery` and `RetainedPricing` support `bdt-net-v5` seamlessly.

### R2 — Single-Campaign Manual Alternative Selection
- **Enforcement on all new manual alternatives**:
  - `OverrideRequest::fromInput()` rejects manual alternative requests containing `> 1` campaign (`422` validation error), applied uniformly across `/desk/quote`, `/desk/pending`, `/desk/direct`, `/desk/preview`, `/desk/change`, `AdvancedEvaluator::eligibleOptions()`, and Studio UI.
  - `AdvancedEvaluator::eligibleOptions()` surfaces single genuine eligible campaigns only (excluding the automatic winner, never bundling multiple campaigns into a manual alternative choice).
- **Historical & automatic preservation**:
  - Automatic compatible multi-campaign selection (`AdvancedEvaluator::evaluate()`), automatic merchandise + delivery combinations, unconditional discretionary overrides, and compatibility architecture remain completely intact.
  - `OverrideRequest::fromStoredData()` distinguishes stored historical replay from new user requests, keeping previously valid pre-R2 multi-campaign synthetic `bdt-net-v4` records and preserved entitlements replayable and immutable (verified in `FinanceUpgradeTest` and `PromotionalOverrideFoundationTest`).

## 3. Checkpoint 2 — Inverno Studio Integration
- **Extended existing Studio architecture** (`Commerce.vue`, `desk/core.ts`, `desk/Summary.vue`, `desk/Offers.vue`, `desk/Editor.vue`, `desk/Detail.vue`, `desk/Delivery.vue`, `desk/CaseDetail.vue`, `routes/studio.php`, `CommerceController.php`, `StudioRead.php`, `Offers.php`, `AdvancedPrice::studioScenarios()`) without introducing parallel workflows or new visual libraries.
- **Template-first advanced promotion authoring (`desk/Offers.vue`)**:
  - Five plain-language commercial templates mapped strictly to the canonical schema: Percentage off, Fixed taka off, Free delivery, Buy X get Y (`bxgy`), and Bundle / mix & match (`mix_match`), exposing only template-relevant controls with progressive disclosure for schedule, coupon, caps, and per-basket limits.
  - Honest D5 half-up rounding and D6 aggregate mix-and-match notices; zero client-side pricing duplication.
  - Server-authoritative commercial preview (`Offers::explainPreview()`) showing itemized basket totals, delivery benefits, and plain-language qualification/ineligibility explanations.
  - Full canonical lifecycle & immutable versioning (Draft, Scheduled, Active, Paused, Ended, Exhausted) with clear non-retroactive notice that pausing/ending preserves already agreed orders.
  - Plain-language approved compatibility pairing (`/desk/compatibility`) blocking unrestricted stacking and incompatible pairs.
- **Instagram order creation & L2/D3/R1/R2 amendments (`desk/Editor.vue`, `desk/Detail.vue`, `desk/Summary.vue`)**:
  - Automatic best eligible pricing remains the fast default for ordinary Instagram orders.
  - Unobtrusive offer-change controls offering: Automatic best offer, One alternative campaign (radio single-select from server-authoritative `eligible_alternatives`), or Discretionary fixed whole-taka merchandise discount (BDT-facing input converted safely to exact integer poisha, disclosing removal of automatic offers/delivery benefits).
  - Truthful R1 provenance display on preserved overrides (separately showing prior sealed terms, historical full-offer comparison, untouched preserved entitlements, gross-priced added items, and optional live automatic comparison without mislabeling preserved terms as new automatic quotes).
  - Explicit reason selection, owner attestation of customer agreement, separate disclosures & checkboxes for higher payable and lost delivery benefit, automatic consent reset whenever proposal fingerprints change, and `409` stale quote recovery without silent stale submission.
- **D4 delivery & return presentation (`desk/Delivery.vue`, `desk/CaseDetail.vue`)**:
  - Partial delivery acceptance consumes server-calculated `/desk/preview` and authoritative fingerprints, showing accepted/unaccepted quantities, agreed promotional terms, retained-basket amount, revised customer liability, suppressed liability increases, and verified collection separately.
  - Voluntary returns present `original_net` (default) vs safeguarded `retained_basket` only when policy permits, strictly blocking `retained_basket` for unconditional discretionary discounts and preserving merchant-fault (`wrong` / `defective`) protection with original-net treatment.
  - Financial separation maintained across customer liability, verified receipts, refund due, actual refunds, replacement amounts, and REDX settlement.

## 4. Checkpoint 3 — Edition II Customer-Facing Integration
- **Preserved Edition II creative baseline**: Full-bleed campaign frames, editorial pacing, atmospheric transitions, typography, spacing, navigation, quick-view, colour/size selection, measurement charts, angle switching, and motion/media accessibility remain untouched; promotional surfaces use restrained inline typography and native `<details>` disclosures with zero bright sales badges, popups, or persistent banners.
- **Product & collection presentation (`Shop.php`, `Storefront.php`, `Offers::publicOffersIndex()`, `listing.blade.php`, `piece.blade.php`, `shop.css`)**:
  - Communicates active public non-coupon promotions discreetly below genuine item pricing on available pieces only, clarifying conditional basket eligibility (e.g., Buy X get Y, mix-and-match, free delivery threshold) rather than falsely quoting basket-dependent discounts as single-item prices.
  - Completely omits promotional notes when `commerce.advanced_promotions` is `false` (for advanced rules), when no public offer applies, for private coupon rules, and on sold-out pieces/variants.
- **Bag & Guest Checkout (`GuestController.php`, `Offers::basketGuidance()`, `savings.blade.php`, `guest.blade.php`, `bag.ts`, `shopping.ts`, `guest.ts`, `guest.css`)**:
  - Server-authoritative `/checkout/quote` (and no-JS checkout review) returns customer-safe `AdvancedPrice::customerScenarios()` (`offers[]`, merchandise discounts, net subtotal, delivery benefits, exact vs estimated totals) plus calm, factual qualifying guidance (`guidance[]`) without leaking stock, capacity, or private coupon secrets.
  - Guest checkout preserves guest flow, coupon application/rejection, stale-quote/cap-exhaustion `409` recovery requiring fresh customer agreement, and hard `403` refusal of any website `override` parameter.
- **Private Customer Order Status (`guest.blade.php`, `Agreement.php`, `AdvancedPrice::customerScenarios()`)**:
  - Accurately displays agreed public offer labels, neutral `'Coupon offer'` for coupon rules, and neutral `'Agreed savings'` for owner discretionary discounts.
  - Post-delivery resolved promotional orders include an unobtrusive `<details class="originalTerms">` section preserving original agreed terms alongside revised post-delivery liability, while non-promotional partial deliveries retain their existing revised-only projection.
  - Verified zero exposure of override reasons, owner attestation metadata, automatic comparisons, compatibility graphs, private coupon codes/names, or internal allocation segments, and full readability of previously sealed advanced orders even when `commerce.advanced_promotions` is disabled.

## 5. Verification Evidence
### Pinned Local Pipeline (`dev/check.sh` on fresh Docker stack)
Executed cleanly from `docker compose -p inverno-p1 -f compose.yaml down -v` followed by `docker compose -p inverno-p1 -f compose.yaml run --rm -T check` on pinned **PHP `8.4.28`**, **MariaDB `11.4.14`**, **Node `v24.24.0`**, **npm `11.21.3`**, **Composer `2.11.3`**:
- `composer validate --strict`, `composer check-platform-reqs`, `composer audit --locked`: **PASS** (`0` advisories).
- `npm ci --ignore-scripts`, `npm audit --audit-level=moderate`: **PASS** (`0` vulnerabilities).
- `vendor/bin/pint --test`: **PASS** (`170` files).
- `vendor/bin/phpstan analyse --no-progress --memory-limit=512M`: **PASS** (`[OK] No errors`).
- Intentional failing PHPUnit negative control: **PASS** (`exit 1`).
- `vue-tsc --noEmit` & `vite build`: **PASS** (`640` modules transformed, `0` TS errors).
- Migrations `001`–`021` up -> rollback `021`–`001` -> up `001`–`021`: **PASS**.
- PHPUnit (`--fail-on-warning --fail-on-risky --fail-on-skipped --fail-on-empty-test-suite`):
  - `empty-order-history`: **1 test, 9 assertions** — PASS.
  - `studio-upgrade`: **1 test, 14 assertions** — PASS.
  - `finance-upgrade`: **1 test, 64 assertions** — PASS (populated `v1`+`v2`+`v3`+`v4` upgrade `020 -> 021`, pre-R2 multi-campaign `bdt-net-v4` replay, chained `v4 -> v5 -> v5` preservation, downgrade refusals).
  - Main suite (including `PromotionalOverrideFoundationTest`, `PromotionalOverrideIntegrationTest`, `StudioAdvancedUiTest`, `StorefrontPromotionPresentationTest`, `StorefrontCommerceTest`, `AdvancedIntegrationTest`, independent pricing oracle, concurrency & rollback controls): **227 tests, 29,635 assertions** — PASS.
  - **Combined PHPUnit total**: **230 tests, 29,722 assertions** (`0` failures, `0` errors, `0` warnings, `0` risky, `0` skipped).
- Secret scanning (Gitleaks pre-commit hook): **`0` leaks** across all P4E2B2 commits.

### Synthetic Real-Browser Verification & Viewport Coverage
All browser suites executed against the real Laravel + MariaDB runtime using headless Chromium/Edge via Playwright (`0` console errors, `0` page errors, `0` horizontal overflow):
- **Studio Session & Passkey Guard (`application/tests/browser.mjs`)**: **PASS** at `390×844` (virtual WebAuthn enrolment, login, `/home`, `/desk/read`, `/website`, logout).
- **Edition II Storefront Regression Guard (`application/tests/storefrontGuard.mjs`)**: **PASS** across **AG-01** (`7` viewports + DPR + reduced motion + no-JS), **AG-02** (Close/Escape/direct/drawer/no-JS), and **AG-03** (Enter/tabs/Apply/Clear/routes/no-JS).
- **Studio Advanced Journeys (`application/tests/p4e2b2Studio.mjs`)**: **ALL 8 STAGES PASS** at `390×844` and `320×640`:
  1. Default-disabled guard verification (`commerce.advanced_promotions = false`).
  2. Synthetic-enabled BxGy promotion creation, eligible & ineligible server previews, publication, pause/resume, and compatibility pairing.
  3. Ordinary automatic Instagram order creation.
  4. Single-campaign alternative override with higher-payable & lost-delivery-benefit consent + R1 preserved-override amendment (`v4 -> v5`) + explicit live comparison + `409` stale proposal recovery + explicit repricing.
  5. Discretionary whole-taka override (pending + direct confirmed).
  6. D4 promotional partial delivery acceptance with server preview & fingerprint consent.
  7. D4 eligible voluntary return (`original_net` vs `retained_basket`) and merchant-fault (`wrong`) protection.
  8. Narrow `320×640` mobile viewport layout & touch-target verification.
- **Edition II Customer Journeys (`application/tests/p4e2b2Storefront.mjs`)**: **ALL 3 STAGES PASS** across `320×640`, `390×844`, `430×932`, `1440×900`, `prefers-reduced-motion: reduce`, and keyboard focus/navigation:
  1. Default-disabled storefront (`commerce.advanced_promotions = false`): clean Edition II presentation with zero promotional noise and ordinary guest checkout end-to-end.
  2. Synthetic-enabled storefront: subtle collection/product offer disclosures, sold-out piece & variant suppression, bag qualifying guidance, automatic BOGO + Free Delivery compatible stack, invalid coupon rejection, cap-exhaustion `409` stale quote recovery, checkout submission, and private order status with post-delivery `"Original agreed terms"`.
  3. Post-disable historical preservation: disabling `commerce.advanced_promotions` restores default storefront presentation while keeping previously sealed advanced order status fully readable with zero private leakage.

### Visual Evidence References (Synthetic-Only, Gitignored)
Twelve synthetic PNG screenshots were captured during browser verification and visually inspected in ignored local storage (`local-only/p4e2b2/`, excluded from Git history per repository artifact conventions and free of any real owner inventory or customer data):
- Studio mobile (`390×844`): `studio-promo-preview-390.png`, `studio-offers-390.png`, `studio-override-alt-390.png`, `studio-preserved-r1-390.png`, `studio-d4-delivery-390.png`, `studio-d4-return-voluntary-390.png`.
- Edition II customer (`390×844` & `1440×900`): `customer-shop-390.png`, `customer-piece-390.png`, `customer-piece-1440.png`, `customer-bag-390.png`, `customer-checkout-390.png`, `customer-status-390.png`.

### Hosted CI Verification
- Checkpoint 3 is pushed without `[skip ci]` so exact-head GitHub Actions **Foundation** CI (Gitleaks history scan + detection proof, locked build/SQL/PHPUnit checks, `browser.mjs` Studio session guard, `storefrontGuard.mjs` Edition II guard, and teardown) runs on the final commit. Exact hosted run ID, job status, and final head SHA are recorded in `docs/context/development.md` on `origin/context/live` immediately upon verification.

## 6. Activation Boundary, Caveats & Remaining Gates
- **Feature activation boundary**: `config('commerce.advanced_promotions')` remains hardcoded `false` in `application/config/commerce.php`. No real campaigns, real inventory, or real customer data were created or activated.
- **Physical-device caveat (unexecuted checks)**: All browser journeys ran in headless Chromium/Edge desktop emulation (`320` / `390` / `430` / `1440` CSS px, DPR, reduced motion). Chromium emulation does **not** constitute physical iPhone, iOS Safari WebKit, Safari WebAuthn/passkey, mobile keyboard viewport, or production CDN/host qualification; those remain required pre-launch gates.
- **Both mandatory P4 exit requirements remain explicitly open**:
  1. Subsequent returns of accepted replacement merchandise.
  2. Expanded resolved-case receipt/refund corrections beyond bounded reviewed gross.
- **Explicit exclusions honored**: P4F, P4G, P5, P6, customer accounts, payment/courier automation, PR `#10` merge, deployment, and spending were not touched.
- **Worktree & synchronization**: Local Docker volumes torn down (`docker compose -p inverno-p1 -f compose.yaml down -v`), `codex/p4-business-operations` clean and synchronized with remote, and `docs/context/development.md` updated on `origin/context/live`. Execution stops here pending independent ChatGPT review and subsequent explicit owner authorization.
