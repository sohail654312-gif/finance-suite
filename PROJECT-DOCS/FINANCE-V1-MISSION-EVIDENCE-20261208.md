# Finance Suite V1 mission evidence

The [checkpoint 9 two-year close acceptance](FINANCE-YEAR-END-ACCEPTANCE-20261208.md) updates the affected gate and lifecycle rows. The original mission results below remain the comparison baseline.

The comparison base is `c807b83089aeacf4610037bd365c2b0f1e60bc49` on `demo/supplier-payables-e2e-20261208`. Release evidence is collected on `codex/finance-v1-release-mission-20261208`. The [18 accounting gates](FINANCE-SUITE-V1-ACCEPTANCE.md) and [32 lifecycle stages](FINANCIAL-LIFECYCLE-EVIDENCE.md) govern acceptance. A PASS here applies to the requirement and fixture named in that row. Whole-product acceptance requires the remaining checks and the independent 100% host gate.

All records were synthetic. SQLite checks used the host test configuration or the disposable demo launcher. PostgreSQL checks used the local test cluster and only its test and restore databases. PHP 8.5.13, Composer 2.11.3, Xdebug 3.5.3 and PostgreSQL 17.12 were used. Raw evidence stays in the private Cloud workspace.

## Verification batches

Run from the repository root. Keep `APP_ENV=testing` and use the selected disposable database. For PostgreSQL tests use the required `finance_suite_test` database name on the local test cluster.

