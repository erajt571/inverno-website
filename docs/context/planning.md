# Inverno planning context
Revision: 2026-12-03 — discovery updates; not a complete transcript.
Owner of this document: ChatGPT Inverno Project. Codex reads it, proposes changes via development status, and does not silently reinterpret requirements.

## Status and scope
Discovery and feasibility phase. New website, no existing site source to import. Do not begin implementation until user explicitly authorizes it. Technology, architecture, final design and complete requirements are not locked. GitHub private repository is shared context/implementation infrastructure.

## Confirmed direction
- Inverno Apparels is a small-scale clothing business currently using Instagram. Public storefront should aspire to an international digital flagship, not merely a polished local shop. Benchmarks supplied/discussed: Aritzia, Sézane, Lilith. User wants substantially better creative quality than preliminary direction.
- Ambitious storefront; simple, practical, mobile-friendly private owner portal. Preserve the owner's familiar workflow and avoid needless operational complexity.
- Discovery proceeds deliberately; clarify business realities and feasibility before design or build commitments.
- Project chat handles planning, research, design, business requirements and independent audits. Codex implements approved scope, tests, debugs and deploys as requested. Recommend fresh project chats when context quality starts to degrade; maintain continuity.

## Approved in principle: orders and inventory
- Existing workflow: Instagram chat -> product selection, phone and delivery address -> owner confirmation -> REDX pickup request. Parcels collected daily; most orders are COD.
- Direct website checkout and manually entered Instagram orders should feed a unified owner order management workflow. Instagram orders continue; do not assume Instagram integration. Owner reviews/confirms orders; pack, arrange REDX manually initially, track dispatch/delivery/payment statuses. Automated courier integration deferred; not a launch requirement.
- Owner currently tracks stock mentally. Keep inventory simple: enter starting quantity once per actual sellable SKU; reserve on owner confirmation; deduct on dispatch; cancellation before dispatch releases reservation; manual restock. Detailed return, failed delivery, reconciliation and edge-case rules not yet approved.
- Catalogue supports independent optional size and colour dimensions, including one or multiple values or neither dimension, in any combination. Track stock against actual sellable size/colour combination; do not assume all products are multi-variant or free size. Prevent over-reservation; exact implementation is not decided.
- Editable product content and central inventory are agreed direction. COD settlement details remain a proposal requiring confirmation.

## Observed delivery/payment policy (owner report; not fixed checkout rules)
- Approximately 95% COD. Inside Dhaka delivery BDT 80. Outside Dhaka BDT 100–150 depending on REDX; examples Savar BDT 100, Chattogram BDT 150.
- Owner sometimes requests delivery charge in advance via bKash, tries to collect it for outside-Dhaka orders, but applies discretion. Do not hard-code a universal mandatory advance policy. Exact zone mapping, calculation, payment verification, exceptions and owner override workflow need discovery.

## Brand and creative exploration
- Instagram page screen recording 17636.mp4 supplied in ChatGPT project as preliminary visual reference only. User intends to supply original HD logo, product photos and other brand materials before actual build. Those assets are not in this repository; do not invent final media or infer live product availability.
- Immersive art-directed campaigns, editorial discovery, shoppable lookbooks, refined intentional motion and exceptional mobile UX are exploratory creative ideas, not an approved final design or mandatory feature list. Maintain the high ambition while evaluating feasibility.
- Historical promotion content is not evidence of a current offer or permanent pricing rule.

## Observed after-sales policy (owner report, 2026-12-03)
- Customers ordinarily pay delivery charges for exchanges and returns. Some do not pay and Inverno absorbs the loss.
- Owner clarified on 2026-12-03: customers may exchange products within 72 hours of receipt; Inverno bears additional delivery charges for wrong product/order, wrong size sent by Inverno, or defective product. Customers may cancel orders before dispatch without charges. These are confirmed business rules, not yet a finalized public policy text.
- Unresolved: return eligibility and time window (72 hours explicitly confirmed for exchanges only), refund method/timing, advance payment refund handling for free pre-dispatch cancellation, exact charge amounts/legs, refused COD treatment, defect reporting deadline and exchange condition requirements. Do not invent restrictions or apply the exchange deadline to returns or defects without clarification.

## Proposed after-sales and customer notification workflows (not yet approved)
- Handle cancellation, refused/failed delivery, return and exchange from the original order in the simple owner portal. Record actual return receipt and condition before restocking; support partial returns/exchanges and link replacement dispatch to original order; reserve replacement variant only when approved. Record actual extra delivery charges, amount recovered, merchant-borne loss and any refund manually; avoid full accounting or automatic refunds. Preserve order, payment and stock history. Exact transitions and charge/refund rules require approval.
- Previous planning discussion proposed immediate checkout receipt, SMS on receipt/confirmation/dispatch, optional delivered SMS/email, private unguessable no-account status link, manually entered REDX tracking, manual bKash advance verification with deduction from remaining COD, and owner-controlled exceptions. Customer notification channel, costs, provider, duplicate REDX notifications and payment state rules not finalized. Do not implement automated customer risk scoring based on profile or communication style.

