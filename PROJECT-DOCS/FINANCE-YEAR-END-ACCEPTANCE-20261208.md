# Two-year PKR close acceptance

Checkpoint 9 starts from `0122a6073049eaae383326c05290118db3e468a9`. This document updates the affected rows of the [18-gate and 32-stage mission matrix](FINANCE-V1-MISSION-EVIDENCE-20261208.md). Other rows retain their earlier dispositions. Each PASS here is scoped to the tested book and interface.

## Reproduce the walkthrough

Use the locked dependencies and PHP 8.5 on a disposable Cloud checkout. The SQLite suite provisions its own database and three synthetic access cases. The PostgreSQL variant runs the identical fixture and retains its rows for restore. Verify the local cluster and database before running the PostgreSQL command because it migrates that database from scratch.

```bash
APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL= \
  vendor/bin/pest --compact tests/Feature/YearEndAcceptanceTest.php

APP_ENV=testing DB_CONNECTION=pgsql DB_DATABASE=finance_suite_test DB_URL= \
  DB_HOST=127.0.0.1 DB_PORT=55432 DB_USERNAME=finance_test \
  vendor/bin/pest --compact tests/Postgres/YearEndAcceptancePostgresTest.php
```

1. Create the synthetic PKR entity and book, calendars for 2026 and 2027, an open annual period in each fiscal year, and the eight-account chart. Post PKR 10,000.00 to Cash and Capital. The January 1 trial balance includes both opening lines on that date.
2. Acquire and capitalize equipment for PKR 1,200.12. Post the equipment and cash journal with the asset's source ID. Tie the register book's ID and acquisition cost to the GL book. Record the existing straight-line schedule over 12 months. December calculates PKR 100.01. Post the depreciation journal with the run's source ID, record that posted journal reference against the run, and check that repeats retain one run and one reference.
3. Post PKR 600.25 revenue, PKR 125.10 operating expense, and a PKR 25.05 accrual. Soft-close 2026 through the Periods API using the accountant's synthetic token. Attempt a dated correction while closed and verify that it stays draft. A viewer with the same period-write token ability and an unrelated workspace are denied. The accountant must provide a reason to reopen.
4. Reopen with the reason and date stored in the period's evidence, post a separate PKR 5.02 expense correction, and reclose. Recheck the original posted sale and lines against their persisted originals. Hard-close and lock the period. A duplicate lock preserves the existing row and evidence. The hard-closed period rejects reopening through the ordinary transition API.
5. Compare December 31 to January 1 in the same book. The opening trial balance and reported equity agree without posting a second opening journal. Reverse the PKR 25.05 accrual on January 2 using the original journal ID, then post PKR 80.13 revenue on January 3. The original accrual keeps its posted timestamp and lines, and the reversal retains the original ID. A repeat reversal is denied.
6. Capture the year-end register with opening account balances and exact references to the opening journal, periods, asset, depreciation, accrual, and reversal. Lock it with the accountant's actor and date. A stale caller cannot add an adjustment or lock again. Submit the linked audit request and verify the stored reference IDs, submission timestamp, and duplicate denial. The register's adjustment subtotal is PKR −25.05000000. The GL report's retained earnings are PKR 345.07 at December close. These figures measure different records.

| As of | Trial debits | Trial credits | Assets | Liabilities | GL reported retained earnings |
| --- | ---: | ---: | ---: | ---: | ---: |
| 2026-12-31 | 12,055.55 | 12,055.55 | 10,370.12 | 25.05 | 345.07 |
| 2027-01-01 | 12,055.55 | 12,055.55 | 10,370.12 | 25.05 | 345.07 |
| 2027-01-03 | 12,160.73 | 12,160.73 | 10,450.25 | 0.00 | 450.25 |

All amounts are PKR. Exact 2026 P&L shows revenue 600.25 and expenses 255.18. January 1 P&L is zero. January 3 P&L is 105.18, including the reversal effect. The fixture verifies nine journals, exact trial turnover and a zero balance-sheet check.

The supported workflow uses explicitly posted GL journals tied to the same asset, run, and accrual records. The fixed-asset book records acquisition cost and the GL carries a net equipment value of PKR 1,100.11. The application does not propagate that GL depreciation into the fixed-asset book automatically. The year-end register and period lock record workflow state and audit references. An authorized nominal-account closing journal, fiscal-calendar finalization, automatic asset NBV posting, and accountant sign-off remain blocked pending an approved contract. January openings in this fixture are carried balances within the same book.

## Release checklist and measured checks

