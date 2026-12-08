# Transaction and inventory acceptance · 2026-12-08

Published parent `7a67b8e3b702cc7ab178f38969153998d16738ba` on `codex/finance-portal-reliability-20261208`. Host baseline `306d3848f79c0221d3af525a2effb8bcea522a31`; the parent added documentation only. Candidate code `8ca59063ccc527f16a7fd05a8e187d5497ab0744` on `codex/finance-transaction-inventory-20261208`. The three code commits each correspond to a workflow below.

## 1. Transaction entry, precision and search

- The normal Filament create and edit forms store exact two-place amounts and six-place rates. Choosing the synthetic foreign currency reads the stored rate 1.125678. Changing to the default currency sets the rate to 1.000000. A nonnumeric edit preserves the previous fields and audit history. Actual PostgreSQL search originally tried the nonexistent `accounts.name` column. The two relation columns now use `account_name`, and the test finds the row by memo, debit account and credit account.
- The existing transaction API rejects an unknown currency, malformed rate and invalid date. A valid API create uses the stored rate and an authorized edit persists 101.09 at 1.250001. The test confirms the original rate and actor in audit history. The API resource exposes amount and document facts. Exchange-rate checks use the persisted transaction because its existing response schema omits the rate.
- Entry and editing preserve both account balances and create zero journals. This is evidence for the ledger-unposted entry workflow. The legacy transaction row's `status` is separate from journal posting state. Conversion checks use the fixture's persisted pair and do not re-evaluate FX policy or call a provider.

## 2. Native inventory, open-period COGS and stock value

Create a synthetic item in the staff inventory resource, record two purchases of two units at 4.06 and 6.08 on consecutive dates, and verify four units at a weighted average of 5.07. Post a separate synthetic inventory opening of 20.28 against equity to provide the independent GL starting value. The purchase action creates layers and stock quantity only. The opening is an explicit fixture journal created through existing journal posting.

| Established costing flow | First sale of two units | First sale remaining stock | Next sale of one unit | Closing stock / posted inventory GL | Total posted COGS |
| --- | ---: | ---: | ---: | ---: | ---: |
| FIFO | 8.12 | 2 units / 12.16 | 6.08 | 1 unit / 6.08 | 14.20 |
| Weighted average | 10.14 | 2 units / 10.14 | 5.07 | 1 unit / 5.07 | 15.21 |

The sale action prepares a balanced debit to COGS and credit to the inventory asset. The notification now describes the journal as prepared. The ledger changes only on posting. Reposting the first journal fails and preserves the original header, lines and all balances. An insufficient-stock action leaves quantities, layers and all journals unchanged before the first sale and after the second.

A separate catalog workflow creates an item, rejects a duplicate SKU, receives three units at 4.06, detects the reorder point and marks the item inactive. Creation now writes the persisted selected team after the ordinary Filament create authorization. Previously the newly created item was omitted from the selected team's inventory report. The inactive item leaves the active inventory and low-stock reports and retains quantity and layer evidence. That workflow creates no journals.

## 3. Modular purchase receipts and PostgreSQL stock contention

The normal purchase-order API creates a synthetic order for two lines and runs its existing approval and issue transitions. The receipt endpoint records a partial receipt and a final receipt. The supported inventory service uses each receipt reference as the opaque source reference for the corresponding bearing layer. Ordered and received bearing quantity both reach five at 7.23, value 36.15. A three-unit FIFO issue costs 21.69 and leaves two units worth 14.46 in the second layer. The test verifies both receipt references and the sale reference. The fixture links the two existing service steps explicitly. The purchase-order API does not post the inventory movement or a GL journal.

The service tests cover receipt before issue, an excessive quantity on the second line of a multi-line receipt, and repeated references. Excessive and duplicate receipts roll back both line and status changes. A duplicate inventory movement reference rolls back the added cost layer. Excessive issuance leaves the recorded stock and movements unchanged.

On disposable PostgreSQL, two ordinary three-unit issues contend for a four-unit layer at 6.11. The test observes the second database session waiting on the existing row lock. The first issue costs 18.33. The waiter then rejects the remaining quantity and rolls back its attempted layer changes. One unit worth 6.11 remains, and the persisted history contains one receipt and one issue. This result applies to modular FIFO cost-layer issuance. Native stock actions have no comparable verified contention or idempotency contract.

## Verification

PHP 8.5.13, Xdebug 3.5.3, Composer 2.11.3 and local disposable PostgreSQL 17.12. The new cases use synthetic fixtures and persisted test rates, with application provider requests blocked. The independent coverage verifier retains the existing app-line scope and 100% threshold.

