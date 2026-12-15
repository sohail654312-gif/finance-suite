# Finance Suite V1: synthetic pilot replay and recovery decision

Starting SHA: ee305512157d19b6c59e18b7819b26e949307c5f. This review checkpoint adds test/evidence only. It does not alter the native payment engine, release threshold, posting permissions, routes, data models or UI.

## One company, one bank, one period

The joined fixture uses one selected company with PKR-denominated controls, one cash/bank account and evidence through 20 December 2026. The customer is invoiced 50,000.37; two 20,000.11 receipts are distinct events. A 100,000.00 supplier bill is partially paid by an independently approved 30,000.17 payment. The native payment-history preview is mounted in this same test and shows 69,999.83 outstanding and unrecorded transaction currency. The test repeats the independent bank read after the preview and asserts persisted source and approval evidence are unchanged. No reversal is calculated or posted.

| Evidence at cutoff | Independent calculation or check | PKR |
| --- | --- | ---: |
| Opening cash | Prior-month posted capital | 100,000.00 |
| Statement closing | 100,000.00 + 40,000.22 − 30,000.17 | 110,000.05 |
| Posted ledger closing | Statement closing − 1,200.12 uncleared investment movement | 108,799.93 |
| Unexplained bank residual | Ledger closing − adjusted statement closing | 0.00 |
| Receivables control | 50,000.37 − 40,000.22 | 10,000.15 |
| Payables control | 100,000.00 − 30,000.17 | 69,999.83 |
| Trial balance | Both sides independently total | 220,000.20 |
| P&L | 50,000.37 revenue − 100,000.00 expense | −49,999.63 |
| Balance sheet | Assets and liabilities plus equity each total | 120,000.20 |
| Cash-flow movement | 10,000.05 operating − 1,200.12 investing | 8,799.93 |

The exact imported CSV adds zero rows on retry. Same amounts on different dated receipts remain distinct. Same-date ambiguous items and a nonzero residual are separately covered by the existing bank-ledger tests. A later posted item and a draft are excluded from the cutoff; the native close guard rejects the test draft, while a posted source journal remains immutable. A separate AP example of 100,000 / 30,000 / 70,000 is only an arithmetic illustration in the previous checkpoint and must not be confused with these actual fixture amounts.

## Recovery design

The PostgreSQL test runs only in testing on a verified local loopback instance. It builds a new source database, installs the migrations, runs the application fixture, and takes a custom-format logical dump. It restores to a second empty database and reopens it through the same application reporting services, with a restored synthetic reviewer. It compares stable row counts and SHA-256 digests for invoices, payments, bills, supplier payments, bank statements and imported rows, journals and lines, approval requests and steps, and audit logs. It also compares the payment/bill/journal/actor links, dated AR/AP, bank, trial balance, income, balance-sheet and cash-flow report values. Raw database files, authentication data and dump contents are not committed or shared.

## Release matrix disposition

IDs below are the numbered sections in FINANCE-V1-RELEASE-CANDIDATE-20261208.md. These results strengthen narrow evidence without promoting any existing status. A restored result is not a policy approval.

| Matrix | Verified | Partial | Blocked | Not run |
| --- | --- | --- | --- | --- |
| Accounting, 18 | 1, 3, 5, 8, 10, 11, 12, 15 | 2, 7, 9, 13, 14, 17 | 4, 6, 16, 18 | — |
| Lifecycle, 32 | 1–12, 14, 18–21, 24, 28 | 13, 15, 16, 22, 23, 27, 32 | 17, 25, 26, 29 | 30, 31 |

| Open lanes | Verified footing | Specific remaining action / accountable role |
| --- | --- | --- |
| Tenant boundary and approvals: accounting 2, 7; lifecycle 29 | Current scoped access and distinct synthetic recorder/reviewer exercised. | Engineering to enumerate remaining source-specific controls and evidence; owner/accountant to confirm independent reviewer, limits and retention for sign-off. |
| AP corrections and controls: accounting 4, 9, 13; lifecycle 22, 25 | Dated cash/AP control ties; preview and original history remain unchanged. | Accountant to approve authoritative currency/recorder evidence, effective-date source, eligible correction event, allocation scope and review rules before posting work. |
| Bank reconciliation: accounting 14; lifecycle 13 | Exact duplicate retry, separate uncleared and unmatched buckets, matched source references and dated reports. | Accountant to designate authoritative duplicate/overlap references, opening items and final sign/reopen roles. Until then no automatic matching of ambiguous rows or sign-off. |
| Period and year end: accounting 6, 18; lifecycle 23, 26, 32 | Closed-date rejection, immutable posted sources and existing roll-forward fixtures. | Accountant to approve native open-period authority, authorized reopening with recorded reason, nominal closing rules, retention and formal sign-off. |
| Depreciation, accrual and tax: lifecycle 15–17 | Ordinary investment shown; independent existing modular evidence remains separate. | Reconcile native asset/prepayment subledgers to GL; accountant must approve input tax treatment before statutory use. |
| FX and consolidated controls: accounting 16, 17 | This fixture uses one currency and one company. Existing same-currency consolidation evidence is separate. | Approve FX rate/date/source, revaluation, ownership and elimination rules before promoting any cross-currency gate. |
| Workpapers and AI: lifecycle 27, 30, 31 | Historical draft workpaper/evidence links only; AI outside this pilot. | Owner to define retention and approve any future read-only AI scope. Run fake-provider/no-post tests only after scope approval. |