| Requirement | Evidence and result | Commit or code anchor | Next action |
| --- | --- | --- | --- |
| Two-year ledger and audit walkthrough | PASS on SQLite, 168 assertions in the integrated scenario. PASS on PostgreSQL, 172 assertions including the database guard. | `f3cbb16e` | Replay on the next code candidate. |
| Focused periods, assets, audit and reports | PASS, 28 tests and 342 assertions. Includes the native module APIs and presentation tests. | `f3cbb16e` | Keep the focused regressions with any change to the close workflow. |
| Chart regressions | PASS, 7 tests and 192 assertions, including the integrated fixture. | `81c09549` | Extend supported chart check to additional tree operations. |
| PostgreSQL races | PASS, 2 tests and 17 assertions. A waiting second connection is rejected after a duplicate depreciation run and after a competing account reparent would create a cycle. | `81c09549` | Retest the same locks on the next candidate. |
| Isolated PostgreSQL suite | PASS. 30 tests and 614 assertions on PostgreSQL 17.12, including the integrated fixture and concurrent guards. | `81c09549` | Repeat for the next ledger candidate. |
| Restore populated year-end records | PASS. `pg_dump --format=custom` and `pg_restore --exit-on-error` into a fresh disposable local database. Compared exact row counts and ordered row-JSON hashes for 14 populated tables. The restored period transitions, audit request, depreciation journal and accrual reversal were joined to the same book before independently recomputing every row of the table above. | `f3cbb16e` | Repeat if persisted evidence changes. |
| Static checks | PASS. `vendor/bin/pint --test`, `vendor/bin/phpstan analyse --no-progress --memory-limit=1G`, `composer validate --strict`, locked platform requirements. | `81c09549` | Repeat on the final code candidate. |
| Browser smoke | PASS. Chromium signed in to the local synthetic Dashboard. The scoped January opening report returned assets 10,370.12, retained earnings 345.07, and zero balance difference. A separate foreign token received 404. The close actions were exercised as HTTP API tests. | `81c09549` | Exercise a year-end authoring UI if one becomes part of the supported ledger path. |
| Serial host suite and coverage | FAIL on the single serial run. 2,547 tests, 2,546 passed, 12,123 assertions, one architecture error, zero assertion failures and skips. Runner exit 2 after 30m 18s including verification. Independent gate exit 1 at 15,010/16,587 (90.4926%), with 1,577 uncovered. | `81c09549` | Repeat the full command on the repaired source before release. |
| Module-boundary repair | PASS. The period API now delegates ownership lookup to its declared Periods dependency. SQLite architecture and affected workflow recheck passed 22 tests and 932 assertions. PostgreSQL integrated and race recheck passed 3 tests and 189 assertions. Pint and PHPStan passed. | `6dab3822` | Run the full host suite against this repaired source for release acceptance. |
| Accountant sign-off and production release | BLOCKED. The owner and accountant need to settle the record-linked closing, reopening approval and register posting contracts. The 100% coverage gate remains mandatory. | `81c09549` | Resolve the contracts and complete the unchanged gate. |

Run the candidate full suite once with the same coverage scope as the parent.

```bash
APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL= XDEBUG_MODE=coverage \
  php artisan test --compact --coverage --min=100 --coverage-clover=coverage.xml --log-junit=junit.xml
php scripts/verify-host-coverage.php coverage.xml
```

The parent measured 2,546 passing tests with 11,956 assertions and 15,009/16,587 covered lines (90.4865%), with 1,578 uncovered. The single serial run measured the code before the module-boundary repair. Its error identified a direct Periods API dependency on Accounting Core. The focused repair recheck passed using the declared dependency. The host coverage filter and independent 100% threshold remained unchanged.

The PostgreSQL restore used a second disposable database on the same loopback cluster. Compare the original and restored rows in `accounting_legal_entities`, `accounting_books`, `accounting_fiscal_calendars`, `accounting_periods`, `accounting_chart_accounts`, `accounting_journal_entries`, `accounting_journal_lines`, `accounting_fixed_assets`, `accounting_fixed_asset_books`, `accounting_depreciation_schedules`, `accounting_depreciation_runs`, `accounting_year_end_periods`, `accounting_year_end_adjustments`, and `accounting_audit_requests`. Follow `evidence.book_id`, `evidence.period_id`, and `evidence.year_end_period_id` to the owned book, lock history and audit request. Recompute the dated totals from posted and reversed journal lines and compare the three rows above.

The focused SQLite batch selects `tests/Feature/YearEndAcceptanceTest.php`, `FinancialLifecycleAcceptanceTest.php`, `AccountingPeriodsPresentationTest.php`, `AccountingDepreciationTest.php`, `AccountingYearEndTest.php`, `YearEndFilamentPluginTest.php`, `AccountingOpeningBalancesTest.php`, and the `Api/` tests `AccountingPeriodsApiTest.php`, `DepreciationApiTest.php`, `YearEndApiTest.php` and `AccountingAuditSupportApiTest.php`. The chart check selects the integrated fixture, `Api/ChartOfAccountsApiTest.php` and `ChartOfAccountsPresentationTest.php`. The PostgreSQL suite is `vendor/bin/pest --compact tests/Postgres` under the verified database settings above.

## Affected accounting gates

