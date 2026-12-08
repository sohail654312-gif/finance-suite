# Finance Suite checkpoint 20 — comparative statements and restored drill-through

The verified parent is `23f0615171c0c3810c51c3bffea15d720f4a635a` on `codex/finance-statement-export-evidence-20261209`. The isolated review branch is `codex/finance-comparative-report-replay-20261209`. The measured code and tests are `3f561cbdc5310cd5863178b1f5c407b0f77f8a57`. The subsequent evidence commit changes documentation only.

## Comparative statements and journal detail

The `Tests\Support\ComparativeStatementFixture` creates one synthetic USD legal entity and two books owned by the same workspace. It posts exact sales and expenses to the target book for January 2025 and January 2026. The January rows include north and south departments, launch and support projects, and unassigned lines. Matching January draft, February posted and sibling-book posted entries provide exclusions. The application invokes the normal comparative and drill-through GET endpoints with a current workspace viewer and the existing statement-read ability.

| Scope | January 2025 net income | January 2026 net income | Current minus prior |
| --- | ---: | ---: | ---: |
| Whole book | 214.47 | 256.25 | 41.78 |
| Department north | 150.38 | 175.39 | 25.01 |
| Project launch | 176.16 | 218.83 | 42.67 |
| Department north and project launch | 124.25 | 158.12 | 33.87 |
| Department south and project support | 0.00 | 0.00 | 0.00 |

For a manual read, use `GET /api/v1/accounting/financial-statements/comparative` with the fixture book ID, the two ISO date ranges, and optional `dimensions[department]` and `dimensions[project]`. Use `GET /api/v1/accounting/financial-statements/drill-through` with the same book, one of those date ranges and the revenue or expense account ID. The supported parameter names and exact request construction are exercised in the fixture replay.

The oracle reads posted source rows independently of the statement engine and filters the decoded dimensions in PHP. It compares both revenue and expense drill-through for every period and filter, including exact journal IDs, dates, numbers, descriptions, debit and credit cents and the persisted dimensions. Statement totals and their change agree to those independently summed lines. The empty filter combination returns zero totals and empty account and drill-through arrays. Unassigned lines contribute to the whole-book results. There is no currency conversion or activity classification in this P&L comparison.

The optional modular Filament page had an unregistered view namespace and its template only displayed headings. Its service provider now registers the existing view, which renders the calculated single-period P&L and dates. At the fixture cutoff it reports revenue 404.06, expenses 147.81 and income 256.25. The normal application does not register this optional page route in the current configuration. The existing renderer was exercised through Livewire and comparative and drill-through were exercised through their published API. No comparative screen or export is part of this adapter.

## PostgreSQL dump, restore and read-only replay

The dedicated PostgreSQL test creates new source and destination databases on the disposable test server. The source receives the same 19 synthetic journals and 38 lines, including the draft and both posted exclusions. `pg_dump --format=custom --no-owner --no-privileges` and `pg_restore --exit-on-error --no-owner --no-privileges` transfer the populated source. The test verifies count and ordered SHA-256 row digest for all 10 populated tables. These cover the legal entity, books, chart accounts, fiscal calendars, periods, both journal tables, users, teams and memberships. Journal header and line digests include the original poster, timestamps, status, dimensions and exact amounts.

The restored viewer runs the same normal API reads. Prior-year and current-period results and drill-through rows match the source responses and the independent oracle. Source digests match before and after source report reads. Restored digests match before and after replay. The test disconnects and removes both test databases and the temporary archive.

## Independent host coverage batches

- The existing admin dashboard widget now has a rendered check against explicitly dated transaction activity for the selected workspace. Future, prior-month, draft and other-workspace activity are outside the current figures of USD 129.63 revenue, 41.37 expense and 88.26 income. The test confirms the underlying transactions and audit records are unchanged. These are transaction-widget totals.
- The admin audit list renders actual create, change and delete history from a synthetic draft transaction. Its January 19 date filter selects the persisted actor and amount change from 27.13 to 38.17. The list read retains all original audit rows and creates no journal.
- The normal Purchase Requests actions preserve both an independent rejection and a subsequent independent approval. Conversion yields one draft with total 119.09 and exact lines of 34.52 and 84.57. The final view hides repeat conversion. No ledger journal is created.

The widget formats PostgreSQL numeric aggregates as displayed decimals. The amounts and source calculations remain the existing transaction metrics. These are host checks selected from the prior Clover inventory. The modular API, renderer and restore checks establish separate evidence outside the app-only numerator.

## Reproduce and verify

Use PHP 8.5.13, Composer 2.11.3 and Xdebug 3.5.3. SQLite uses `APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL=`. PostgreSQL uses `APP_ENV=testing DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=55432 DB_DATABASE=finance_suite_test DB_USERNAME=finance_test DB_PASSWORD= DB_URL=` on the disposable PostgreSQL 17.12 cluster. Check the server address, database name and data directory before migrating or testing. The restore command uses the PostgreSQL client `pg_dump` and `pg_restore` on PATH.

