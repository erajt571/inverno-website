# P4R · Corrective checkpoints after the integrated P4 audit

Implementation evidence for independent delta review. Not an acceptance verdict.

## Checkpoint 1 (Codex, accepted evidence reused, not repeated)

Head `5c169106328bb28b4e330fe8b52ec63eb380b135`, Foundation run 49819094100. M1/L5 per-film rights decisions (migration 027), L1 upload preflight and rollback cleanup, L3 bounded worker reclaim. Records are in `docs/context/development.md` on `context/live`.

## Checkpoint 2 (Codex drafted it before the interruption; Claude Code reconciled and finished it)

| Finding | Change | Evidence |
|---|---|---|
| L4 first listing | `Insights::rank` takes first listing from the `catalogue_events` publish row of the earliest edition (`revision = edition.revision + 1`). If that row is missing, `new` is `null`: Studio shows "First listing unknown" and the CSV shows `Unknown`. A product is eligible for the zero-sales cohort only if it is listed and its documented publication is before the period end. If there is no documentation, it is eligible only in the current period. No backfill and no inference from draft data. | `InsightsTest::test_first_listing_needs_publication_evidence_and_respects_dhaka_boundaries`: Dhaka midnight boundary, excluded before listing, `Yes` inside the period and `No` after it, archived products leave the current cohort but keep historical units. `p4fStudio.mjs` checks the Studio label and the CSV cell. |
| L6 direct receipt reversal | Test only. | `test_receipt_and_refund_corrections_keep_their_own_event_days_and_csv_columns`, below. |
| Integrated regression | Test only. | `test_promotional_partial_delivery_correction_settlement_and_content_are_independent`, below. |

Editions are created only by the publish action, inside the same transaction as the publish event. So in production data `editions.created_at` already equals the publication time. The real defects were two: the `new` label had no period-end bound, and undocumented fixture or legacy editions were presented as known.

### L6: expectations derived independently (poisha, Asia/Dhaka days)

- 1 Apr 23:59:59: a cash receipt of 10000.
- 2 Apr 00:00: 1234 of that receipt is reversed. The order is cancelled and 8766 is refunded.
- 2 Apr 00:30: an unrelated COD sale (Tk1200 + Tk80) is accepted and collected.
- 3 Apr 00:00: 1 of the refund is reversed.

Cash columns, in the order direct / courier / refunds / direct reversals / refund reversals:

| Day | Direct | Courier | Refunds | Direct reversals | Refund reversals |
|---|---|---|---|---|---|
| 1 Apr | 10000 | 0 | 0 | 0 | 0 |
| 2 Apr | 0 | 128000 | 8766 | 1234 | 0 |
| 3 Apr | 0 | 0 | 0 | 0 | 1 |
| All three days | 10000 | 128000 | 8766 | 1234 | 1 |

- Refund due rises by 1.
- Sales on 2 Apr and across the whole range: accepted 120000, reductions 0, net 120000, fees 8000, with 1 delivered order, 1 accepted shipment and 1 unit, all from the unrelated order. 1 Apr and 3 Apr show empty sales.
- REDX bank, known, estimated and adjustments are unchanged. Outstanding rises by exactly the unrelated 128000. No REDX entries exist for those days.
- The CSV rows match each of these figures.

### Integrated regression: expectations derived independently

The order is 3 × Tk1200, with a Tk1 fixed promotion on one unit (total 359900), plus Tk80 delivery.

