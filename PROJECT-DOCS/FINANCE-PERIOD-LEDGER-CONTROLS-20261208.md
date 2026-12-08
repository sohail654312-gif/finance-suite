# Period and ledger controls · 2026-12-08

Published parent `7a3af7723b304c56927f2743dff9700abc1b9243` on `codex/finance-transaction-inventory-20261208`. Baseline measured code `8ca59063ccc527f16a7fd05a8e187d5497ab0744`. This checkpoint measured `49a4d5b71d6a23862eda34f78021c244acc89445` on `codex/finance-period-ledger-controls-20261208`. The prior parent and this checkpoint's evidence commit each add documentation after the corresponding measured code.

## Native COGS cutoff and same-draft retry

1. In the synthetic workspace, receive three FIFO units at PKR 7.23 and post a separate opening inventory/equity journal for PKR 21.69 on November 27. Use Record sale for two units on November 28. The existing action keeps one unit at PKR 7.23 and prepares an unposted PKR 14.46 COGS debit and inventory credit.
2. Set the native fixture's existing `books_locked_before` to November 29 after the preparation. Use Post from Journal Entries. The November 28 entry is refused. Compare the exact persisted header, lines, stock item, cost layer, audit rows and posted balances before and after. The trial balance still has inventory debit 21.69 and COGS debit 0.00. The P&L is unchanged.
3. Clear the cutoff in the disposable fixture, then repeat Post on the original draft. The same journal posts for November 28 and retains its recorder and posted timestamp. Inventory and posted inventory GL both equal 7.23. COGS is 14.46, opening equity is 21.69, and P&L net income is −14.46. Debits and credits total 21.69 per side. Inventory residual is 0.00. The repeat action is hidden after posting, and the public posting service rejects a subsequent retry. Posted originals, stock and audit rows are unchanged on the retry.

The native journal workflow retains its header and posting timestamp. It emits no native period-reopen audit event. The native cutoff has no supported role-checked reopen action or reason/actor record. Clearing a synthetic cutoff verifies posting retry under open books. An accountant must approve a native reopening contract covering the eligible actor, prior and new cutoff, required reason, durable evidence, and any independent approval requirement before the operator workflow can be accepted.

The existing modular year-end acceptance reran through the Periods API. A viewer with the period-write ability and an unrelated workspace each receive 403, and a missing reason receives 422 with unchanged evidence. The eligible accountant reopens the soft-closed period and the API retains the actor, reason and transition history. The existing correction posts once, reclose succeeds, and a locked hard-close still denies reopening. These are modular book controls.

## Transaction document currency

The staff table uses the stored currency relation and the configured number locale, keeping two decimals. The tests render PKR 1,234.56 and EUR 2,345.67 in a German locale and show 3.456,78 with a neutral unknown-currency label on a legacy row. Foreign currency stays EUR despite a PKR base and a stored rate of 1.125678. There are no new journal or audit rows, and amounts and rates remain unchanged after display. The ordinary transaction API still returns decimal string 2345.67. The edit/view form keeps its separate persisted currency and amount fields. The transaction bulk action declares no exporter, so this checkpoint establishes API and report values and leaves export unavailable.

## Independent journal and bank coverage

- Journal review UI. A closed-period submission now reports the refusal through its existing notification. The transaction rolls back the attempted approval request and its steps and leaves the prepared draft and both balances unchanged. The existing policy-free reversal now also verifies that the review action explains the lack of a rule without preparing a compensating journal. Existing supported immediate reversal succeeds. The COGS scenario covers the table's separate posting refusal and atomic account rollback.
- Bank import. Accepted OFX uploads now retain a canonical `.ofx` suffix on a generated transient filename. The action preserves the existing MIME validation. Malformed OFX records an in-app failure linked to the statement and removes the temporary file. Prior imported rows, transaction audit, the bank balance, the statement and the journal count are unchanged. Corrected OFX imports one unreconciled 5.32 row dated November 19, keeps its actor in the transaction audit, and leaves bank and journal balances untouched.
- Route enumeration. `php artisan route:list --path=app/transactions --no-interaction` terminates while reflecting the existing missing `App\Http\Controllers\Api\XeroWebhookController` binding in `routes/api.php`. The existing binding and provider access were left untouched. The ordinary tested application routes ran.

## Verification

PHP 8.5.13, Xdebug 3.5.3, Composer 2.11.3, and verified local disposable PostgreSQL 17.12. The command examples assume testing configuration and the stated disposable database. The serial command used SQLite memory and local failing proxies for external HTTP.

