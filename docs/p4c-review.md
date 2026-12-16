# P4C · Manual REDX settlements

Review the changes after P4B2 `86b30ac` on draft PR #10. Use isolated synthetic fixtures. No courier access, bank connection, transfers, statement imports or production activation are involved.

## Studio walkthrough

1. Open **Payments → REDX settlements**. Select the original or replacement parcels, enter the actual bank receipt and add confirmed aggregate deductions if known. Save without selecting parcels for an unmatched deposit. The date defaults to today in Dhaka. Optional references are encrypted. Check existing records before entering a deposit again, especially after closing a tab. **Retry safely** repeats the same request while the page remains open.
2. For ৳1,000 + ৳1,200 + ৳800 gross and ৳2,700 received, the difference is ৳300. No fee is booked. A selection alone leaves the receipt unallocated and the full gross open. **Review batch** can acknowledge the difference or explicitly estimate charges. Neither clears the balance. Entering ৳300 of verified deductions on that same batch matches the pool if the selected gross remains available. The system does not invent per-order expenses.
3. For a partial payout against ৳1,000 gross, choose **Partial payout**, cover ৳650 and enter ৳600 received with ৳50 verified deductions. The remaining ৳350 retains its age. Record a later deposit separately. If only part of a deposit is attributable, specify the bank amount to apply. The unused amount stays visible on that batch. Positive documented adjustments add to the deposit, negative ones reduce it.
4. Under **Parcel review**, include zero or fully covered parcels to record a failed-delivery or return expense. Maintain one actual total per type and parcel. Link that cost once when deducted by REDX. Exclude it from the aggregate deductions field. Unlink before correcting the cost. Neither the cost nor the batch changes customer balances or stock.
5. Review unknown collections on their order. A verified zero is distinct. The default reminder is seven days from the oldest outstanding verification, or the Dhaka outcome date for expected but unverified COD. Change the interval in **Parcel review**. Home links overdue and blocked parcels. Payments also shows unmatched deposits and differences before any reminder.

## Corrections and evidence

- Batch revisions release the prior allocation before validating a replacement. Deselect all to reopen a match while retaining the deposit. A bank amount or date change requires explicit confirmation. Earlier records remain in the journal. Use a new receipt only for a different transfer.
- For a corrected courier total use **Parcel review → Gross, costs & corrections**. Check actual evidence first. A reviewed correction changes customer receipts by the verified difference and can reopen case work. Affected pooled matches reopen in full because the bank statement may give no safe split. Recheck and rematch them. The original booking, inspection, stock and completed transfers remain intact.
- If a completed refund has consumed a source, or withdrawing original verification would invalidate dependent cases, the proposed evidence remains blocked and visible. Check the order and actual transfers. Retry a supportable correction or explicitly reconfirm the existing evidence if the proposal was wrong. Never reverse an actual payment just to close a task.
- A reviewed correction uses the order and financial versions, prior collection entry, settlement version and owner epoch. The ledger replays original and case shipments by order and handover entry, including the active increments before customer refunds. Case event amounts describe obligations. The root report gross describes the original parcel. Neither supplies replacement cash.
- Settlement writes serialize through the operation and owner locks, sorted selected order headers, financial streams and ordered journal. Revisions use a shared journal version. Another saved settlement may require refreshing the page. Reference reuse within the same record type is checked. Independent manual entries without a shared identifier still require owner verification.

## Upgrade and checks

Use a verified backup and stop writers. Migration 017 adds immutable journal and shipment projection tables without rewriting earlier events. Resume matching partial DDL offline. Investigate unexpected definitions or triggers. A downgrade refuses settlement history. Pre-017 reports without snapshots use ledger replay. Measure full-history journal and queue reads with realistic volumes before host qualification.

Use the isolated finance upgrade group and focused SettlementTest, AfterSalesTest and WorkflowTest cases. Follow the [P3F loopback fixture](p3f-review.md) with a clean catalogue, current build and the existing test-only router. Run `node application/tests/studioCommerce.mjs settlements` then append `reopened` on that same fixture for the prior-entry and partial-match check. Masked captures stay local. The optional `shipped` argument resumes from a single synthetic verified ৳1,080 shipment before the first deposit.

Independent review is required before P4D. Accepted replacement units returned later and remaining resolved-case receipt or refund corrections outside these bounded collection changes stay on the P4 exit list. Physical device, legal, host, restore, business data and launch gates remain open.
