# P5B traceability: 58 decisions, D1–D6 and later approvals

Each row names the build baseline S13 decision, the accepted phase evidence and the named tests in `application/tests` that exercise it. "B1" marks P5B evidence; "B1-R" marks evidence from the corrective checkpoint and "B2" evidence from the B2 checkpoint, both in [the P5B review](p5b-review.md). "Gate" marks a requirement held behind an external qualification or activation gate; no pass is claimed for it. This mapping supports independent review. It is not a replay of every historical case.

## The 58 S13 decisions

| Decision | Requirement | Accepted evidence and named tests | P5B or gate |
|---|---|---|---|
| 03-01 | Guest-only orders | P3D. StorefrontCommerceTest `test_http_stale_quote_loss_recovery_switch_and_private_status` | B1 guest checkout journey. No account routes in the public audit. |
| 04-04 | Discretionary advance | P4A. FinanceTest `test_cancelled_advance_immediate_due_exact_refund_and_reopening`; DeliveryTest `test_excess_advance_release_fractional_refund_and_post_dispatch_correction` | Payment activation gate |
| 06-01 | Pending, then owner confirms | P3D, P3E. PendingOrderTest `test_manual_parity_soft_duplicate_and_competing_pending_orders_do_not_consume_stock` | B1 owner task T1 |
| 06-02 | Status notifications conditional | P4F. OperationsSafetyTest `test_outbox_entries_are_append_only_with_a_one_way_processed_mark`. No customer notification channel is enabled. | Gate: optional push needs privacy, consent and device qualification |
| 03-05 | Estimate and agreed total | P3D. PendingOrderTest `test_merged_lines_whole_taka_fees_and_unresolved_estimate`; FinanceTest `test_estimate_is_not_a_debt_and_an_agreed_packed_edit_can_create_a_refund` | |
| 01-02 | Private views | P4F. InsightsTest `test_product_views_are_disabled_and_synthetic_dedup_counts_views_not_people` | B1 public audit shows no view counts |
| 02-06 | Reviews deferred | P2. No review UI or rating data. | B1: Product JSON-LD has no rating fields |
| 03-06 | Instagram help | P3D. Footer Instagram link | B1 footer check at five widths |
| 03-04 | Edits | P3F. WorkflowTest `test_estimate_and_repriced_quantity_edits_require_explicit_current_agreement_and_repack`, `test_pending_edit_rechecks_even_retained_units` | |
| 07-03 | Manual order, both actions | P3E. StudioCommerceTest `test_manual_orders_return_only_identity_and_survive_link_revocation` | B1 owner task T6 |
| INV-01 | First confirmation reserves | P3E. WorkflowTest `test_competing_confirmations_last_unit_and_atomic_direct_instagram_failure` | B1 T1 |
| 01-08 | Direct count | P3A–P3C. InventoryTest `test_unknown_zero_audited_changes_and_exact_replay`; StudioCommerceTest `test_verified_count_and_batch_final_checks` | AUD-01 real stock gate |
| 06-03 | Guest status | P3F. StorefrontCommerceTest `test_current_status_and_historical_receipt_after_edit_and_cancel` | B1 private status after checkout |
| 04-03 | Delivery estimate starts at owner confirmation (draft 2–3 / 3–5 days, subject to REDX feasibility) | No delivery-time estimate exists in code. P3F WorkflowTest `test_policy_and_fee_move_together_only_on_recalculation` covers the delivery fee only, not timing. | Gate: P6 OF-04, verified Dhaka and outside-zone map and REDX timing. No pass claimed. |
| 04-06 | COD and manual bKash gated | AdvancedIntegrationTest `test_synthetic_http_checkout_status_studio_compatibility_and_inactive_public_activation` | Gate: compliant payment channel; personal bKash stays disabled |
| 04-05 | Verified advance and balance | P4A. FinanceTest `test_split_sources_partial_refund_and_linked_reversals`; StorefrontCommerceTest `test_private_balance_omits_payment_identifiers_and_keeps_exact_poisha` | |
| 04-08 | Batch settlement | P4C. SettlementTest (all seven tests) | |
| PAY-01 | Payment event history | P4A. FinanceTest `test_late_failure_rolls_back_and_history_is_immutable` | |
| 05-06 | Immediate cancellation refund | P4A. FinanceTest `test_cancelled_advance_immediate_due_exact_refund_and_reopening` | |
| 06-04 | Manual tracking | P3E. WorkflowTest `test_multiline_atomicity_exact_dispatch_tracking_and_parcel_lines` | B1 T3 |
| PAY-02 | Agreed fee adjustment | P4A. FinanceTest `test_amended_balance_and_fractional_handover_require_current_agreement` | |
| TRACK-01 | Durable link and recovery | P3D, P3F. StorefrontCommerceTest `test_verified_recovery_rotation_revoke_and_expiry`; GuestSecretTest | B1 receipt copy, denied-clipboard selection, status redemption. Instagram WebView gate. |
| 05-01 | Discretionary change of mind | P4B2. AfterSalesTest `test_paid_exchange_real_handover_deadline_and_bounded_manual_refunds` | Legal terms gate |
| 05-02/03 | 72 h window and rights | P4B2. AfterSalesTest `test_window_is_advisory_with_explicit_late_review` | Legal terms gate |
| 05-04 | Delivery payer | P4B2, P4X1. AfterSalesTest `test_wrong_item_defect_shortage_release_and_lawful_review` | |
| 05-09 | Inspected restock | P4B2. AfterSalesTest `test_inspection_is_atomic_replayable_and_downgrade_is_blocked` | |
| 05-05 | Refund within 48 h | P4B2, P4X2. AfterSalesTest `test_paid_exchange_real_handover_deadline_and_bounded_manual_refunds`; ReplacementReturnIntegrationTest `test_correction_refuses_real_transfers_spent_slices_and_preserves_ordinary_deadline` | |
| 05-07/08 | Line outcomes | P4B1, P4B2. DeliveryTest `test_partial_refusal_missing_and_original_stock_and_cod`; AfterSalesTest `test_partial_discounted_acceptance_and_separate_return_ordinals` | B1 rerun of the P4X1/P4X2 journeys |
| EXC-01 | Replacement reserve | P4B2, P4X1. AfterSalesTest `test_two_replacements_share_only_unspent_slices_and_separate_collections`; ReplacementReturnIntegrationTest `test_subsequent_exchange_with_second_replacement_stock_shortage_release_and_settlement_conservation` | B1 journey rerun |
| 07-01 | Owner-only | P1, P4F. AccessTest `test_only_verified_owner_can_sign_in_and_log_out`; StudioCommerceTest `test_p4f_insights_settings_alerts_and_export_are_owner_only` | Physical passkey device gate |
| UI-01 | Action-first | P3E, P4F | B1 owner task scripts from Home |
| OPS-01 | Batch fulfilment | P3E. WorkflowTest `test_mixed_batch_preview_retry_verified_exception_and_owner_revocation` | |
| INV-02 | Automatic stock history | P3A–P3C. InventoryTest `test_event_failure_rolls_back_pointer_and_operation_and_history_is_immutable` | |
| 07-05 | Template content | P4G. PublicationTest `test_site_publication_is_reviewed_bound_to_dependencies_and_restores_only_copy`, `test_atomic_publication_and_content_only_restore` | B1 opening published through the reviewed Site path |
| 01-06 | Advanced promotion | P4E1, P4E2A, P4E2B. AdvancedEvaluatorTest, AdvancedIntegrationTest, StudioAdvancedUiTest | Gate: P6 LG-06, explicit approval before each promotion is activated |
| 07-06 | Reports | P4F. InsightsTest (16 tests at P4F; 17 at d7dae13, with the B2 AUD-05 test) | |
| 07-07 | Alerts | P4F. InsightsTest `test_reminder_counts_match_drilldowns_and_alert_read_never_hides_work` | |
| 02-01 | Navigation | P2, AG-02. `storefrontGuard.mjs` (CI) | B1 keyboard order, skip link, focus |
| 02-05 | Local bag and favourites | P3D. `commerce.mjs` (local journey, accepted at P3D; it does not run in Foundation and was not rerun in B1 or B1-R); `storefrontGuard.mjs` (Foundation) | B1 named, reachable bag and favourites controls |
| 01-05/07 | Sold out, no preorder | P3D. StorefrontCommerceTest `test_stock_is_private_and_quantity_is_validated_on_quote_and_submit`; PendingOrderTest `test_unknown_blocked_zero_retired_mismatched_and_unpublished_skus` | B1 drawer: sold-out option visible and disabled, add disabled until a choice |
| 02-02/03 | Search, filter, sort | P3E, AG-03. `storefrontGuard.mjs` (CI) | |
| 02-07 | Shop the look | P2, P4G. `visual.mjs` look and street checks | B1 visual rerun |
| PROMO-01 | Best eligible and compatible | P4D, P4E2A. NetPriceTest `test_best_single_per_zone_and_stable_ties`; AdvancedEvaluatorTest | |
| PROMO-02 | Manual override | P4E2B1. PromotionalOverrideIntegrationTest | |
| 08-05 | Supporting pages | P2, P4G | B1 audit of care pages. Gate: placeholder policy text is not approved legal copy |
| 09-02 | Reasonable cost | Planning | Gate: host qualification, BDT 5,000 target (row 30) |
| 09-03 | Domain research | Planning | Gate: domain undecided |
| 09-01 | Readiness-based launch | Planning | Gate E10 |
| 06-05 | Customer SMS deferred | No SMS provider in code | Kept deferred |
| 07-08 | Backups and exports | P4F, P5A, P6. BackupRestoreTest (nine tests at the P5A acceptance head 884d7f8; 15 at d7dae13; 17 in P6, with the two m-02 fault tests); InsightsTest `test_csv_cells_are_formula_safe_and_aggregate_only` | Gate: real host restore |
| SEC-01 | Low-hassle secure sign-in | P1, P5A. AccessTest, EnrolmentTest, KeyLifecycleTest | Gate: native passkeys on physical devices |
| SEC-02 | Verified link replacement | P3F. StorefrontCommerceTest `test_verified_recovery_rotation_revoke_and_expiry` | |
| 09-06 | Adaptive quality | P2, P4G | B1-R film: zero video requests under reduced motion and Save-Data until the visitor presses play (P6 CR-01: the poster now shows the play control); poster first. Refused autoplay keeps the poster, control and note and recovers on play; its video request is not restricted. B2 performance. |
| AUD-02 | A valid submitted offer survives expiry while pending | P4D, P4E2A. WorkflowTest `test_expired_offer_pending_agreement_zero_cod_and_rollback`; AdvancedPersistenceTest `test_d2_multi_campaign_redemption_shared_v2_v3_capacity_partial_failure_and_concurrency` | |
| AUD-03 | Lawful promotional return | P4E2A-R. AdvancedAfterSalesD4Test examples 1–3 | |
| AUD-04 | Exchange difference | P4X1. ReplacementReturnFoundationTest `test_mandatory_golden_financial_example_and_subsequent_exchange_conservation` | |
| AUD-05 | Flag unresponsive confirmed customers; never auto-release stock or auto-cancel | B2. InsightsTest `test_an_overdue_confirmed_order_is_flagged_and_keeps_its_reservation`: an overdue confirmed order is flagged in the Home count and the overdue drill-down, and stays confirmed with the same reservation and event history after the alert is read, after `ops:prune --apply` and after 30 more days. P4F. InsightsTest `test_reminder_counts_match_drilldowns_and_alert_read_never_hides_work` covers the pending-order reminder only (B1 and B1-R cited it for this row, which was wrong); `p4fStudio.mjs` "Confirmed, not packed" overdue drill-down. Code reading: `StudioRead::reminders` only counts; the only scheduled jobs (`ops:prune` of cache, locks, sessions and refused-access tallies, `ops:backup`, `catalogue:film`) touch no orders or stock. | B1 P4F 390 journey rerun |
| AUD-06 | Refused loss and recovery | P4B2. AfterSalesTest `test_refused_recovery_is_separately_agreed_and_paid`, `test_refused_no_second_credit` | |

