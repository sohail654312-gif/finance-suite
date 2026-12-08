# Finance Suite V1 coverage debt and release proof

The isolated branch starts at `1650f94058a1b616592dc117e54a116ed7d0de97`. The verified baseline was measured at `35bfa9b6660ebee6a514262218af6e274cb7a82c`. Only two evidence documents separate those commits. The private JUnit and Clover files matched the [release-candidate matrix](FINANCE-V1-RELEASE-CANDIDATE-20261208.md) and the original run's SHA marker. The baseline passed 2,552 tests and 12,397 assertions with zero failures, errors or skips. Clover measured 15,262/16,850 covered lines (90.5757%, 1,588 uncovered). The independent 100% gate exited 1.

Ranked the existing uncovered groups by accounting impact and exercised the normal interfaces for approval, settlement, document drafts, bank imports, and ledger/report validation. The baseline's four main groups were Filament app (444 uncovered), models (286), services (200), and HTTP controllers (183). These tests use synthetic fixtures and disposable databases.

| Batch | Cases and outcome in the focused SQLite run | Previously uncovered lines exercised |
| --- | --- | ---: |
| 1 · Approval and settlement | 41 tests, 249 assertions, exit 0, 45.23 s. A two-step rejection and ordinary resubmission retain the original decision, defer the next deadline to the correct step, and preserve journals and balances while review is pending. A current viewer cannot resubmit. The Bills record-and-post action rolls back on a required review and succeeds below the rule's threshold. A posted settlement refuses another generated-journal review, and an excessive payment leaves no evidence of settlement. | 7 |
| 2 · Bank, CSV and cash reporting | 29 tests, 190 assertions, exit 0, 26.32 s. Actual statement upload, exact retry, malformed and sub-cent rejection, visible total discrepancy, invalid legacy rows with valid siblings, chart CSV errors and parent links, and a rejected credit-normal cash chart. The independent bank review rejects a SQLite legacy sub-cent value without touching the stored record or making a journal. | 52 |
| 3 · Draft API and Filament workflows | 7 tests, 103 assertions, exit 0, 11.79 s. Owned invoice, estimate and transaction drafts validate, update and delete through ordinary endpoints. Transaction history keeps the actor and changes without a ledger entry. Invoice posting requires review, unpaid invoice reversal retains the original, and an invoice with a posted receipt stays unchanged. The journal editor denies an unbalanced draft and permits a valid edit. Date-filtered document lists agree with their stored states. | 91 |
| 4 · Stock, schedules and evidence | 8 tests, 169 assertions, exit 0, 31.69 s. FIFO and weighted-average sales validate stock availability through the UI, preserve cost layers on denial and produce balanced cost journals that can be posted explicitly. The existing unfunded schedule only records dated amounts. A due recurring draft is idempotent. Staff profile forms update the signed-in user, and the invoice attachment action persists uploader and retention evidence while preserving the invoice. | 77 |

The scoped runs together exercised **227 baseline-uncovered lines**, aligned across the one source-line insertion and counted once. The final full Clover determines the actual net change.

### Defensive upload correction

The ordinary **Import Transactions** action raised a missing-attribute exception because Filament's existing file-path check tried to read `statement_file` on a persisted `BankStatement`. The upload is temporary form state. Commit `a407d941` binds the field to transient state and keeps the existing file-path check, storage disk, file-type rules, cleanup and import logic. The action tests prove a real synthetic CSV upload, byte-identical retry with one retained transaction, rejection of invalid cents and no journal effects.

The customer/vendor portal test was set aside. Rendering the actual Livewire lists with their usual customer and vendor guards reached a Filament Shield role check and raised `Customer::hasRole` or `Vendor::hasRole` method errors. A separate disposable SQLite check with the actual authenticated GET routes reproduced HTTP 500 at `/portal/invoices/portal-invoices` and `/vendor-portal/bills/portal-bills`. The customer and vendor models implement separate portal identities. Review the Shield callback's guard and identity assumptions before extending read-only portal coverage. No test or settings change for that diagnosis is part of the candidate.

