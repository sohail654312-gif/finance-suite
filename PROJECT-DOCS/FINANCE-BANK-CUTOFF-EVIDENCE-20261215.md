# Finance Suite V1: bank statement cutoff evidence, 15 December 2026

Baseline: `1a6039a982aaa8bf8d93c149e5c8994eceefc948`. This checkpoint adds an end-to-end regression test for the existing read-only general-ledger reconciliation endpoint. No application logic, migration, CI workflow, production data, or release gate changed.

## Synthetic PKR fixture

A 15 December statement implies an opening of PKR 100,000.00 from its credits of 25.09, debits of 8.27, and closing of 100,016.82. The CSV is imported twice; the repeat adds zero rows. A posted prior-month journal provides the opening. A posted cash receipt matches, one ledger withdrawal of 3.11 has not reached the bank, one bank withdrawal of 8.27 has only a book draft, and a posted receipt after cutoff is excluded.

| Evidence | Before the independent fixture posting | After the independent fixture posting |
| --- | ---: | ---: |
| Statement closing, PKR | 100,016.82 | 100,016.82 |
| Posted ledger closing, PKR | 100,021.98 | 100,013.71 |
| Known uncleared ledger movement, PKR | -3.11 | -3.11 |
| Residual after accounting for known uncleared movement, PKR | 8.27 | 0.00 |
| Statement-only rows | 1 | 0 |
| Read-only arithmetic flag | Not balanced | Balanced |

The test posts the draft as a distinct fixture action, then replays the authenticated review. The repeat response is identical, the source statement and transaction rows are unchanged, and the review adds no journals. A zero residual is **not** a sign-off and does not resolve the still-uncleared row.

## Verification

- SQLite (in-memory): `vendor/bin/pest --compact tests/Feature/BankLedgerReconciliationTest.php tests/Feature/BankCsvUserWorkflowTest.php tests/Feature/FinancialReportConsistencyTest.php` — 32 passed, 257 assertions.
- PostgreSQL 17.12 (fresh local database): `vendor/bin/pest --compact tests/Feature/BankLedgerReconciliationTest.php` — 3 passed, 60 assertions.
- Pint passed for the changed test file. Full-host coverage was not rerun as part of this targeted checkpoint.

## Remaining decision

Do not promote the bank-variance gate to Verified on this evidence alone. Accountant/owner approval is still needed for authoritative bank references, opening outstanding items and overlapping periods, and independent sign-off or reopen authority and evidence retention. No automatic matching or sign-off policy was introduced.