AUD-01 (actual sellable SKU and stock truth) stays a separate gate. Unknown stock is not zero. An ambiguous pool blocks stock and commerce activation, not all product display.

## D1–D6

| Decision | Evidence |
|---|---|
| D1 whole-taka rounding | NetPriceTest `test_whole_taka_benefit_and_exact_ordinal_slices`; AdvancedEvaluatorTest `test_explicit_case_7_stacking_fractional_percentages_aggregate_d1_rounding` |
| D2 redemption cap | AdvancedPersistenceTest `test_d2_multi_campaign_redemption_shared_v2_v3_capacity_partial_failure_and_concurrency`; WorkflowTest `test_last_offer_slot_serializes_with_stock_and_releases_only_before_dispatch` |
| D3 Instagram override | PromotionalOverrideIntegrationTest `test_discretionary_allocations_delivery_loss_disclosure_and_zone_workflows` |
| D4 retained-basket recalculation | AdvancedAfterSalesD4Test (10 tests); InsightsTest `test_d4_retained_promotion_credit_is_the_discounted_unit_net` |
| D5 two-stage aggregate rounding | AdvancedEvaluatorTest `test_d5_two_stage_rounding_campaign_bounds_p4d_parity_and_tie_break_order` |
| D6 fixed mix-and-match | AdvancedEvaluatorTest `test_d6_mix_match_fixed_aggregate_cap_audited_example` |