## Operator handoff and decisions

1. Freeze the review SHA, dependencies, and approved narrow scenario. Make staging isolated and private with dummy credentials and outbound integrations disabled. Do not copy live records.
2. Run migration and basic login/role/payment-history/preview smoke checks, then run the joined cash/AP/bank scenario and compare the independent totals above. Keep observers separate from posting roles even in the pilot design.
3. Take and independently restore a synthetic archive into a separate isolated database before requesting a hosted pilot decision. If any digest, role check, or total differs, stop the pilot, preserve the evidence read-only and inspect the source; never adjust the ledger merely to make the report pass. Rollback requires a separately tested recovery plan and authorized operator.
4. The existing Xero webhook route still references a missing controller class and the route inventory cannot reflect it. Separate authenticated Xero sync and migration tooling exists; do not treat those as fixed by this work. Keep Xero excluded from the synthetic scope and ask the owner to choose supported callback completion or explicit retirement/gating before declaring staging route inventory healthy. No webhook was contacted.

**Decision:** synthetic narrow pilot replay is eligible for review once its evidence checks pass. Hosted customer pilot is not approved by this run: protected staging, provider exclusions and recovery review must be accepted. Production is no-go while the mandatory coverage and accounting gates remain open.

### Reproduce the disposable tests

Use the repository dependency lockfiles and the same PHP major/minor as the reviewed run. The SQLite suite below expects the repository's in-memory testing defaults and no real provider credentials.

```sh
APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL= \
  php vendor/bin/pest --compact tests/Feature/ReleaseCandidateLifecycleTest.php \
  tests/Feature/BankLedgerReconciliationTest.php \
  tests/Feature/SupplierPaymentCorrectionPreviewTest.php
```

For PostgreSQL, prepare an **empty, dedicated, disposable** database named `finance_suite_test` on `127.0.0.1` and a throwaway database role allowed to create/drop the two temporary databases. Obtain matching `pg_dump` and `pg_restore` clients. Verify the hostname, port, and database in the effective environment, and supply the throwaway password securely in the environment for this run only. Do not point these tests at a shared database. The disabled external-effects policy still applies.

```sh
APP_ENV=testing DB_CONNECTION=pgsql DB_HOST=127.0.0.1 \
  DB_DATABASE=finance_suite_test DB_URL= \
  php vendor/bin/pest --compact tests/Postgres/ReleaseCandidateLifecyclePostgresTest.php \
  tests/Postgres/ComparativeStatementRestoreTest.php
```

A passing restore verifies this small consistency sample, not a production recovery-time objective or a validated production backup schedule. Preserve only sanitized counts, expected values, timings and test results with the release.

## Targeted verification results

- SQLite: the joined lifecycle, bank ledger and supplier correction preview suites passed **17 tests / 283 assertions**. The preview check is a rendered Livewire component test, not a separate desktop browser replay.
- PostgreSQL 17.12 with matching Debian 17.12 dump/restore clients: the joined native and comparative restore suites passed **2 tests / 413 assertions**. The native logical restore command took **1.130 seconds** and returned identical digests for all **11** checked tables and identical linked reports.
- Separately on a fresh disposable PostgreSQL instance: existing native payable posting, supplier-payment approval and year-end contention suites passed **8 tests / 113 assertions**.
- For the additional release evidence, see the full-suite results below. No external financial provider was contacted; nothing was deployed.

### Full host verification and remaining coverage

Exact candidate application and test tree: **2,615 tests, 14,274 assertions**, zero failures, errors or skips, approximately 292.52 seconds in the ChatGPT cloud workspace. The full run also independently exercised the existing COGS period, inventory valuation/movement, year-end and consolidation suites; those are separate fixtures, not an expansion of this one-company replay. Pint and diff checks passed for the changed PHP files. This is not an exact-SHA GitHub Actions run.

Independent host coverage: **15,839 / 17,037 executable lines = 92.9682%**, leaving **1,198 uncovered lines**. The unchanged **100% gate failed**. The prior measurement was 15,838 / 17,041; the measured executable inventory differs even though this patch changes no application source files. Do not interpret the percentage movement as new production functionality. The next coverage pass should prioritize source posting outcomes, AP correction evidence/refusal paths and dated ledger/bank reports before low-impact views.