```bash
XDEBUG_MODE=off php artisan test --compact tests/Feature/ComparativeStatementReplayTest.php \
  tests/Feature/AccountingFinancialStatementsTest.php tests/Feature/FinancialLifecycleAcceptanceTest.php \
  tests/Feature/FinanceIntegrityRegressionTest.php tests/Feature/HostReportWorkflowCoverageTest.php \
  tests/Feature/HostAccountingReportingIntegrityTest.php tests/Feature/Procurement tests/Feature/DatedStatementExportTest.php
XDEBUG_MODE=off php artisan test --compact tests/Postgres/ComparativeStatementRestoreTest.php
XDEBUG_MODE=off php artisan test --compact tests/Postgres tests/Feature/ComparativeStatementReplayTest.php \
  tests/Feature/HostReportWorkflowCoverageTest.php tests/Feature/Procurement/StaffPurchaseRequestWorkflowTest.php
vendor/bin/pint --dirty --format agent
vendor/bin/pint --test
XDEBUG_MODE=off vendor/bin/phpstan analyse --memory-limit=1G --no-progress
XDEBUG_MODE=off vendor/bin/phpstan analyse modules/accounting-financial-statements \
  modules/accounting-financial-statements-api modules/accounting-financial-statements-filament \
  modules/accounting-financial-statements-livewire --memory-limit=1G --no-progress
composer check-platform-reqs --lock
composer validate --no-check-publish
git diff --check
XDEBUG_MODE=coverage php artisan test --compact --coverage --min=100 \
  --coverage-clover=/workspace/work/comparative-final-clover.xml \
  --log-junit=/workspace/work/comparative-final-junit.xml
php scripts/verify-host-coverage.php /workspace/work/comparative-final-clover.xml
```

| Check | Result |
| --- | --- |
| Closest tests at the parent | PASS · 47 tests, 200 assertions, 12.20 s, exit 0. |
| Focused SQLite | PASS · 74 tests, 689 assertions, 64.48 s, exit 0 on the final code SHA. |
| PostgreSQL | PASS · 43 tests, 1,593 assertions, 232.41 s, exit 0 on the final code SHA. |
| PostgreSQL populated restore | PASS · 1 test, 291 assertions, 7.50 s, exit 0 on the focused replay. Ten populated table digests matched before and after replay. |
| Browser | PASS for same-origin comparative and drill-through API reads in Chromium 156.0.8078.79 with a disposable statement-read token, exit 0 in 14 s. The separate admin dashboard replay did not match the positive fixture totals. Its browser refresh resolved no selected workspace and showed zero. The exact widget figures pass in the selected-workspace Livewire checks. |
| Static and locked runtime checks | PASS · PHP lint, Pint, host and modular PHPStan, Composer platform requirements and validation. |
| Full serial PHP/Xdebug | PASS for tests · 2,607 passed, 14,168 assertions, 0 failures, 0 errors, 0 skips. Runner exit 1 at its 100% coverage threshold, 2010 s wall time. |
| Independent host coverage verifier | FAIL · 15,748 / 16,943 lines (92.9469%), 1,195 uncovered, verifier exit 1. |

The prior raw reports identify code `2dca9c1e11f4756b8d4d9b604461035b9d682272`. The verified parent differs from that code only by documentation.

| Measurement | Tests | Assertions | Failures | Errors | Skips | Covered / executable | Coverage | Uncovered |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Prior host baseline | 2,602 | 13,940 | 0 | 0 | 0 | 15,722 / 16,943 | 92.7935% | 1,221 |
| Candidate host run | 2,607 | 14,168 | 0 | 0 | 0 | 15,748 / 16,943 | 92.9469% | 1,195 |

Net uncovered-line change is -26. Covered lines changed by +26 and executable lines changed by +0.

| Representative area | Prior covered / executable | Candidate covered / executable | Uncovered change |
| --- | ---: | ---: | ---: |
| Admin financial dashboard | 0/15 | 15/15 | -15 |
| Admin audit report | 54/58 | 58/58 | -4 |
| Purchase request and draft-order workflow | 112/128 | 119/128 | -7 |

Raw JUnit and Clover reports are retained outside Git. The 18-gate and 32-stage matrices record scoped evidence with their existing statuses and criteria. Local verification and GitHub Actions are checked separately.

**Synthetic demo ready** for the verified comparative API, supported renderer and restored read-only results. **Production NO-GO** under the unchanged 100% gate and [accountant decisions](FINANCE-V1-COVERAGE-DEBT-20261208.md#accountant-decision-sheet). Bank overlap and sign-off, native AP corrections and credit treatment, tax, FX, year-end and approved reopening remain open. The next safe milestone is to verify and repair the admin dashboard’s selected-workspace resolution during an ordinary signed-in refresh using the existing authorization rules.