## Later approvals and notes

| Approval | Evidence or gate |
|---|---|
| Open Notes row 29: slightly smaller mobile footer links | B1-R `experience.mjs` section 4: below 768 px the largest footer link size must not exceed the study's at the same width (+0.5 px) and targets stay at least 44 px high. Readings in [the review](p5b-review.md#visual-comparison-against-edition-ii). |
| Open Notes row 30: BDT 5,000 annual target | Gate: host qualification. Not spend permission. |
| Open Notes row 31: remove the visible AI-assisted caption | B1 text scan of every public page at five widths. Internal provenance stays in `media.provenance`. Legal disclosure duties stay a gate. |
| Film rights (P4 exit) | PublicationTest; B1-R `experience.mjs` sections 5–7: approved direct and Range, live withdrawal without republication (direct and Range 404, no film markup or requests, poster kept, `no-store, private` from the Surface middleware), and republication of content that names the withdrawn film refused with 422 |
| Exact public stock privacy (P3 exit) | StorefrontCommerceTest `test_stock_is_private_and_quantity_is_validated_on_quote_and_submit`; B1 drawer shows status only |
| P4X1/P4X2 after-sales corrections | ReplacementReturnFoundationTest, ReplacementReturnIntegrationTest; B1 journey reruns |
| P5A A1–A3 safeguards | OperationsSafetyTest, KeyLifecycleTest, BackupRestoreTest (accepted at 884d7f8) |
| Owner simplicity, no owner rehearsal | B1 independent task scripts; no owner rehearsal requested. Gate: P6 DV-05, an independent tester runs the seven Studio tasks on a real phone |
| Private log filtering (P5A A1), corrected in B2 | BoundaryTest `test_the_configured_channel_applies_the_filter_and_never_falls_back` and control `safelog-channel`: the configured channel now applies SafeLog ([review](p5b-review.md#b2-checkpoint-ii-finding-the-log-channel-never-applied-safelog)) |
| A07 performance budgets | Measured on the portable stack in B2 ([results](p5b-performance.md#4-results-measured-at-92ca742)). Three readings were not met: 1440 ratio-2 transfer, the phone-profile interaction maximum, and checkout failure time with the database stopped. All are carried to MD-02 and HO-06. Host readings are HO-04. P6 portable reading for the stopped database: about 3.1 s per request with a 3 s connect timeout, down from 12.2 s ([P6 deployment](p6-deployment.md)); the host reading stays HO-06 |

## P5 exit summary (B2)

The rows above that say "Gate" are not closed by any P5 evidence. Each one is assigned to a category and an item of the [P6 qualification checklist](p6-qualification.md). The categories stay distinct. Portable-lab evidence (G1) never stands in for the other four.

| Gate | Category | P6 checklist item |
|---|---|---|
| AUD-01 actual sellable SKUs and stock (01-08) | G4 owner facts | OF-01 |
| Native passkeys on physical devices (SEC-01) | G3 devices | PK-01 to PK-04 |
| Real host restore (07-08) and backup on the host | G2 host | RS-01 to RS-04 |
| Host qualification and the BDT 5,000 target (09-02, row 30) | G2 host | HO-01, HO-02 |
| Domain (09-03) | G2 host | HO-01 (with the host choice) |
| Field Core Web Vitals and host performance | G2 host | HO-04, HO-05 |
| Database failure behaviour and log destination (B2 checkpoint II) | G2 host | HO-02, HO-06 |
| Phones, Instagram in-app browser, screen readers, film autoplay where permitted | G3 devices | DV-01 to DV-04 |
| Owner simplicity: seven Studio tasks by an independent tester | G3 devices | DV-05 |
| Ten real iPhone files through the media pipeline (B07) | G3 media | MD-05 |
| Delivery zones and REDX timing (04-03) | G4 owner facts | OF-04 |
| FFmpeg worker and real-media transfer | G2 host, G3 media | MD-01, MD-02 |
| Film and image rights | G5 rights | MD-03 |
| Contrast of the opening frames | G3 media | MD-04 |
| Compliant payment channel; personal bKash disabled (04-06) | G5 payment | LG-03 |
| Approved legal and policy copy (08-05) | G5 legal | LG-01, LG-02 |
| Optional push notifications (06-02) | G5 privacy | LG-02 |
| Commerce activation and launch | G5 activation | LG-04, LG-05 |
| Promotion activation (01-06) | G5 activation | LG-06 |

P5 adds no requirement. P5A residuals and the B1-R findings are corrected in B2 with a test or harness check and a negative control each ([P5A review](p5a-review.md#p5b-b2-residual-corrections), [P5B review](p5b-review.md#b2-corrections-m-01-to-m-05-n-01-to-n-03)). The checkpoint II defect, SafeLog, is corrected with a test and a control. The three budget readings that were not met are reported, not corrected, and carried to P6. Whether P5 is complete is for independent review and the coordinator to decide. This document does not claim it.