| Batch | Command or data | Result | Evidence commit | Next action |
| --- | --- | --- | --- | --- |
| Dashboard, currency and demo | `vendor/bin/pest --compact tests/Feature/{DashboardSocialLinksTest,NativePayableResourceTest,SupplierPayablesDemoTest}.php` | PASS. 11 tests, 308 assertions. PKR and EUR cents preserved, and missing or conflicting currency disclosed. | `ba761cd4` | Replay using the fixture on a fresh sandbox on the next candidate. |
| Browser route and reports | Chromium via loopback, clean SQLite seed, three browser sessions, scoped read-only report token. [Walkthrough](SUPPLIER-PAYABLES-DEMO-WALKTHROUGH.md). | PASS. Dashboard widget, bill posting, early-post denial, preparer and foreign visibility, reviewer and poster, PKR 70,000 source and ledger with zero variance, reversal denial. Retry mutation assertions ran in the integration test. | `ba761cd4` | Keep browser and integration evidence together. |
| Native transactions and lifecycle | `vendor/bin/pest --compact tests/Feature/{FinancialLifecycleAcceptanceTest,NativePayablePostingTest,NativePayableResourceTest,VendorCreditApplicationBoundaryTest,AccountingFinancialStatementsTest,JournalEntryPeriodCloseTest}.php tests/Feature/Approval/BillPaymentPostingApprovalTest.php` | PASS. 165 tests, 924 assertions before the follow-up regressions. | `ba761cd4` | Re-run after any posting, approval or period changes. |
| Bank, tax and conversion | `vendor/bin/pest --compact tests/Feature/{BankStatementResourceIntegrityTest,BankStatementReconciliationTest,AccountingBankReconciliationTest,ReportingCurrencyTest,AccountingSalesTaxAndGstTest,TaxRateTeamScopingTest,HostBankFeedIntegrityTest}.php tests/Feature/Api/AccountingBankReconciliationApiTest.php tests/Unit/Services/BankStatementImportServiceTest.php` | PASS. 69 tests, 284 assertions before the CSV retry fix. Integration calls use fakes and persisted synthetic rates. | `ba761cd4` | Keep host statement checks separate from independent bank-to-ledger matching. |
| CSV retry | `vendor/bin/pest --compact tests/Feature/{BankStatementResourceIntegrityTest,BankStatementReconciliationTest}.php tests/Unit/Services/BankStatementImportServiceTest.php` | PASS. 18 tests, 124 assertions. Identical rows within a file are preserved, retry imports zero new rows, and reconciliation state stays intact. | `83996b0a` | Obtain a business key or an overlap policy before deduplicating different uploads or legacy rows. |
| Native evidence and corrections | `vendor/bin/pest --compact tests/Feature/Approval/NativeApprovalEvidenceBoundaryTest.php tests/Feature/{NativePayablePostingTest,FinancialLifecycleAcceptanceTest}.php` | PASS. 78 tests, 480 assertions. Dirty drafts denied, scoped AR balances agree, posted bill retries preserve the journal, and vendor credit limitations surface. | `38b0df8e`, `0ae1134f` | Keep AR/AP control evidence linked to dated ledger entries and source documents. |
| PostgreSQL acceptance | `vendor/bin/pest --compact tests/Feature/{FinancialLifecycleAcceptanceTest,NativePayablePostingTest,BankStatementResourceIntegrityTest,SupplierPayablesDemoTest}.php` | PASS. 57 tests, 573 assertions. The earlier modular lifecycle failure was PostgreSQL's rejection of a locked aggregate. The corrected run reversed in the next period and assigned consecutive numbers. | `0ae1134f` and its ancestors | Exercise journal numbering with a waiting second PostgreSQL connection. |
| PostgreSQL concurrency | `vendor/bin/pest --compact tests/Postgres` | PASS. 27 tests, 426 assertions. The modular test observed a real wait and two consecutive journal numbers. | `0ae1134f` | Repeat the lock test for numbering changes. |
| PostgreSQL restore | `pg_dump --format=custom`, `pg_restore --exit-on-error`, and the 24 row comparisons from the release-remediation workflow. | PASS. The first restore matched all 29 checked tables, including 13 populated tables. Two more isolated restores each matched 17 checked tables. Those snapshots included numbered modular journals and populated approval requests, steps and bill-payment journal links. | `0ae1134f` | Recheck restored audit and signed evidence on the eventual integrated fixture. |
| Adjacent accounting | Opening balances, currency, year-end, periods, workpapers and depreciation feature/API suites. | PASS. 23 tests, 95 assertions. Opening balances, FX, period reopening, year-end, workpapers and depreciation passed in isolated module fixtures. | `0ae1134f` | Join the isolated stages to one ledger and audit package. |
| Consolidation, tenant scope and deployment contract | `vendor/bin/pest --compact tests/Feature/Consolidation tests/Feature/{AccountingConsolidationTest,JournalApprovalsHttpTenantIntegrityTest}.php tests/Feature/Api/ConsolidationApiTest.php tests/Feature/Services/FinancialStatementTenantScopingTest.php tests/Unit/DeploymentContractTest.php` | PASS. 37 tests, 193 assertions. Isolated elimination, publishing, and revoked-member boundaries passed. | `0ae1134f` | Reconcile a single governed consolidation with the source books and lifecycle evidence. |
| Static and runtime checks | `vendor/bin/pint --test`, `vendor/bin/phpstan analyse --no-progress --memory-limit=1G`, `bash -n scripts/supplier-payables-demo.sh`, `composer check-platform-reqs --lock`. | PASS. | Candidate | Repeat for the next code change. |
| Local build and render | `composer validate --strict`, `docker compose --env-file .env.testing config --quiet`, `kubectl kustomize` for both overlays, and Vite with local fallback fonts as described in the walkthrough. | PASS. Local asset compilation and manifest rendering completed. | `0ae1134f` | Run the protected release pipeline when the release gates are eligible. |
| Serial host suite and coverage | `XDEBUG_MODE=coverage php artisan test --compact --coverage --min=100 --coverage-clover=coverage.xml --log-junit=junit.xml`, then `php scripts/verify-host-coverage.php coverage.xml`. | Test assertions PASS. 2,546 tests, 11,956 assertions, zero failures, errors or skips. Host gate FAIL at 15,009/16,587 (90.4865%), with 1,578 uncovered. The serial runner and independent verifier both exited 1. Elapsed wall time 31m 06s including the verifier. | `0ae1134f` | Keep V1 release blocked and close the independently measured gaps. |