## Unresolved / next discovery
- Final assortment, product fields, media, sizing guidance, stock and catalogue policies.
- Full order state machine, edits, cancellation implementation and advance refunds, remaining return/exchange details, failed deliveries, COD settlement, payment evidence, shipping zones/rates and exceptions.
- Checkout/identity requirements, notifications, content management, owner permissions, operational reports, security/privacy, accessibility, performance and hosting/operational costs.
- Approved visual direction and actual assets; architecture, stack, data model, implementation phases and acceptance tests.
- No raw transcripts imported. This initial seed uses recoverable summaries of the Dec 1 planning chat and Dec 2 brand-assets chat; reconcile against originals as the project progresses. Do not treat omissions as decisions.

## Change log
- 2026-12-02: Initial seed by ChatGPT, after two-way GitHub handshake. Confirmed facts separated from observations, proposals and unresolved details.
- 2026-12-02: Context bridge operational. PR #1 merged at 4f5c9a37bacb11c0121a6d4b56320886086927ba; Codex acknowledgement verified at 9b34d8417f902386ada14f66ea2e6f7fa3bc7fdf. ChatGPT project instructions are present. The on-demand helper is committed; Codex reports successful concurrency and working-tree preservation tests (not independently rerun by ChatGPT). Dedicated context branch remains convention-protected; no website implementation authorization or new product requirements. Continue discovery.
- 2026-12-02: User requested a Codex prompt for pre-development dependency/tooling readiness checks and appropriate installations in the existing setup chat. Prompt supplied for user to submit; scope is environment audit and justified general-purpose preparation, not website implementation or stack selection. Architecture-specific packages, paid services, significant system changes and external account connections remain deferred or require explicit user approval. Findings to be published by Codex in development.md; no installations verified yet.
- 2026-12-02: General environment audit received from Codex (see development.md, readiness entry). No mandatory missing prerequisite reported; no new installation or website code. ChatGPT reviewed published findings and actual .gitignore, pre-commit hook and AGENTS.md; local tests not independently rerun. Advisory follow-ups before implementation: recheck fresh-shell GitHub CLI/Gitleaks PATH, runtime support and patch status, credential least privilege, free memory/disk and port conflicts; add framework-specific ignore rules and pinned dependencies only after architecture approval. Prefer minimal browser/test tooling and defer heavier optional tools. No new implementation authorization; resume discovery.

- 2026-12-03: Master Planning & Business Requirements — owner reported customer-paid delivery for returns/exchanges with occasional unrecovered charges borne by Inverno. Recorded current practice, unresolved policies and proposed simple after-sales workflow separately. Recovered prior notification/advance-payment proposals; no final approval or implementation authorization.

- 2026-12-03: Master Planning & Business Requirements — owner confirmed 72-hour exchange window after receipt, merchant-paid delivery for wrong order/size or defects, and free cancellation before dispatch. Preserve outstanding return/refund and failed-delivery questions. Recommended fresh chat for storefront/customer experience at this discovery checkpoint; no implementation authorization.

- 2026-12-03: 03 — Storefront Design & UX — user explicitly moved discovery into public storefront features and customer experience, retaining all prior requirements and the ambitious storefront/simple owner portal philosophy. Proceed slowly, discussing and evaluating features before committing; no implementation. Reconciled live context with recoverable prior planning and brand-direction discussions; no material contradiction identified. First proposed discussion: balance editorial brand discovery with fast, direct product shopping, especially for Instagram-referred mobile visitors versus new visitors. Exact entry experience, homepage structure and navigation remain unresolved; no storefront feature or visual design approved by this entry.

- 2026-12-03: 03 — Storefront Design & UX — user clarified provisional creative preference: Option B (immersive, cinematic brand-first experience) with the shopping accessibility, usability and commercial practicality of Option C (hybrid flagship). Explicitly defer final creative direction until original available brand assets have been supplied and reviewed; do not rush or lock homepage/design decisions beforehand. User is considering a Google Drive folder for asset sharing; access, completeness and supported media review are not yet verified. No approved final creative direction or implementation authorization.

- 2026-12-04: 03 — Storefront Design & UX — user requested an editable persistent discovery questionnaire allowing partial answers, deferral and later revisions. Created [Inverno — Live Discovery Questionnaire](https://docs.google.com/spreadsheets/d/1MFXFfaOHyRaGoqp9hs-dCSVU_aiGnyu1oKcMtfE7B_U/edit) with 67 questions across nine topics, stable IDs, answer fields and statuses. Read live responses during subsequent planning conversations; reconcile confirmed decisions into planning.md, flag contradictions and discuss drafts. The sheet is a discovery input, not implementation authorization or replacement for the GitHub source of truth. Asset-dependent questions initially deferred. No new feature approvals.