### Verification commands

Run from the checkout with the existing PHP 8.5 setup. For the scoped runs below use `APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL=`. Each command uses the unchanged host instrumentation. The full release command applies the existing 100% minimum.

```bash
XDEBUG_MODE=coverage php artisan test --compact tests/Feature/Approval/BillPaymentPostingApprovalTest.php --coverage-clover=/workspace/work/debt-batch1.xml
XDEBUG_MODE=coverage php artisan test --compact tests/Feature/BankCsvUserWorkflowTest.php tests/Feature/ChartCsvActionsTest.php tests/Feature/FinancialReportConsistencyTest.php --coverage-clover=/workspace/work/debt-batch2.xml
XDEBUG_MODE=coverage php artisan test --compact tests/Feature/Financial{DraftActions,ApiDraftLifecycle}Test.php --coverage-clover=/workspace/work/debt-batch3.xml
XDEBUG_MODE=coverage php artisan test --compact tests/Feature/{InventoryUserWorkflow,RevenueScheduleWorkflow,StaffProfileWorkflow,RecurringDraftCommand}Test.php tests/Feature/Document/InvoiceEvidencePageTest.php --coverage-clover=/workspace/work/debt-batch4.xml

XDEBUG_MODE=off php artisan test --compact tests/Architecture
vendor/bin/pint --test
XDEBUG_MODE=off vendor/bin/phpstan analyse --no-progress --memory-limit=1G
composer check-platform-reqs --lock
composer validate --strict
```

The standalone architecture run passed 8 tests and 633 assertions, exit 0. Pint, PHPStan and the Composer checks passed. The candidate uses PHP 8.5.13, Xdebug 3.5.3 and Composer 2.11.3.

For PostgreSQL, verify the loopback cluster and the disposable `finance_suite_test` database first. The focused run passed 15 tests and 213 assertions, exit 0, 15.08 s. It covers the new approval, bank format, API and draft workflow cases. The full PostgreSQL suite passed 32 tests and 849 assertions, exit 0, 98.58 s. PostgreSQL also passed the eight stock, schedule, recurring draft, profile and invoice-evidence tests and their 169 assertions, exit 0, 10.97 s. The sub-cent persistence case uses SQLite's legacy storage behavior and is measured in the SQLite suite.

```bash
export APP_ENV=testing DB_CONNECTION=pgsql DB_DATABASE=finance_suite_test DB_URL=
export DB_HOST=127.0.0.1 DB_PORT=55432 DB_USERNAME=finance_test XDEBUG_MODE=off
php artisan test --compact tests/Feature/Approval/BillPaymentPostingApprovalTest.php tests/Feature/BankCsvUserWorkflowTest.php tests/Feature/FinancialApiDraftLifecycleTest.php tests/Feature/FinancialDraftActionsTest.php \
  --filter='rejected chain|membership downgrade|record-and-post table|excessive payment|uploads synthetic CSV|retains valid legacy|owned unposted document|transaction CRUD|pending invoice denial|posted receipt cannot|unbalanced draft edit|expired and active'
vendor/bin/pest --compact tests/Postgres
php artisan test --compact tests/Feature/{InventoryUserWorkflow,RevenueScheduleWorkflow,StaffProfileWorkflow,RecurringDraftCommand}Test.php tests/Feature/Document/InvoiceEvidencePageTest.php
```

### Fresh serial run on the exact candidate

The measured code is `bcd463b2e63ca59a56ccaaa8b3871d3eecf688bb`. The fresh run completed in 29m 45s including the independent verifier. JUnit and Clover are retained privately. GitHub returned zero push-triggered runs for the measured commit. The coverage and PostgreSQL evidence in this document are local Codex Cloud results.

```bash
source /workspace/work/php/env
export APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL=
XDEBUG_MODE=coverage php artisan test --compact --coverage --min=100 \
  --coverage-clover=/workspace/work/debt-final-clover.xml --log-junit=/workspace/work/debt-final-junit.xml
php scripts/verify-host-coverage.php /workspace/work/debt-final-clover.xml
```

