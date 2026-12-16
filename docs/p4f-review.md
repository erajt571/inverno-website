# P4F independent review and correction record

## Verdict on the submitted slice

**Changes required at 7ef6f54.** I compared Claude's 715aca8, 855ddc2 and 7ef6f54 with accepted P4X2 1b358d2 on Draft PR #10. The contract is the seven-file context snapshot ffc4fd96f5b8eb59a81c27756119ce6a7847d46d, especially planning P4F, S01, S09, S11 and the P4 erratum. The independent part covers Claude's work. My subsequent changes require independent integrated exit review. Exact local and hosted results belong in development.md.

## What held up

- Delivery and CaseBook reuse the accepted line nets and the credit attached to each finalized source. A requested or approved case without final inspection and finalization has no recognized credit. Returning refused units has no second merchandise credit. Original delivery fees survive a return. An approved standalone return charge enters on finalization. A replacement's own charge enters at its outcome, using the actual outcome fee, never both the provisional and final fee. Released replacements earn nothing.
- An exchanged Tk1,200 item with a Tk1,000 substitute and Tk80 on each parcel gives Tk0 net merchandise after the first credit and before replacement acceptance. After acceptance it gives Tk1,000 net plus Tk160 in fees. A finalized return of the substitute leaves just Tk160. X2 payment corrections can reopen financial work without changing those facts. The same applies to direct payment corrections on Tk1,200 plus Tk80. No changes to event bytes, allocation versions, deadlines, stock or cap accounting.
- Event time is UTC recording time converted to inclusive Dhaka days, independent of cohort and reported outcome day. Tk1,200 accepted and Tk400 credited later give +1,200 and −400 in the respective periods. The actual refund and REDX collection are separate. D4's Tk2,399 partial acceptance less Tk1,199 allocated original credit leaves Tk1,200.
- The owner guard, operation retry, passkey freshness for business CSV, private caching, quoted formula-safe cells and disabled impression collection were appropriate. A single owner has one shared reminder read state. No transport, visitor capture or new credentials are required.

## Defects and corrective scope

| Submitted behavior | Correction and independent expectation |
| --- | --- |
| Cash exports filtered to dispatched orders | Include actual advances and cancelled refunds. Tk100 paid, Tk100 refunded and a one-poisha refund correction remain three distinct movements. Separate direct receipt corrections from refund corrections. |
| Added the new gross on every collection and skipped case collections | Sum signed verified receipt slices. 88,000 then 129,000 then 128,999 contributes 128,999 poisha. A same-SKU replacement collecting Tk80 after Tk1,280 contributes Tk1,360 combined. |
| A positive money delta counted as a new parcel | Use accepted quantities before deducting later returns. A fully discounted parcel counts, a quantity correction within acceptance does not count twice. Count a distinct order once per period with net acceptance activity, including signed reversals of false outcomes. |
| Missing current balances, stock, REDX, outcome and Home statistics | Current queues and verified ledger replay provide snapshots. Bank and cost changes are store-wide because batches can pool channels. A Tk900 receipt linked to a Tk120 cost reports Tk120 once. Absent cost information remains unknown. Open, blocked and reviewed discrepancies stay distinct. |
| Exports could follow unapplied filters, and marking seen attempted navigation while busy | Pin the displayed range and source for exports, refresh after acknowledgement, reject stale fingerprints and include stock revisions. Keep operational queues visible if a financial integrity conflict prevents Home totals. |

The owner newly authorized prospective rates. Studio writes whole-taka fees through the existing singleton order policy, with exclusive locking against shared quote and edit reads, owner epoch, operation identity, stale version checks and immutable before/after evidence. No live policy is seeded. The existing exact district/area map and default Tk80/Tk120 remain. A Tk1,190 item agreed at Tk80 stays Tk1,270 even if a new synthetic quote becomes Tk1,285. Existing legal terms must be rate-neutral or reconciled before any live fee change.

## Verification and limits

Use the pinned check script with an empty synthetic database. The additional browser suite runs via tests/p4x1Studio.mjs with P4F_WIDTH set to 320, 390 or 1366, the isolated CLI bridge and a virtual platform passkey. It resets only the disposable test database. Local screenshots remain outside Git. The test changes a synthetic rate, exercises keyboard acknowledgement and error focus, checks queue links and overflow, and inspects both downloaded CSVs.

Reports scan event-bearing orders in chunks of 100, page the activity list by 20 and limit date windows to 366 days. Current debt may require additional open-order replay. Ranking and CSV still materialize results in memory. Local synthetic timings do not qualify a production host. Handovers are shown oldest first with their recorded times. The proposed delivery windows are unverified, so no missed customer promise is inferred. Settlement overdue uses the existing configurable REDX days. Physical device, legal terms, recovery, host, media rights and integrated P4 acceptance remain separate gates.
