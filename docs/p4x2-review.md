# P4X2 | Financial corrections and resolved cases

## Review scope

The implementation starts at accepted P4X1 commit `1847c805f2238f87d873ece327009517c4cdd653` on draft PR #10. Checkpoint 1 is `da4b0ffd0eaec6e08da87cf01a506427a341c127`. The approved P4X2 contract is in the seven-document snapshot at `1f0bbb40dc6504c42b5027feb276a2d74edf2738`. The checkpoint report at `c3ea334b820e222a88bc5d4ce3cca0f16a4207b5` changed development only. The final head, hosted run and delivery status belong in the final development entry.

## Owner workflow

Record actual receipts and completed refunds through Payments. A verified late direct transfer is recorded separately from courier cash. A new excess goes to the existing order-level refund bucket. It cannot select a resolved return as a convenient refund source.

For a mistaken entry, open Payment history and choose **Correct recording**. Enter the amount in error, the total actually transferred for that entry and a private verification reference. The locked server preview shows the active and available amounts, before and after balances, affected cases and refund deadlines. Confirm only after checking the transfer. Studio never sends, collects or recovers money.

A blocked preview leaves the record intact. **Save for review** records the discrepancy. Home and Payments lead directly to one open task per target. A verified correction for the same amount closes the linked task. Otherwise the owner can explicitly verify and keep the active recording using a new reference. History retains the original and subsequent decisions. A read-only preview or an abandoned form creates no task.

## Integrity and replay

- `Lifecycle` uses the existing operation identity, exact request digest and encrypted result. It authorizes the owner before returning a committed retry. Confirmation obtains the owner epoch lock, order header and financial history, then replays and recomputes the preview. Its HMAC binds owner, epoch, order identity, versions, target, evidence, actual amount, result, allocation and evidence sequence. New evidence can invalidate an old preview without moving money.
- `Funds` remains the only source of money movements. Active means the original recording less all prior corrections. Available excludes spent receipt slices. A receipt correction cannot reclaim a completed refund. A refund correction restores only that refund’s active funding slices. A verified total inconsistent with the proposed reduction blocks it. Verification depends on the authenticated owner's transfer records. There is no bank feed.
- `Ledger` preserves immutable agreements, booked COD, gross collection records and the original event stream. Direct reversals use allocation version 6. Existing v1–v5 events keep their serialization and validation. Subsequent case events and replacement refunds still use their established versions, including migration 022 checks. Every applied correction has a sealed journal record bound to the exact event. Replays reject missing or mismatched evidence and unexpected records.
- Migration 023 adds one append-only evidence table and insert guards alongside the existing triggers. It checks operation, owner epoch, target, sequence, predecessor, anchor and correction bounds. The journal stores encrypted proof for blocked and cleared decisions too. Downgrade refuses protected history. Preserve the application encryption key with the protected backups.
- The original and replacement liability buckets still use P4X1 provenance and verified courier credits first. Frozen shipment amounts and backing allocations cannot be changed by a direct correction. The REDX snapshot reflects the new finance version. No deposit, gross increment, batch match or expense is created or revised by correcting a direct entry.
- A resolved case with revived work moves to `financial`. Only financial follow-up and explicit resolution are available. The separate reviewed REDX route retains its verification guards. No new inspection, stock movement, reservation, shipment or merchandise credit is created. Existing ancestor checks and active payment reviews guard closure. Paying the balance alone does not close the case.
- Replay remembers the bucket and deadline in effect just before each recorded refund, including the 48-hour clock after inspection and approval and immediate cancellation tasks. Reversal restores that deadline even if overdue. Ambiguous surplus sources, conflicting clocks within one bucket or attempts to absorb a revived refund into a later debt require review. No new deadline or commercial policy is inferred.
- A failed simulation is discarded. Only confirmed blocked evidence, its operation result and review outbox entry commit. Successful writes include the corresponding financial event, any report, task projection and REDX snapshot in the same transaction. Private guest status uses the existing allowlist plus a payment follow-up label. Proof, review notes and allocation identifiers stay out of the customer projection.