```bash
XDEBUG_MODE=coverage php artisan test --compact \
  tests/Feature/{CogsPeriodControlTest,TransactionCurrencyDisplayTest,BankCsvUserWorkflowTest,YearEndAcceptanceTest}.php \
  tests/Feature/Api/AccountingPeriodsApiTest.php tests/Feature/Approval/AdjustingJournalReversalApprovalTest.php \
  --coverage-clover=/workspace/work/period-ledger-focus-clover.xml

XDEBUG_MODE=off php artisan test --compact tests/Architecture \
  tests/Feature/{BankLedgerReconciliationTest,BankStatementReconciliationTest,BankStatementResourceIntegrityTest,FinancialReportConsistencyTest,ReportingCurrencyTest,LegacyJournalPostingHistoryTest,InventoryUserWorkflowTest,TransactionFormAcceptanceTest,NativePayablePostingTest}.php

# Use finance_suite_test on PostgreSQL loopback port 55432.
XDEBUG_MODE=off php artisan test --compact tests/Postgres \
  tests/Feature/{CogsPeriodControlTest,TransactionCurrencyDisplayTest,YearEndAcceptanceTest}.php \
  tests/Feature/Api/AccountingPeriodsApiTest.php tests/Feature/Approval/AdjustingJournalReversalApprovalTest.php
XDEBUG_MODE=off php artisan test --compact tests/Feature/BankCsvUserWorkflowTest.php --filter='records an in-app failure'

vendor/bin/pint --test
XDEBUG_MODE=off vendor/bin/phpstan analyse --memory-limit=1G --no-progress
composer check-platform-reqs --lock
composer validate --no-check-publish
git diff --check 7a3af772..49a4d5b7

# Use disposable SQLite memory for the serial host measurement.
XDEBUG_MODE=coverage php artisan test --compact --coverage --min=100 \
  --coverage-clover=/workspace/work/period-ledger-final-clover.xml \
  --log-junit=/workspace/work/period-ledger-final-junit.xml
php scripts/verify-host-coverage.php /workspace/work/period-ledger-final-clover.xml
```

| Check | Result |
| --- | --- |
| SQLite focused with Xdebug | 20 tests, 480 assertions, 45.29 s, exit 0. |
| SQLite adjacent and architecture | 138 tests, 1,677 assertions, 55.14 s, exit 0. |
| PostgreSQL focused and acceptance/concurrency | 47 tests, 1,261 assertions, 115.44 s, exit 0. |
| PostgreSQL OFX action separately | 1 test, 33 assertions, 4.64 s, exit 0. |
| Pint, PHPStan, Composer platform and validation, Git whitespace | All exit 0. |
| Isolated Chromium | Chromium 156.0.8078.79, exit 0 in 13 s. Signed-in PKR, EUR and legacy amount display, the read-only EUR view fields, journal confirmation and cutoff refusal. Independent SQLite reads verified unchanged amounts, rates, draft and stock. |
| GitHub Actions | No push or pull-request runs on the exact measured code. The workflow filters do not select this isolated branch. |

For browser replay, open the ordinary staff Transactions list after signing into the synthetic workspace and check the three labeled amounts. Open View on the EUR row and check that it shows the original 2345.67 and EUR. Use Post on the prepared COGS draft in Journal Entries and confirm. The locked fixture presents the refusal and retains one draft and one remaining stock unit. Remove the disposable browser database after checking the persisted amounts and journal state.

## Comparable serial host coverage

The archived baseline and fresh candidate use PHP 8.5.13/Xdebug 3.5.3 and the same app-line Clover scope. The existing host denominator excludes modular package files. Their acceptance results appear above.

| Revision | Tests | Assertions | Failures | Errors | Skips | Covered / executable | Coverage | Uncovered |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Baseline `8ca59063` | 2,588 | 13,128 | 0 | 0 | 0 | 15,635 / 16,898 | 92.5257% | 1,263 |
| Candidate `49a4d5b7` | 2,592 | 13,254 | 0 | 0 | 0 | 15,671 / 16,915 | 92.6456% | 1,244 |

The changes are +36 covered lines and +17 executable lines, with 19 fewer uncovered lines. JUnit recorded 1,925.18 s and the runner took 1,946 s at the shell. Artisan reported 1,936.67 s. The coverage runner with `--min=100` exited 1. The independent Clover verifier exited 1. The 100% host gate failed.

| Area | Baseline covered / executable | Candidate covered / executable | Absolute change in uncovered lines |
| --- | ---: | ---: | ---: |
| Journal Filament | 267/280 | 278/280 | -11 |
| Journal models and approval service | 369/381 | 369/381 | +0 |
| Bank statement Filament and import service | 305/318 | 323/328 | -8 |
| Transaction Filament | 119/119 | 126/126 | +0 |
| Native ledger and statement services | 319/325 | 319/325 | +0 |
| Native inventory paths | 228/250 | 228/250 | +0 |

## Checklist and verdict

The [18 accounting gates and 32 lifecycle stages](FINANCE-V1-RELEASE-CANDIDATE-20261208.md#unified-accounting-gates) record these observations in the affected rows. The 18 gates have 8 verified, 6 partial and 4 blocked. The 32 stages have 19 verified, 7 partial, 4 blocked and 2 not run. The technical checks supply row evidence without changing acceptance criteria or blocked statuses.

**Synthetic DEMO ready** for native cutoff refusal, open-fixture COGS retry, transaction currency display and the existing modular reopen workflow. **Production NO-GO** under the unchanged host coverage gate and current accounting and sign-off decisions.

The [accountant decision sheet](FINANCE-V1-COVERAGE-DEBT-20261208.md#accountant-decision-sheet) remains applicable. Pending decisions include native period reopen/close authority and independent sign-off, native AP correction identity and allocations, credits and input tax, bank overlap and signing, inventory movement atomicity and source linkage, asset and year-end posting, and authoritative FX treatment. Next safe task is a native supplier-payment posting regression. Use the existing independently approved synthetic payment, apply a fixture cutoff before posting, and verify that denial preserves the approved evidence and AP allocations. Restore the open test fixture and check one balanced journal and one settlement through the existing post action. Keep native operator reopening out of that test until its contract is approved.