| Full serial comparison | Tests passed | Assertions | Failures / errors / skips | Covered / executable | Uncovered | Runner / verifier exit |
| --- | ---: | ---: | --- | --- | ---: | --- |
| Release candidate baseline | 2,552 | 12,397 | 0 / 0 / 0 | 15,262 / 16,850 (90.5757%) | 1,588 | 1 / 1 |
| Coverage-debt candidate | 2,577 | 12,799 | 0 / 0 / 0 | 15,490 / 16,851 (91.9233%) | 1,361 | 1 / 1 |

The assertion suite passed. Both exits reflect the coverage gate. **Net reduction is 227 uncovered lines.** Clover shows 228 more covered lines across one additional executable line for the upload binding. Every previously covered line retained coverage after aligning that source edit.

| Area | Baseline covered / executable | Candidate covered / executable | Baseline uncovered | Candidate uncovered | Uncovered removed |
| --- | --- | --- | ---: | ---: | ---: |
| Filament app | 4,730 / 5,174 | 4,861 / 5,175 | 444 | 314 | 130 |
| Models | 1,741 / 2,027 | 1,759 / 2,027 | 286 | 268 | 18 |
| Services | 4,683 / 4,883 | 4,709 / 4,883 | 200 | 174 | 26 |
| HTTP controllers | 1,519 / 1,702 | 1,566 / 1,702 | 183 | 136 | 47 |
| Console commands | 311 / 347 | 317 / 347 | 36 | 30 | 6 |

Representative results include ApprovalService 157/164 → 158/164, BillPaymentPostingService 66/68 → 67/68, BankLedgerReconciliation 89/90 → 90/90, BankStatementImportService 97/105 → 104/105, and the bank statement Filament resource 173/202 → 194/203. Invoice, Estimate and Transaction API controllers gained 16, 16 and 15 covered lines respectively. The highest-impact next technical check is the normal authenticated customer/vendor portal list failure described above. For continuing coverage reduction, keep the existing independent approval, posting and report restrictions in scope as those UI flows become testable.

## Accountant decision sheet

These open decisions refer to the existing [18-gate and 32-stage matrix](FINANCE-V1-RELEASE-CANDIDATE-20261208.md#unified-accounting-gates). Passing regression cases supplies technical evidence for the existing workflows.

| Matrix rows | Decision still required |
| --- | --- |
| Gates 4, 7, 12 and 13 · Stages 11, 22 and 25 | Specify native AP correction effective date, allocation against partial or multiple bills, immutable original recorder and treatment of missing evidence. Approve AR/AP credit allocation accounts and when credits affect the control. |
| Gates 9 and 13 · Stage 17 | Approve native input-tax rates and authority, recognition timing, ledger/control accounts and statutory reconciliation evidence. |
| Gate 14 · Stages 12, 13 and 29 | Specify authoritative bank references, prior uncleared carry-forward, overlap/deduplication and independent reconcile, reopen and sign-off responsibilities and retained evidence. |
| Gates 6, 9, 11 and 18 · Stages 14–16, 23, 26, 28 and 32 | Define native asset register-to-GL linkage and depreciation propagation, prepayment recognition and rounding, year-end nominal sweep, and authorized period reopen and close evidence. |
| Gates 16 and 17 · Stages 3, 18–20 and 29 | Approve functional and reporting currency rates and dates, realized/unrealized difference treatment, partial ownership and multi-pair/settled eliminations, version retention, and independent publication review. |
| Gates 2, 3, 6, 7 and 18 · Stages 24 and 27–32 | Assign independent bank, close, engagement and release signers, identify the required review evidence and retention period, and approve the scope for any future read-only AI analysis. |

**Synthetic demo remains ready** based on the prior verified Chromium pilot. This checkpoint adds coverage evidence. **Production remains NO-GO** while any mandatory gate is open.
