# Finance Suite: native inventory movement controls

**Review baseline:** route readiness commit `42b5f356547b50bcdb226385229cb1ae700c5cbc`. This checkpoint is limited to the native Assets → Inventory Items purchase and sale actions and the movement service they use. No deployment, real posting, provider writes, or database migration.

## What changed

- **Closed books:** the service reads the persisted workspace cutoff and checks the movement date before changing stock. A date strictly before the cutoff is refused; the cutoff date itself remains open, matching the existing journal rule. The UI reports the refusal; it never claims a successful movement after refusal.
- **Workspace roles:** the user must be an owner, admin or accountant for the persisted selected workspace under the existing access helper. The Filament action additionally requires the panel workspace to match. Viewer actions are hidden and the service independently refuses writes. Account lookup for the sale uses active, same-workspace expense and asset accounts; it does not rely on the form dropdown alone.
- **Atomic stock changes:** the service locks and re-reads the workspace and item inside the transaction. A stale quantity is refused against current stock. FIFO/LIFO sales with insufficient recorded cost layers are refused rather than silently understating costs. Cost layers, stock and the COGS draft roll back if journal preparation fails. Draft pricing and manual posting policy remain separate; a successful sale never automatically posts COGS.
- **Basic validation:** positive whole quantities and nonnegative finite purchase costs are required; inactive inventory cannot move through these actions.

## Evidence and limits

Three original regression cases failed on the baseline (closed purchase accepted, cross-workspace request not rejected, and stock changed on simulated journal failure). The six resulting regression cases exercise refusal paths and successful same-date/authorized movement, including Livewire calls and a persisted accountant. In the cutoff fixture a 2-unit sale at 4.06 records an 8.12 COGS draft, leaves 3 units, and does not change posted account balances. The rollback regression forces a local journal preparation failure after stock processing and then verifies unchanged stock, cost layer and journal count.

This does not change catalogue create/edit/delete policy, receipt and issue modules outside the native actions, historical records, average-cost accounting rules, or approval and posting rules. Sequential stale inventory is exercised by the native regression. The separate PostgreSQL issue-concurrency test, if reported below, covers the existing accounting inventory issue module, not the native Filament actions. Protected staging and real accountant review remain outstanding.

For the next catalogue review, verify that create/edit/delete use the same persisted write roles. Decide how an authorized opening balance or correction should be recorded before removing the catalogue quantity field. The movement controls in this patch must not be interpreted as evidence for separate catalogue forms.

## Verification runs

- PostgreSQL 17.12, disposable localhost fixture: **13 tests, 745 assertions**, no failures/errors/skips. Includes the native controls, journal cutoff, native user workflow, two logical restores, and the separate inventory-issue concurrency test. The joined restore measured 1.627 seconds with 11 table digests and matching reports, not a production SLA.
- PHPStan on the three changed runtime files and Pint on all changed PHP files passed. Module validation, Foundation doctor, and route enumeration also passed in the test checkout.
- Exact final full SQLite host suite: **2,623 tests / 14,379 assertions**, zero failures, errors or skips (333.27 seconds wall time). Host line coverage: **15,914 / 17,114 = 92.9882%** (1,200 uncovered); the existing 100% release gate remains unmet. Compared with the previous checkpoint, 51 more lines were covered and 52 more lines were executable. This is test coverage, not product readiness.