```bash
XDEBUG_MODE=coverage php artisan test --compact \
  tests/Feature/{TransactionFormAcceptanceTest,InventoryUserWorkflowTest,InventoryReceivingAcceptanceTest}.php \
  --coverage-clover=/workspace/work/txn-inv-final-focus-clover.xml

XDEBUG_MODE=off php artisan test --compact \
  tests/Feature/{InventoryMovementTest,InventoryValuationTest,InventoryModuleTest,AccountingPurchaseOrdersTest,AccountingInventoryAccountingTest,FinancialApiDraftLifecycleTest,FinancialDraftActionsTest,LegacyJournalPostingHistoryTest}.php \
  tests/Feature/Api/{TransactionApiTest,TransactionCurrencyTest,PurchaseOrdersApiTest}.php \
  tests/Feature/Services/InventoryTenantScopingTest.php tests/Architecture

# Use the verified local finance_suite_test PostgreSQL database on port 55432.
XDEBUG_MODE=off php artisan test --compact tests/Postgres \
  tests/Feature/{TransactionFormAcceptanceTest,InventoryUserWorkflowTest,InventoryReceivingAcceptanceTest}.php

vendor/bin/pint --test
XDEBUG_MODE=off vendor/bin/phpstan analyse --memory-limit=1G --no-progress
composer check-platform-reqs --lock
composer validate --no-check-publish
git diff --check 7a67b8e3..8ca59063

# Fresh serial test run with DB_CONNECTION=sqlite and DB_DATABASE=:memory:.
XDEBUG_MODE=coverage php artisan test --compact --coverage --min=100 \
  --coverage-clover=/workspace/work/txn-inv-final-clover.xml \
  --log-junit=/workspace/work/txn-inv-final-junit.xml
php scripts/verify-host-coverage.php /workspace/work/txn-inv-final-clover.xml
```

| Check | Result |
| --- | --- |
| SQLite focused with Xdebug | 6 tests, 290 assertions, 49.85 s, exit 0. |
| SQLite adjacent and architecture | 88 tests, 1,109 assertions, 43.03 s, exit 0. |
| PostgreSQL focused and existing concurrency | 39 tests, 1,153 assertions, 142.80 s, exit 0. |
| Pint, PHPStan, Composer platform and validation, diff whitespace | All exit 0. |
| Chromium | 156.0.8078.79, exit 0 in 17 s. Signed-in transaction account search and cents edit, native purchase and quantity display, plus independent SQLite checks. |
| GitHub Actions | No push or pull-request runs for the measured code SHA. The existing event filters do not select this review branch. |

For the Chromium replay, use a fresh migrated SQLite fixture with temporary credentials and enable Inventory in that fixture using `php artisan module enable Inventory --no-interaction`. The existing module guard correctly denies the inventory screen when the fixture leaves Inventory disabled. Use the staff Transactions page to search for the credit account and change the amount to 112.37. Use Record purchase on the Inventory Items page for three units at 4.06. The database check found the updated amount, three units, one layer and zero journals.

The optional `route:list` check stops while reflecting the existing Xero webhook binding in `routes/api.php`, whose controller class is absent. The webhook was outside this checkpoint. The ordinary tested API routes and Filament workflows ran independently.

## Comparable serial host coverage

The archived baseline and fresh candidate use PHP 8.5.13/Xdebug 3.5.3 and the same app-line Clover scope. Modular package code lies outside that existing host scope. Its functional results are recorded above.

| Revision | Tests | Assertions | Failures | Errors | Skips | Covered / executable | Coverage | Uncovered |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Baseline `306d3848` | 2,584 | 12,920 | 0 | 0 | 0 | 15,604 / 16,892 | 92.3751% | 1,288 |
| Candidate `8ca59063` | 2,588 | 13,128 | 0 | 0 | 0 | 15,635 / 16,898 | 92.5257% | 1,263 |

The candidate adds 31 covered lines and 6 executable lines, with 25 fewer uncovered lines. JUnit elapsed time was 1,926.64 s and the runner took 1,947 s at the shell. Artisan reported 1,938.67 s. The coverage runner with `--min=100` exited 1. The independent Clover verifier exited 1. The 100% host gate failed.

| Area | Baseline covered / executable | Candidate covered / executable | Absolute change in uncovered lines |
| --- | ---: | ---: | ---: |
| Transaction Filament | 106/119 | 119/119 | -13 |
| Transaction model | 19/36 | 31/36 | -12 |
| Transaction API and resource | 42/42 | 42/42 | +0 |
| Native inventory Filament | 117/117 | 123/123 | +0 |
| Native inventory models | 9/9 | 9/9 | +0 |
| Native inventory services | 105/127 | 105/127 | +0 |
| Native journal models | 211/217 | 211/217 | +0 |

## Verdict and next work

**Synthetic acceptance demo ready** for the verified transaction, inventory and purchase-receipt workflows. **Production V1 NO-GO** under the [existing accounting gate matrix](FINANCE-V1-RELEASE-CANDIDATE-20261208.md#unified-accounting-gates) and [accountant decision sheet](FINANCE-V1-COVERAGE-DEBT-20261208.md#accountant-decision-sheet).

Next unblocked checkpoint is an existing period-close denial and reopen/retry check against a prepared native COGS journal. Compare the saved draft, stock quantities, layers and posted balances before denial and after the approved path. The separate native purchase and sale actions still need a policy-approved source identity and retry/atomicity contract before claiming duplicate-safe concurrent movements or automatic receipt-to-GL integration. Returns, negative stock and adjustments require the existing owner/accountant decisions. The uncalled legacy inventory helpers remain in the coverage scope and account for the five uncovered transaction model lines and 22 uncovered inventory service lines. The transaction table amount still uses its existing USD presentation. A separate display check should use the persisted document currency and cover unknown legacy currency explicitly.