## Verification

| Independent example | Expected and observed |
| --- | --- |
| Total and direct receipt BDT 1,280, BDT 100 recorded in error | Total 1,280, net 1,180, due 100. A verified late receipt returns due to zero. |
| Replacement return, effective total BDT 160, receipts 1,160, refund recorded 1,000 but sent 900 | Net 260, refund due 100. The overdue child deadline survives. Parent, units and physical history stay intact. |

The focused correction and chained exchange set passed 8 tests and 230 assertions on MariaDB. It includes successive fractional and full reductions, cancellation, an already overdue child, original and grandchild obligations, an unrelated surplus, frozen in-flight backing, partial and pooled settlements, source conservation, a forged seal, immutable rows and downgrade refusal. Two independent PHP processes contend on the same last slice and against a receipt, refund and settlement. A failing outbox trigger proves rollback of operations, journal, financial events, reports, tasks and snapshots together. Passkey-authenticated HTTP covers consent, forgery, cross-order reuse, stale versions, exact retries, epoch revocation and private status.

The first checkpoint's hosted Foundation run 49667078204 exposed an outdated empty-history test fixture. It attempted to remove the after-sales schema with the new correction guard still present. The fixture now takes 023 down first and reinstalls it last. All migration guards remain active.

### Browser evidence

The synthetic bridge uses the existing disposable MariaDB fixture, virtual passkey and Edge Chromium. Run `application/tests/p4x1Studio.mjs` with `P4X2_WIDTH` set to 320 and 390 separately. It imports `p4x2Studio.mjs` for the correction journeys, then continues the accepted-replacement and chained exchange regressions. The browser example uses the existing BDT 600 scarf fixture with a BDT 520 earlier refund. Correcting the child refund by BDT 100 leaves the same BDT 260 net and BDT 100 refund due as the independent BDT 1,000 PHP example.

Synthetic screenshots are excluded from Git under `local-only/p4x2/`. The receipt, blocked, refund, financial and customer captures show the before/after balances, single linked task workflow, closed physical controls and customer deadline. Full-height captures retain the tested width. Physical iPhone and Safari/WebKit qualification remain open.

The local pinned `dev/check.sh` passed on an isolated Linux copy with the pinned Compose image and MariaDB 11.4, PHP 8.4.28, Node v24.24.0 and npm 11.21.3. Composer validation, platform checks and audit, npm audit, Pint on 176 files, PHPStan, the deliberate assertion failure control, Vue type-checking, Vite build and migration cycle through 023 all passed.

| PHPUnit group | Tests | Assertions |
| --- | ---: | ---: |
| Empty order history | 1 | 9 |
| Studio upgrade | 1 | 14 |
| Populated financial upgrade | 1 | 76 |
| Main | 245 | 30,151 |
| **Total** | **248** | **30,250** |

Both mobile journeys passed at 320×640 and 390×844. The checks reject console and page errors, horizontal overflow and private fields on customer status. The initial 390px fixture timed out and an isolated retry lacked the local Edition II fonts. Repeating on the complete fixture passed with zero browser errors. The historical `studioCommerce.mjs payments` and `cases` runs passed separately using the loopback fixture. The latter now checks continued replacement eligibility after resolution and locates the exact order in the queue. SHA-256 comparison against the local pipeline copy found only the manual Studio regression script differed following selector fixes. That script is outside `dev/check.sh` and was exercised directly.

## Limits and next review

This is implementation evidence for independent ChatGPT review. No P4 exit acceptance, deployment, production data, spending or merge. Draft PR #10 stays open. Advanced promotions remain disabled by default. The P4X1 lineage bound of 16 and manual escalation for deeper histories are unchanged. P4F, P4G, integrated P4 exit, conditional BxGy guidance, P5/P6, AUD-01, catalogue and inventory reconciliation, rights clearance, hosting, security, backup and recovery exercises, real-device testing, performance and launch sign-off remain gated.
