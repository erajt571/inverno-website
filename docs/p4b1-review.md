# P4B1 review guide

The scope is the original parcel. Order history retains the P3 handover and tracking records. The latest verified outcome is a separate axis. Dispatched orders without an outcome remain on the delivery list, including historical parcels. No outcome changes sellable stock.

## Owner workflow

1. Open **Check deliveries** in Studio. All accepted is the default. Verify the actual date in Dhaka. For partial or failed delivery check the quantities, including anything missing. The remainder is returning. Confirm the agreed delivery charge and revised terms. Failure defaults to no charge in the form. The server requires an explicit fee and agreement for exceptions.
2. Verify the courier's gross amount separately. An empty field leaves the amount unknown. Enter zero only when verified. A correction replaces the reported total and books only its difference. Withdrawing incorrect verification returns it to unknown. Bank settlements have no role here.
3. Use Payments for a verified late direct receipt, correction of a prior direct payment or refund, or a manual refund already sent. Check the history before repeating a real transfer after interruption. Retry a lost response with the same on-screen action. If the tab closed, review saved records first.

## Integrity and review boundaries

- Each verified fact has one operation, one financial entry and one immutable parcel report. Separate saves let either fact arrive first. The order lock precedes the financial stream and reports after owner authorization. The payment version advances with outcomes and collections too. Immutable order, parcel and receipt links, matching report constraints and replay protect the original handover.
- The reported date is a Dhaka calendar day. Audit timestamps are UTC. All lines must be present once in sealed order. Gross v1 has uniform per-unit allocations within each line. Future net pricing needs its own unit attribution. Changes append the previous report link, agreed terms, accepted line amounts and obligation delta.
- The ledger releases the last active parcel assignment before reassignment. Existing refund slices stay spent. A customer refund consumes only verified unassigned surplus. Reversing a refund restores only its remaining slices. Gross corrections decrease only unrefunded courier sources, newest first. Historical gross amounts are successive totals and must never be summed. A later settlement reader needs the active collection chain and its adjustment slices.
- The queue retains unverified outcomes, unresolved quantities, unknown collections, balances and differences from expected gross. Refunds have a separate due queue. The initial receipt stays historical. Guest status shows current customer amounts and verification state without private report details.
- No return inspection, stock increase, replacement, case deadline, settlement or automatic movement of money. Missing and returning units remain pending for P4B2. Changes to a verified outcome are corrections of shipment facts, never a substitute for after-sales returns.

## Upgrade and tests

Use the existing offline backup, restore and writer shutdown process. Migration 014 contains frozen P3 replay. Migration 015 compares pinned MariaDB definitions, keeps financial operation uniqueness and the old pre-dispatch guard, installs immutable report guards and atomically replaces the insert trigger. Retry interrupted DDL only against a verified matching schema. Conflicting definitions, missing P4A guards or delivered history on rollback require reconciliation. No target-host qualification is implied.

The isolated upgrade groups in `dev/test.sh` precede ordinary synthetic tests. DeliveryTest, WorkflowTest and StorefrontCommerceTest cover amounts, linked corrections, races and private status. On a clean isolated P3F loopback commerce fixture with public/index.php and the current build, run `node application/tests/studioCommerce.mjs deliveries`. The scenario consumes three synthetic pieces. Keep masked screenshots outside Git.