The baseline Clover groups the 1,594 uncovered lines as Filament app 458, models 286, services 189, HTTP controllers 188, HTTP middleware 103, app modules 94, notifications 47, and remaining paths 229. Prioritize persisted approval and posting guards, scoped balances and reconciliation, then tenant request and failure paths. The archived bank CSV work at `50cd5051` is on a separate line of history. This branch uses existing transaction uniqueness to identify each byte-identical statement row and requires no schema change. Existing unmarked imports and overlapping files remain outside that guarantee.

The baseline JUnit records 2,536 tests and 11,751 assertions with zero failures, errors or skips. Its Clover records 14,957/16,551 lines (90.3692%) and 1,594 uncovered. The candidate adds 10 passing tests and 205 assertions, covers 52 more lines against 36 additional executable lines, and leaves 16 fewer lines uncovered. App Filament still has 445 uncovered lines, models 286, services 189, HTTP controllers 183, HTTP middleware 103 and app modules 94. The scoped balances API and posted-bill review retry added coverage in unchanged accounting files. JUnit and Clover use the same host scope as the baseline.

## Accounting gates

| Gate | Requirement and test or fixture | Result | Evidence commit | Next exact action |
| --- | --- | --- | --- | --- |
| 1. Balanced journals | Native invoice, receipt, bill and cash journals plus modular lifecycle balances. | PASS | `38b0df8e`, `0ae1134f` | Run the same balance checks when adding any new source. |
| 2. Cross-tenant journals/accounts impossible | Native posting, scoped reports, foreign book and workspace B denial covered. | BLOCKED | `38b0df8e` | Prove all remaining direct, legacy and provider write boundaries before certifying the universal requirement. |
| 3. Posted history immutable | Native posted guards, supplier reversal denial, and modular original provenance. | PASS | `38b0df8e`, `0ae1134f` | Extend eventless and direct SQL evidence across all supported ledgers. |
| 4. Controlled correction/reversal | Adjusting and modular corrections have scoped evidence. Generic supplier reversal remains blocked. | BLOCKED | `38b0df8e`, `0ae1134f` | Resolve supplier correction contract and verify its compensating posting in a disposable fixture. |
| 5. Closed-period protection | Modular January rejection and native period tests. | PASS | `0ae1134f` | Promote the same test to each configured ledger runtime. |
| 6. Authorized reopening/evidence | An isolated period API fixture validates a mandatory reopening reason. Full independent reopening and durable reviewer trail remains open. | BLOCKED | `0ae1134f` | Verify an authorized reopening with reason, role denial and durable reviewer history. |
| 7. Approval bypass prevention | Browser denial, current membership, stale evidence, persisted reviewer, no duplicate posting. | BLOCKED | `ba761cd4`, `38b0df8e` | Prove remaining historical and other source types against approved policy. |
| 8. Account hierarchy | Native and modular charts created. Full concurrent hierarchy proof is outside the fixture. | NOT RUN | `0ae1134f` | Exercise concurrent conflicting parent moves without changing account history. |
| 9. GL/source reconciliation | Native AR/AP and cash reconcile. Credit report explicitly signals unsupported allocations. | BLOCKED | `38b0df8e` | Approve GL treatment for credits and reconcile the mixed native/modular path. |
| 10. Balanced trial balance | Native totals 1,260.40 per side, PKR trial agrees, modular turnover balances. | PASS | `ba761cd4`, `0ae1134f` | Add production-supported FX/consolidation fixture evidence. |
| 11. Posted-only statements | Dated balance, P&L and cash reports exclude drafts and agree to posted entries. | PASS | `38b0df8e`, `0ae1134f` | Prove complete classification for historical cash. |
| 12. AR control reconciliation | 240.25 invoice less 100.10 receipt equals 140.15 in source and control. | PASS | `38b0df8e` | Execute AR credit/reversal recognition when the contract permits it. |
| 13. AP control reconciliation | PKR cash and ordinary bill reconcile. Cash-plus-credit flags the unsupported allocation. | BLOCKED | `ba761cd4`, `38b0df8e` | Resolve credit posting and native taxed bill policy before calling AP acceptance complete. |
| 14. Explainable bank variance | Exact retry and scope PASS. Host statement matching can match imported rows against that same statement. | BLOCKED | `83996b0a` | Establish independent book-side matching, overlap policy and sign-off before accepting bank-to-GL reconciliation. |
| 15. Opening double entry | Synthetic capital opens equal debit/credit. | PASS | `0ae1134f` | Reconcile approved opening balances across the selected production ledger and subledgers. |
| 16. Deterministic FX/revaluation | Persisted date-specific rate and missing-rate denial tested. | BLOCKED | `38b0df8e` | Join approved revaluation posting to actual base/foreign GL balances. |
| 17. Tenant-safe consolidation/intercompany | Isolated elimination, publication and member revocation passed. | BLOCKED | `0ae1134f` | Reconcile one governed multi-entity lifecycle through source books, elimination and sign-off. |
| 18. Year-end audit history | Complete close, reopening, and immutable cross-period audit package remains open. | BLOCKED | `0ae1134f` | Execute and reconcile the year-end ledger with an independent sign-off. |