1. An advance of 10000 is received, then corrected to 9000 by a reversal of 1000. The original receipt rows are unchanged.
2. Confirm: stock moves from physical 5 / reserved 3 / available 2. Due is 359900 + 8000 − 9000 = 358900.
3. Partial outcome: 2 accepted, 1 refused (still in transit). Stock is 2 / 0 / 2. The accepted units keep the whole discount, so merchandise is 239900 and due is 239900 + 8000 − 9000 = 238900.
4. Collection of 238900. Ledger: total 247900, net 247900, due 0, refund 0.
5. Report change: accepted 239900, reductions 0, net 239900, fees 8000. Cash: direct 10000, courier 238900, direct reversals 1000. 1 delivered order, 1 shipment, 2 units. Outstanding rises by 238900.
6. REDX batch: 238900 gross, 6000 fee, 232900 net. Bank +232900, known +6000, outstanding back to its base. Financial events, ledger summary and sales report are unchanged.
7. Site content is saved, reviewed and published. Financial events, stock balances and history, the order row, order revisions, REDX entries, the offer version count, the ledger summary and the report are all exactly unchanged.

### Technical observations, investigated and not changed

- `Site::change` compares the DB `published` value strictly. The pinned PHP 8.4.28 PDO/MariaDB 11.4 runtime returns native ints, checked on `site_state`, so the guard works as written. No defect was reproduced.
- `RedxBook::movements` filters by `created_at` and checks `seq` contiguity. A non-monotonic clock fails closed with 409 and does not produce wrong totals. No defect was reproduced. This is recorded for P5 host clock qualification.
- Publication/archive lock order: both paths run under the owner lock (`OwnerAccess::lockOwner`), which serializes them. No deadlock or invariant violation was demonstrated.
- L2 is closed. Promotion pricing is unchanged.

## Traceability to the 58 decisions and D1–D6 (reused accepted evidence)

The P4R checkpoint 2 delta touches only reporting presentation and tests. Every other requirement keeps its accepted phase evidence. The mapping below is by phase scope. Most review documents do not cite decision IDs individually, so a reviewer should confirm each row against the named document and its tests. This is not a fresh replay.

| Decision groups (build baseline S13) | Accepted evidence |
|---|---|
| Groups 1–2: guest-only orders, pending then confirm, estimates and agreed totals, edits, first-confirm stock, private views, Instagram help, guest status | P3D, P3E, P3F reviews; P4A |
| Group 3: verified advance, batch settlement, payment history (PAY-01/02), cancellation refund, manual tracking | P4A, P4B1, P4C; P4X2 (corrections); L6 test above. The COD and manual bKash gate (04-06) has no activation evidence and stays a P6 payment gate. |
| Group 4: TRACK-01, change of mind, 72 h, payer, inspected restock, refund 48 h, line outcomes, EXC-01 | P4B1, P4B2, P4X1 |
| Group 5: owner-only, action-first, batch fulfilment, INV-02, template content, advanced promotion, reports (07-06), alerts (07-07) | P1 audit, P4F (+ L4 above), P4G; P4E1/P4E2A |
| Group 6: navigation, bag and favourites, sold out, search, looks, PROMO-01/02, supporting pages | P2, P3D (bag, favourites), P3E (search), P4D, P4E2B1, P4E2B2 (promotions) |
| Group 7: cost, domain, readiness launch, SMS deferred, backups and exports, SEC-01/02, adaptive quality | P1 audit, P4F exports; launch, host, backup and restore items stay P5/P6 gates |
| Group 8: AUD-02 to AUD-06 (snapshot honouring, promotional return, exchange difference, flags, refused loss) | Not cited by ID in any review. Evidence is in the P4B2, P4E2A-R and P4X1 return/exchange tests and the P4D/P4E2A snapshot tests. The integrated regression above exercises the sealed promotion on partial acceptance. |
| D1 to D3 whole-taka rounding, redemption cap, Instagram override | P4D, P4E2A, P4E2B1 |
| D4 to D6 retained-basket recalculation, aggregate allocation, fixed mix-and-match | P4E2A-R, P4E2B2; `test_d4_retained_promotion_credit_is_the_discounted_unit_net`; integrated regression (partial acceptance retains the discount) |

AUD-01 and all P5/P6 qualification and launch gates stay deferred. The film rights requirement (M1) is covered by checkpoint 1. No actual film is approved.