| Gate | Disposition and actual evidence | Remaining action |
| --- | --- | --- |
| 1. Balanced journals | PASS. Nine real journals and exact balanced trial turnover at the three dates above. | Validate any approved closing-entry path separately. |
| 2. Cross-tenant journals/accounts impossible | BLOCKED globally. The fixture's foreign user sees zero periods and cannot reopen the owned period. | Verify remaining eventless, import, and alternate source boundaries. |
| 3. Posted history immutable | PASS for the fixture. Reopening, appending a correction, and reclosing preserve the original sale. The reversal keeps the original accrual timestamp and lines. | Certify durable protection across other write paths. |
| 4. Controlled correction/reversal | PASS for the supported accrual and correction. The next-year reversal links to the original and duplicate reversal is denied. | Complete approvals for any additional policy-controlled correction. |
| 5. Closed-period protection | PASS. A December correction stays draft while soft-closed, and ordinary reopening fails after hard-close and lock. | Join supported fiscal-calendar finalization to this workflow. |
| 6. Authorized reopening/evidence | BLOCKED for independent sign-off. The accountant opens with reason, timestamp, and persisted actor; viewer and foreign access are denied; four transitions survive restore. | Define independent approval and retention for reopening across all supported interfaces. |
| 8. Account hierarchy | PASS for concurrent supported saves. One parent change succeeds and the competing cycle is rejected on PostgreSQL. | Exercise administrative and direct-write tree paths separately. |
| 9. GL/source reconciliation | BLOCKED globally. Posted asset and depreciation journal IDs, exact amounts, and same-book references reconcile. The asset register does not automatically refresh NBV. | Approve integrated posting and asset register reconciliation. |
| 10. Balanced trial balance | PASS. December close and January opening both total 12,055.55 per side and exclude the closed-period draft until posted after reopening. | Carry the check into authorized closing-entry validation. |
| 11. Posted-only statements | PASS. P&L and balance-sheet results match the source ledger over the year boundary. | Certify historical reporting and all supported closing types. |
| 15. Opening double entry | PASS. PKR 10,000.00 per side at first opening; January carries the prior close exactly. | Approve any separate opening import for a different book. |
| 18. Year-end audit history | BLOCKED for V1 sign-off. Populated register, adjustment, period history, asset, run and submitted audit request survived restore and reconciled back to the GL. | Define automatic nominal close, persisted sign-off and full immutable year-end evidence. |

## Affected lifecycle stages

| Stage | Disposition and actual evidence | Remaining action |
| --- | --- | --- |
| 1. Entity | PASS. One owned PKR entity and book. | Use the same workflow for other supported legal entities. |
| 2. Fiscal year | PASS. Two consecutive calendars and one annual period in each. | Govern fiscal-calendar finalization independently. |
| 3. Currency | PASS. PKR throughout, with exact two-decimal source amounts. | Verify additional currency paths separately. |
| 4. Chart | PASS. Eight same-entity accounts; a separate PostgreSQL race denies a competing cycle. | Extend proof to remaining write paths. |
| 5. Opening balances | PASS. Posted capital and exact next-year carry-forward from the same ledger. | Validate a future cross-book import against the approved policy. |
| 14. Asset acquisition | PASS. Capitalized PKR 1,200.12 in the actual register and linked GL source. | Decide and verify a combined atomic asset-to-ledger operation if required. |
| 15. Depreciation | PASS for the linked posting. PKR 100.01, one period run, one posted reference, and duplicate denial. | Reconcile automated asset NBV propagation before claiming integrated register valuation. |
| 16. Accrual/prepayment | PASS for accrual. PKR 25.05 accrual and linked next-year reversal in the same book. | Run prepayments as a separate supported scenario. |
| 18. Trial balance | PASS. Posted-only totals and exact fiscal cutoffs at three dates. | Recheck after an approved closing journal. |
| 19. P&L | PASS. 2026 net 345.07; 2027 opening zero; 2027 activity 105.18. | Establish reporting treatment for approved nominal-account close entries. |
| 20. Balance sheet | PASS. 10,370.12 at close and opening, then 10,450.25. Equation balances on all three dates. | Cross-check future nominal closing treatment. |
| 23. Close | PASS for one period. Soft-close, reopen with reason, reclose, hard-close, and idempotent lock. | Authorize fiscal-calendar finalization and the independent close procedure. |
| 24. Closed-period protection | PASS. A dated correction stays draft until reopening; hard-closed reopening fails. | Extend closure checks to every posting runtime. |
| 25. Authorized adjustment/reversal | PASS for this ordinary GL path. Original sale preserved and linked accrual reversal posted once. | Apply separately approved reviewer policies to controlled correction paths. |
| 26. Year-end | BLOCKED for automatic GL closing. Reports carry PKR 345.07 opening retained earnings into the same book, and the register stores the adjustment and evidence. | Approve nominal sweep, closing evidence and fiscal-calendar finalization. |
| 28. Evidence | PASS for the submitted fixture record and the exact restored source links. | Tie policy-approved independent review to the same evidence. |
| 29. Review/sign-off | BLOCKED. Ordinary accountant permissions and audit submission were exercised. | Obtain explicit independent review and sign-off requirements. |
| 32. Complete audit trail | BLOCKED globally. Two-year source, reason, actor, date and ledger evidence survives the populated restore. | Prove full audit retention at all entry points and independent sign-off. |

AP credit, input tax, supplier corrections, and bank overlap remain subject to their existing decisions. This checkpoint exercises ordinary period permissions and a submitted audit package, with no synthetic action counted as accountant sign-off.