## Lifecycle stages

| Stage | Requirement and test or fixture | Result | Evidence commit | Next exact action |
| --- | --- | --- | --- | --- |
| 1. Entity | Modular lifecycle creates an owned entity and book. | PASS | `0ae1134f` | Verify remaining entity types when included. |
| 2. Fiscal year | Create the 2026 calendar and two non-overlapping periods. | PASS | `0ae1134f` | Add a cross-year transition in year-end acceptance. |
| 3. Currency | PKR/EUR display, missing evidence and persisted-rate report checks. | PASS | `ba761cd4`, `38b0df8e` | Confirm production PKR onboarding and base-currency changes separately. |
| 4. Chart | Create seven scoped accounts with documented normal balances. | PASS | `0ae1134f` | Run the production chart seed and ownership checks. |
| 5. Opening balances | Balanced CAPITAL and demo opening cash journal. | PASS | `0ae1134f` | Attach imported opening schedules to the closing trail. |
| 6. Customer | Native customer fixture used in invoice and receipt workflow. | PASS | `38b0df8e` | Re-run customer onboarding through intended production UI. |
| 7. Invoice | Native invoice posted to AR and revenue. | PASS | `38b0df8e` | Add approved tax and credit posting variants. |
| 8. Receipt | Native receipt posts to cash and AR, and retry preserves the same journal. | PASS | `38b0df8e` | Verify any alternate receipt and unallocation policy. |
| 9. Supplier | Sandbox supplier scoped to workspace A. | PASS | `ba761cd4` | Re-run supported supplier onboarding. |
| 10. Bill | Browser records and posts PKR 100,000. | PASS | `ba761cd4` | Resolve explicit input-tax treatment for taxed native bills. |
| 11. Payment | PKR 30,000 reviewed and posted once, with PKR 70,000 outstanding. | PASS | `ba761cd4` | Confirm any separately approved provider sandbox contract. |
| 12. Bank import | Byte-identical CSV retry leaves three original rows and their state intact. | PASS | `83996b0a` | Determine overlap and historical deduplication rules. |
| 13. Reconciliation | Statement arithmetic and module rule checks passed in separate fixtures. | BLOCKED | `83996b0a` | Match independent statement and book evidence with review/sign-off. |
| 14. Asset acquisition | No acquisition journal joined to the mission's integrated lifecycle. | NOT RUN | Candidate | Run capitalisation and source-to-register reconciliation. |
| 15. Depreciation | The isolated straight-line schedule, posting and duplicate period tests passed. | BLOCKED | `0ae1134f` | Tie the depreciation run to the mission ledger, asset register and financial statements. |
| 16. Accrual/prepayment | Accrual closes and reverses next period. Prepayment remains unexecuted in the lifecycle. | BLOCKED | `0ae1134f` | Run the approved prepayment recognition schedule. |
| 17. Tax | Synthetic sales-tax rules pass. Native taxed bill fails closed. | BLOCKED | `38b0df8e` | Confirm input-tax postings and statutory decisions with the accountant. |
| 18. Trial balance | Native, modular and PKR reports balance to exact posted rows. | PASS | `ba761cd4`, `0ae1134f` | Tie consolidated trial to participating books. |
| 19. P&L | Native 180.10 and modular 155.05 agree to posted lines. | PASS | `0ae1134f` | Include approved AP credit and FX postings. |
| 20. Balance sheet | Assets 1,200.25 equal liabilities plus equity in the fixtures. | PASS | `0ae1134f` | Cross-check the same equation after approved credit and tax treatments. |
| 21. Cash flow | Native posted cash reconciles. Modular fixture explicitly reports incomplete classification. | BLOCKED | `0ae1134f` | Resolve unclassified cash and verify complete preparation inputs. |
| 22. AR/AP reconciliation | Dated native cash settles both controls. Credit-inclusive control remains unsupported. | BLOCKED | `38b0df8e` | Post approved credit allocations to GL and reconcile separately by currency. |
| 23. Close | January soft-close transitions under the documented lifecycle. | PASS | `0ae1134f` | Execute preparer/reviewer close checklist in an audit package. |
| 24. Closed-period protection | January posting fails and remains draft. | PASS | `0ae1134f` | Verify authorised reopen/reclose evidence. |
| 25. Authorized adjustment/reversal | Modular compensation and controlled native reversal checks. Supplier reversal remains blocked. | BLOCKED | `0ae1134f`, `ba761cd4` | Approve the supplier correction contract and test it independently. |
| 26. Year-end | Isolated adjustments, retained earnings, locking and archive passed. | BLOCKED | `0ae1134f` | Reconcile the same prior-year ledger to opening equity and certify the trail. |
| 27. Engagement/workpaper | Isolated procedures and tenant-safe rollover passed. | BLOCKED | `0ae1134f` | Link the exact ledger and reconcile the signed workpaper source. |
| 28. Evidence | Persisted source, journal and approval references exist. Complete engagement evidence is pending. | BLOCKED | `ba761cd4`, `38b0df8e` | Attach durable evidence to the same lifecycle and verify restore access. |
| 29. Review/sign-off | Independent supplier posting review passed. Release and end-of-period sign-off not executed. | BLOCKED | `ba761cd4` | Execute lifecycle and close sign-off with distinct authorized roles. |
| 30. AI analysis | AI analysis remains unexecuted in this mission. | NOT RUN | Candidate | Use the approved local or faked analysis path in an independent checkpoint. |
| 31. AI non-posting proof | No integrated analysis-to-posting test on this mission. | NOT RUN | Candidate | Prove read-only analysis leaves document and ledger state intact. |
| 32. Complete audit trail | Posting actors, reviewer and immutability proved in the supported subset. | BLOCKED | `ba761cd4`, `0ae1134f` | Join all stages and validate immutable evidence through restored data. |

## Owner and accountant decisions

Resolve the native AP correction policy before implementation. It needs an effective date in an open period, partial and multi-bill allocation treatment, independent approval, and handling for missing immutable recorder or source evidence. Resolve native taxed bill and supplier credit GL treatment. Define independent bank-to-book matching and when overlapping reports may be treated as duplicates. Historical, consolidation, year-end and full audit evidence remain part of V1 acceptance.

**Client demo** ready for the synthetic PKR walkthrough. **Production** blocked by the independent 100% host gate and the open integrated acceptance requirements above. The protected release pipeline and deployment were outside this isolated checkpoint.
