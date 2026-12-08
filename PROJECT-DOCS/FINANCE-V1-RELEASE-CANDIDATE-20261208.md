# Finance Suite V1 release candidate

The review branch starts at `e5cc2b51fd73393c586347c91ae75a03b28e937e`, the published [checkpoint 10](FINANCE-CONSOLIDATION-ACCEPTANCE-20261208.md). Its measured code `c41b32e4dcdffe189037b22b56837af858a155c0` passed 2,548 tests and 12,258 assertions. The independent gate found 15,164/16,752 covered App lines (90.5205%, 1,588 uncovered). The previous PostgreSQL suite passed 31 tests and a populated consolidation restore matched 12 tables.

This matrix uses the product's [18 accounting gates](FINANCE-SUITE-V1-ACCEPTANCE.md) and [32 lifecycle stages](FINANCIAL-LIFECYCLE-EVIDENCE.md). The baseline combines the [mission evidence](FINANCE-V1-MISSION-EVIDENCE-20261208.md), [year-end evidence](FINANCE-YEAR-END-ACCEPTANCE-20261208.md) and checkpoint 10. **Verified** applies to the workflow named in the row. **Partial** means an established implementation or verification still needs work. **Blocked** means an accounting or governance decision is required. **Not run** records an unexecuted check. Production acceptance requires the actual release gates and independent 100% host gate.

## Previously verified scope replayed here

The native PKR walkthrough in this document uses one workspace, one journal ledger and one cash account for opening, sales, receipts, bills, supplier payment, bank reconciliation, controls and reports. The separate modular fixtures replay the asset register and linked depreciation, period transitions, accrual reversal, year-end and report-only consolidation. The native equipment investment in this candidate is an ordinary classified journal. Native Assets and their annual calculation have no established linked posting workflow to join to that journal. The modular valuation-to-ledger proof remains the supported reference for asset/depreciation.

## Independent bank-to-ledger review

Use `GET /api/v1/general-ledger/bank-reconciliation/{statement}` with the general-ledger read ability and current persisted membership in the statement's workspace. It reads the statement and its stored transaction rows separately from posted journal lines for the owned cash account. The period runs from the first of the statement month through the actual statement date. The account needs explicit currency and a posted opening basis. Each unique exact date and signed amount is linked to one statement row and one posted journal line. Equal amounts on different days remain distinct. When date and amount have multiple candidates, the result lists them as ambiguous. Unmatched bank rows, out-of-period rows and uncleared book rows remain visible. There is no amount-only, date-window or overlapping-file matching rule. The review does not mark reconciliation flags, change sources, write a journal or certify a reviewer. The legacy transaction-rule screen's flag measures a separate workflow.

The CSV importer keeps the existing per-statement byte-identical fingerprint and row number. It preserves legitimate same-amount entries and accepts exact cents on the CSV path. Malformed or sub-cent CSV amounts follow the existing rejected-row handling. Different file uploads and previously unmarked rows require an approved overlap policy before any deduplication.

| PKR check through 20 December 2026 | Independent value |
| --- | ---: |
| Opening capital posted 30 November, GL opening | 100,000.00 |
| Statement opening implied by declared closing and gross movements | 100,000.00 |
| Two cleared receipts of 20,000.11 each | 40,000.22 |
| Cleared independently approved supplier settlement | -30,000.17 |
| Statement closing | 110,000.05 |
| Uncleared posted equipment investment | -1,200.12 |
| GL closing | 108,799.93 |
| GL closing less statement closing and uncleared movement | 0.00 |
| AR source and GL control | 10,000.15 |
| AP source and GL control | 69,999.83 |
| Trial balance each side | 220,000.20 |
| Net income | -49,999.63 |
| Assets and liabilities plus equity | 120,000.20 |

The direct cash-flow report derives PKR 10,000.05 operating and PKR -1,200.12 investing for December through the cutoff, plus zero in-period financing. Opening capital is a prior-period financing journal. The dated invoice, bill, two receipts, and supplier payment tie to their posted journals. A draft inside the cutoff and a posted journal after cutoff are excluded. The ordinary close-date guard blocks posting the draft, and posted supplier-payment evidence remains immutable. Retrying the payment returns its original journal. The approved step records a reviewer distinct from the preparer.

The adverse bank fixtures preserve all statement and journal data when two same-date postings compete for one row, a statement amount is unmatched, a row falls after cutoff, statement totals differ, membership is removed, or the currency/opening basis is unsupported. The report leaves a visible PKR 13.02 residual in the ambiguous fixture. The prepayment regression uses the existing typed modular API to post PKR 75.09 to a prepaid asset, retain PKR 424.91 cash and PKR 500.00 total assets, leave P&L zero, and refuse duplicate posting. An amortization/recognition schedule is a separate accounting decision.

## Reproducible pilot and verification

1. Run the [supplier-payables Chromium walkthrough](SUPPLIER-PAYABLES-DEMO-WALKTHROUGH.md) from Dashboard through Bills, Pending Approvals, posting and reports. Use a new disposable local database and synthetic users. For the browser's separate bank review, stage a statement through December 2 with a synthetic PKR 100,000.00 capital deposit dated December 1 and a PKR 30,000.00 settlement dated December 2. Once the UI payment posts, the scoped review returns two exact journal-line matches and both statement and GL close at PKR 70,000.00. The case with a genuine uncleared item is the integrated test above.
2. Replay the joined native ledger and failure fixtures through the authenticated application endpoints with PHP 8.5.13. Re-run the equivalent persisted fixture against a disposable loopback PostgreSQL 17.12 test database. The PostgreSQL lifecycle test runs a fresh migration, so verify the loopback cluster, data directory and dedicated database before executing it.

```bash
APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL= \
  XDEBUG_MODE=off php artisan test --compact \
  tests/Feature/{ReleaseCandidateLifecycleTest,BankLedgerReconciliationTest,PrepaymentLedgerAcceptanceTest,BankStatementResourceIntegrityTest,BankStatementReconciliationTest,NativePayablePostingTest,FinancialReportConsistencyTest,YearEndAcceptanceTest,BookConsolidationAcceptanceTest,JournalEntryPeriodCloseTest,SupplierPayablesDemoTest}.php \
  tests/Feature/Approval/{BillPaymentPostingApprovalTest,NativeApprovalEvidenceBoundaryTest}.php \
  tests/Feature/Consolidation tests/Unit/Services/BankStatementImportServiceTest.php tests/Architecture

APP_ENV=testing DB_CONNECTION=pgsql DB_DATABASE=finance_suite_test DB_URL= \
  DB_HOST=127.0.0.1 DB_PORT=55432 DB_USERNAME=finance_test XDEBUG_MODE=off \
  vendor/bin/pest --compact tests/Postgres

XDEBUG_MODE=off vendor/bin/phpstan analyse --no-progress --memory-limit=1G
vendor/bin/pint --test
composer check-platform-reqs --lock
bash -n scripts/supplier-payables-demo.sh
```

3. After the focused PostgreSQL lifecycle run, dump the populated test database in custom format and restore it to a separate empty database on the verified local cluster. For each populated table, compare exact counts and MD5 of ordered `row_to_json` values by primary key. Rejoin the restored statement rows to the dated posted cash lines; compute opening, bank closing, matched and uncleared movement without calling the application report. Recompute the trial balance, P&L, assets and control values from the restored ledger, compare AR/AP to posted documents, and join the matching payment, journal, approval request, reviewer role, decision step and three import audit rows. For the draft workpaper smoke, create a draft through `POST /api/v1/accounting/workpapers` for the same workspace and period. Attach the verified statement, posted supplier journal and approval-step IDs through `/{workpaper}/references`. Read the draft using a separate authorized reviewer and confirm the foreign workspace list is empty. This records evidence for review and does not perform sign-off. After the second restore, resolve each reference against the actual owned rows with SQL. No raw records, dumps, fixture tokens or browser credentials belong in Git.

| Verification | Result |
| --- | --- |
| Historical focused baseline | 75 tests, 504 assertions, exit 0, 20.32 s for bank/resource, native postings, cash reporting and CSV parser. |
| Candidate architecture and feature preflight | 12 tests, 772 assertions, exit 0, 7.09 s. |
| Candidate focused SQLite and architecture | 180 tests, 2,068 assertions, exit 0, 74.47 s. Includes bank and CSV failures, approval evidence, native postings, reporting, year-end and two-book consolidation. |
| Chromium pilot | Chromium 156.0.8078.79, exit 0, local disposable SQLite. Dashboard, bill, early-post denial, workspace isolation, independent approval, posted PKR 70,000.00 AP, bank-to-GL agreement at PKR 70,000.00 and reversal denial. |
| Native PostgreSQL lifecycle | 1 test, 97 assertions, exit 0, 6.44 s. |
| PostgreSQL suites | 32 tests, 849 assertions, exit 0, 93.04 s for `vendor/bin/pest --compact tests/Postgres`. Another 3 tests, 47 assertions, exit 0, 3.68 s for the bank failure fixtures and typed prepayment using `php artisan test --compact tests/Feature/BankLedgerReconciliationTest.php tests/Feature/PrepaymentLedgerAcceptanceTest.php` with the same PostgreSQL environment. |
| Independent populated restores | Exit 0. Exact ordered row digests and counts on 19 populated tables initially and 21 after the authorized draft-workpaper smoke. Independent SQL reproduced all cash, control, trial and statement totals above, one matched approval, three bank-import audit records and all three draft evidence references. |
| Static and locked runtime checks | Pint, PHPStan, Composer platform requirements, `composer validate --strict` and launcher shell syntax exit 0. Composer 2.11.3. |

For PostgreSQL restore, the compared tables were teams, users, team_user, currencies, accounts, customers, invoices, payments, vendors, bills, bill_payments, journal_entries, journal_entry_lines, approval_rules, approval_requests, approval_steps, bank_statements, transactions, audit_logs, accounting_workpapers and accounting_workpaper_references. The restored synthetic database and its archive were removed after verification.

## Unified accounting gates

The bank and native lifecycle evidence is at `a90bdf1b` and the modular prepayment evidence is at `35bfa9b6`. The year-end and consolidation documents above retain the exact tested revisions for historical evidence.

| Gate | Baseline | Candidate | Evidence and remaining action |
| --- | --- | --- | --- |
| 1. Balanced journals | Verified | Verified | Native posted control and investment balance, and modular year-end and elimination balance. Native COGS agrees to two PKR 14.46 journal sides. [Checkpoint 15](FINANCE-PERIOD-LEDGER-CONTROLS-20261208.md#native-cogs-cutoff-and-same-draft-retry) Native payment and receipt journals balance to their exact recorded cents. [Checkpoint 16](FINANCE-SETTLEMENT-INTEGRITY-20261208.md#approved-supplier-payment-cutoff-and-retry) |
| 2. Cross-tenant journals/accounts impossible | Partial | Partial | Foreign bank statement and revoked access denied. Prior source/book controls replay. Complete supported direct and alternate entry-point evidence before V1. |
| 3. Posted history immutable | Verified | Verified | Posted supplier journal rejects mutation. Reconciliation and repeat read preserve source and audit rows. COGS retry preserves the posted journal and opening rows. [Checkpoint 15](FINANCE-PERIOD-LEDGER-CONTROLS-20261208.md#native-cogs-cutoff-and-same-draft-retry) The original bill and invoice journals are identical after settlement and retry. [Checkpoint 16](FINANCE-SETTLEMENT-INTEGRITY-20261208.md#native-customer-receipt-and-dated-controls) The ordinary posted receipt edit is denied. The original invoice journal and first receipt review stay unchanged across revision and retry. [Checkpoint 17](FINANCE-RECEIPT-REVIEW-EVIDENCE-20261208.md#revised-receipt-workflow) The Payments mixed selection removes only the plain draft. Native posted receipts, including a direct legacy journal link, and reviewed source evidence stay intact. [Checkpoint 18](FINANCE-POSTED-RECEIPT-INTEGRITY-20261208.md#staff-payments-deletion) |
| 4. Controlled correction/reversal | Partial | Blocked | Supported accrual and modular compensation replay. Preserve native supplier containment pending correction allocation, effective date and recorder rules. |
| 5. Closed-period protection | Verified | Verified | Native close lock denies a drafted posting. Modular lock and reopen regression replay. The draft COGS journal hits the native cutoff and rolls back all attempted balance changes. [Checkpoint 15](FINANCE-PERIOD-LEDGER-CONTROLS-20261208.md#native-cogs-cutoff-and-same-draft-retry) The native cutoff preserves approved supplier payment and receipt evidence on the refused post. [Checkpoint 16](FINANCE-SETTLEMENT-INTEGRITY-20261208.md#approved-supplier-payment-cutoff-and-retry) |
| 6. Authorized reopening/evidence | Blocked | Blocked | Ordinary modular authorized reopen and reason replay. Approve independent reopen and close sign-off with durable identity. The modular role, reason and evidence test passed again. A native operator reopen and its required evidence still need an approved contract. [Checkpoint 15](FINANCE-PERIOD-LEDGER-CONTROLS-20261208.md#native-cogs-cutoff-and-same-draft-retry) |
| 7. Approval bypass prevention | Partial | Partial | Native preparer denial and early-post denial, eligible reviewer, one posted retry, and restored decision. Full source coverage and independent close/review policy remain open. Closing an ordinary journal also rolls back the attempted approval request and steps. [Checkpoint 15](FINANCE-PERIOD-LEDGER-CONTROLS-20261208.md#independent-journal-and-bank-coverage) Separate supplier payment and generated journal reviews survive the cutoff refusal and same-draft retry. [Checkpoint 16](FINANCE-SETTLEMENT-INTEGRITY-20261208.md#approved-supplier-payment-cutoff-and-retry) The previous 31.27 approval cannot post the revised 42.36 receipt. A distinct eligible reviewer approves the new journal before posting. [Checkpoint 17](FINANCE-RECEIPT-REVIEW-EVIDENCE-20261208.md#revised-receipt-workflow) Two separately committed PostgreSQL sessions serialize Save and Post. Only the journal matching the current approved amount posts. [Checkpoint 18](FINANCE-POSTED-RECEIPT-INTEGRITY-20261208.md#separately-committed-postgresql-save-and-post) |
| 8. Account hierarchy | Verified | Verified | Prior real PostgreSQL contention case replayed in the PostgreSQL suite. |
| 9. GL/source reconciliation | Partial | Partial | Native cash and AR/AP now agree on the same posted ledger. Native asset register linkage, credits and other alternate sources remain open. The fixture independently ties native stock value and the posted inventory account at PKR 7.23 with zero variance. [Checkpoint 15](FINANCE-PERIOD-LEDGER-CONTROLS-20261208.md#native-cogs-cutoff-and-same-draft-retry) Dated posted cash and source controls reconcile after partial supplier and full customer settlements. [Checkpoint 16](FINANCE-SETTLEMENT-INTEGRITY-20261208.md#native-customer-receipt-and-dated-controls) |
| 10. Balanced trial balance | Verified | Verified | 220,000.20 per side through December 20, and separate year-end and consolidation regressions. The COGS fixture posts exact PKR 21.69 per side. [Checkpoint 15](FINANCE-PERIOD-LEDGER-CONTROLS-20261208.md#native-cogs-cutoff-and-same-draft-retry) Dated AR and cash trial-balance rows agree with 114.83, 75.56 and zero AR across the two effective receipt dates. [Checkpoint 16](FINANCE-SETTLEMENT-INTEGRITY-20261208.md#native-customer-receipt-and-dated-controls) |
| 11. Posted-only statements | Verified | Verified | Native P&L, BS and cash agree to ledger and cutoff. Draft and future posting excluded. The cutoff refusal preserves the posted-only trial and P&L. On valid retry the COGS expense enters the P&L once. [Checkpoint 15](FINANCE-PERIOD-LEDGER-CONTROLS-20261208.md#native-cogs-cutoff-and-same-draft-retry) Dated operating cash excludes rejected and pending receipt drafts and reports exactly 42.36 once the approved revision is posted. [Checkpoint 17](FINANCE-RECEIPT-REVIEW-EVIDENCE-20261208.md#rejected-and-pending-drafts-in-dated-reports) |
| 12. AR control reconciliation | Partial | Verified | 10,000.15 equals invoice less two posted cash receipts for the supported path. Credit treatment remains blocked. The native report preserves pre-receipt and partial balances when rerun after final settlement. [Checkpoint 16](FINANCE-SETTLEMENT-INTEGRITY-20261208.md#native-customer-receipt-and-dated-controls) The revised receipt leaves native source and GL AR at PKR 81.53 with zero variance, while rejected and pending drafts leave AR at 123.89. [Checkpoint 17](FINANCE-RECEIPT-REVIEW-EVIDENCE-20261208.md#revised-receipt-workflow) Both native concurrency outcomes report zero dated AR variance, at 76.46 or 64.81 depending on the committed ordering. [Checkpoint 18](FINANCE-POSTED-RECEIPT-INTEGRITY-20261208.md#separately-committed-postgresql-save-and-post) |
| 13. AP control reconciliation | Partial | Partial | 69,999.83 equals bill less one approved payment. Tax and credit cases still need approved posting treatment. A 23.47 settlement brings posted AP to 36.55 with zero residual. The earlier recorded allocation is unchanged at posting. [Checkpoint 16](FINANCE-SETTLEMENT-INTEGRITY-20261208.md#approved-supplier-payment-cutoff-and-retry) The legacy fixture retains a neutral currency label while dated posted AP moves from 0.00 to 27.43 in both source and GL. [Checkpoint 18](FINANCE-POSTED-RECEIPT-INTEGRITY-20261208.md#independent-coverage-batches) |
| 14. Explainable bank variance | Blocked | Partial | Independent bank-to-GL review and zero residual verified, including retained uncleared items. Approve durable sign-off, identifiers and overlap handling. |
| 15. Opening double entry | Verified | Verified | Native capital journal and prior year-end carry-forward replay. |
| 16. Deterministic FX/revaluation | Blocked | Blocked | Same-currency proofs only. Approve authoritative rate choice, realized/unrealized differences, accounts, dates and rounding. Document-currency rendering uses persisted amounts and makes no FX conversion. [Checkpoint 15](FINANCE-PERIOD-LEDGER-CONTROLS-20261208.md#transaction-document-currency) |
| 17. Tenant-safe consolidation/intercompany | Partial | Partial | Existing same-currency two-book preparation/publish replay. Broader mapping, ownership and formal reviewer policies are open. |
| 18. Year-end audit history | Blocked | Blocked | Existing two-year linked evidence replay. Automatic nominal close and independently signed retention remain open. |

## Unified lifecycle stages

| Stage | Baseline | Candidate | Evidence and remaining action |
| --- | --- | --- | --- |
| 1. Entity | Verified | Verified | Native workspace and separate owned legal-entity/book fixtures run. |
| 2. Fiscal year | Verified | Verified | Modular consecutive years and configured periods replay. Fiscal-calendar finalization needs policy. |
| 3. Currency | Verified | Verified | PKR ledger and documents agree; unsupported mixed currencies fail closed in bank review. The native transaction view verifies stored PKR and EUR document values, with a neutral unknown-currency legacy value. [Checkpoint 15](FINANCE-PERIOD-LEDGER-CONTROLS-20261208.md#transaction-document-currency) |
| 4. Chart | Verified | Verified | Workspace chart, explicit account currency and PostgreSQL hierarchy regression. |
| 5. Opening balances | Verified | Verified | 100,000.00 prior-period posted capital agrees with the December opening. |
| 6. Customer | Verified | Verified | Native customer linked to the invoice in the joined fixture. |
| 7. Invoice | Verified | Verified | Native 50,000.37 invoice source and posted GL linked. |
| 8. Receipt | Verified | Verified | Two posted 20,000.11 receipts retain distinct bank and GL IDs. Native receipts of 39.27 and 75.56 post once each on their effective dates after cutoff refusal leaves a draft unchanged. [Checkpoint 16](FINANCE-SETTLEMENT-INTEGRITY-20261208.md#native-customer-receipt-and-dated-controls) The supported unposted edit requires fresh review, then posts PKR 42.36 only once and protects the posted receipt from edit. [Checkpoint 17](FINANCE-RECEIPT-REVIEW-EVIDENCE-20261208.md#revised-receipt-workflow) Ordinary single and mixed deletions preserve posted and reviewed receipts. Real PostgreSQL Save and Post contention produces one approved journal in each ordering. [Checkpoint 18](FINANCE-POSTED-RECEIPT-INTEGRITY-20261208.md#separately-committed-postgresql-save-and-post) |
| 9. Supplier | Verified | Verified | Owned supplier linked to the native bill. |
| 10. Bill | Verified | Verified | 100,000.00 native bill posted. Input tax still requires an approved policy. |
| 11. Payment | Verified | Verified | One independently approved 30,000.17 payment posted with immutable evidence and safe retry. An already reviewed payment posts through the same reviewed draft after cutoff rejection preserves both approval chains. [Checkpoint 16](FINANCE-SETTLEMENT-INTEGRITY-20261208.md#approved-supplier-payment-cutoff-and-retry) |
| 12. Bank import | Verified | Verified | Exact replay inserts zero rows, with equal legitimate amounts preserved and malformed cents rejected. The OFX action keeps a linked failure notification and removes the invalid file. Corrected input imports an audited unreconciled row. [Checkpoint 15](FINANCE-PERIOD-LEDGER-CONTROLS-20261208.md#independent-journal-and-bank-coverage) |
| 13. Reconciliation | Blocked | Partial | Independent dated matching and documented residual. Sign-off and overlap policy remain open. |
| 14. Asset acquisition | Verified | Verified | Native ordinary investment GL and separate modular register/capitalization proof. A native register-to-GL link is still missing. |
| 15. Depreciation | Partial | Partial | Modular exact depreciation linked to one posted journal and no duplicate period run. Decide automatic native linkage and register valuation propagation. |
| 16. Accrual/prepayment | Partial | Partial | Modular accrual reversal and typed 75.09 prepaid asset posting verified. Approve the recognition schedule separately. |
| 17. Tax | Blocked | Blocked | Existing facts unchanged. Approve rates, the native input-tax accounts and timing, and the scoped return/reconciliation requirements. |
| 18. Trial balance | Verified | Verified | Native cutoff trial and two-book trial replay. The native trial balance incorporates PKR 14.46 COGS once and reconciles remaining inventory at PKR 7.23. [Checkpoint 15](FINANCE-PERIOD-LEDGER-CONTROLS-20261208.md#native-cogs-cutoff-and-same-draft-retry) Native trial rows match all four as-of receipt snapshots. [Checkpoint 16](FINANCE-SETTLEMENT-INTEGRITY-20261208.md#native-customer-receipt-and-dated-controls) |
| 19. P&L | Verified | Verified | Native -49,999.63 and prepayment test zero expense, with posted source agreement. Native COGS contributes PKR −14.46 to net income after posting. [Checkpoint 15](FINANCE-PERIOD-LEDGER-CONTROLS-20261208.md#native-cogs-cutoff-and-same-draft-retry) |
| 20. Balance sheet | Verified | Verified | Native 120,000.20 equals liabilities plus equity, independently restored. |
| 21. Cash flow | Partial | Verified | The joined fixture has classified operating and investing movements, prior financing opening, and zero GL variance. Historical unclassified cases retain their explicit disclosure. The revised posted receipt contributes PKR 42.36 operating cash on its effective date. Pending and rejected receipts contribute zero. [Checkpoint 17](FINANCE-RECEIPT-REVIEW-EVIDENCE-20261208.md#rejected-and-pending-drafts-in-dated-reports) |
| 22. AR/AP reconciliation | Partial | Partial | Native cash payments reconcile both controls on the same ledger; approve credit posting and allocation treatment. Posted AP and cash reconcile to the separate payment fixture, and the native AR control preserves the partial balance historically. [Checkpoint 16](FINANCE-SETTLEMENT-INTEGRITY-20261208.md#native-customer-receipt-and-dated-controls) Dated AR and cash reconcile independently after both receipt orderings. A separate historical bill fixture preserves posted AP evidence without guessing its document currency. [Checkpoint 18](FINANCE-POSTED-RECEIPT-INTEGRITY-20261208.md#independent-coverage-batches) |
| 23. Close | Partial | Partial | Native close cutoff and modular close transitions verified; agree which actors sign the operational close. Native cutoff behavior is verified using fixtures. Modular authorized reopen replayed. Operator reopening of native books still needs an approved contract. [Checkpoint 15](FINANCE-PERIOD-LEDGER-CONTROLS-20261208.md#native-cogs-cutoff-and-same-draft-retry) |
| 24. Closed-period protection | Verified | Verified | Existing native and modular posting guards rerun. A prepared native COGS journal stays draft under the cutoff, with unchanged stock, reports and ledger state. [Checkpoint 15](FINANCE-PERIOD-LEDGER-CONTROLS-20261208.md#native-cogs-cutoff-and-same-draft-retry) Both native settlement actions show cutoff refusal with no financial or review changes on the rejected attempts. [Checkpoint 16](FINANCE-SETTLEMENT-INTEGRITY-20261208.md#approved-supplier-payment-cutoff-and-retry) |
| 25. Authorized adjustment/reversal | Partial | Blocked | Ordinary modular reversal replay and protected supplier reversal. Policy-controlled AP remains outside permitted corrections. |
| 26. Year-end | Blocked | Blocked | Exact opening roll-forward independently proved earlier and replayed; no approved automatic nominal sweep. |
| 27. Engagement/workpaper | Partial | Partial | The authorized draft workflow records and restores exact links to the owned statement, posted payment journal and approval step. Define a formal engagement review and signing policy. |
| 28. Evidence | Partial | Verified | Restored bank-row audit, document-to-journal and approval links, reviewer identity and a draft workpaper pointing to the exact sources. The OFX workflow retains a statement-linked failure notice and transaction actor evidence after successful import. [Checkpoint 15](FINANCE-PERIOD-LEDGER-CONTROLS-20261208.md#independent-journal-and-bank-coverage) The approved settlement retains its requests, reviewer steps and audited facts through retry. Native receipts have effective and posted dates and a source link. [Checkpoint 16](FINANCE-SETTLEMENT-INTEGRITY-20261208.md#approved-supplier-payment-cutoff-and-retry) The source link and two distinct receipt decisions, reviewer IDs and timestamps survive a populated PostgreSQL restore and idempotent replay. [Checkpoint 17](FINANCE-RECEIPT-REVIEW-EVIDENCE-20261208.md#verification) Posted receipt links, the older direct journal link, and approval request and step rows remain unchanged across mixed Payments selection. [Checkpoint 18](FINANCE-POSTED-RECEIPT-INTEGRITY-20261208.md#staff-payments-deletion) |
| 29. Review/sign-off | Blocked | Blocked | Independent payment approval proved. Formal bank, close and release sign-off requires named actors, decision/review boundaries and retention rules. |
| 30. AI analysis | Not run | Not run | No approved AI scope was established for this candidate. |
| 31. AI non-posting proof | Not run | Not run | Needs an approved read-only path and fake-provider acceptance before verification. |
| 32. Complete audit trail | Partial | Partial | Native restored payment, bank and draft-workpaper evidence plus modular audit regression. Establish lifecycle-wide retention and final signatures. The native posting preserves the preparer and posted timestamp. Modular reopen retains actor, time and reason. Native operator reopen evidence is still required. [Checkpoint 15](FINANCE-PERIOD-LEDGER-CONTROLS-20261208.md#native-cogs-cutoff-and-same-draft-retry) Native receipts retain the posting evidence but emit no separate actor event for the invoice status change. [Checkpoint 16](FINANCE-SETTLEMENT-INTEGRITY-20261208.md#native-customer-receipt-and-dated-controls) The original revision journal, request and review step are preserved. Separate status-transition actor and broader retention requirements remain open. [Checkpoint 17](FINANCE-RECEIPT-REVIEW-EVIDENCE-20261208.md#revised-receipt-workflow) |

## Outstanding owner and accountant decisions

- Bank review. Specify authoritative bank references for same-date, same-amount items, opening uncleared items and overlap handling. Decide who may independently confirm, sign or reopen a bank reconciliation and what durable evidence is required.
- Native supplier and credit treatment. Set correction effective date within an open period, the allocation treatment for partial and multiple bills, immutable original recorder requirements and handling of missing historical proof. Approve AR/AP credit posting accounts and native input-tax recognition and treatment.
- Asset, prepayment, and close. Approve how registers link to native journals and how depreciation affects register valuation. Specify prepayment recognition and rounding, year-end nominal sweep and closing-entry accounts, authorized reopening/closing evidence and independent sign-off.
- FX and consolidation. Approve functional/reporting currencies, policy rate and date by category, ledger/translation difference treatment, partial ownership and multiple or settled intercompany matching. Define version retention and independent publication sign-off.

## Fresh serial release run

```bash
export APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL=
XDEBUG_MODE=coverage php artisan test --compact --coverage --min=100 \
  --coverage-clover=/workspace/work/rc-clover.xml --log-junit=/workspace/work/rc-junit.xml
php scripts/verify-host-coverage.php /workspace/work/rc-clover.xml
```

| Measurement | Tests and assertions | Failures / errors / skips | Covered / executable | Uncovered | Runner / verifier exit |
| --- | --- | --- | --- | ---: | --- |
| Checkpoint 10, `c41b32e4dcdffe189037b22b56837af858a155c0` | 2,548 passed, 12,258 assertions | 0 / 0 / 0 | 15,164 / 16,752 (90.5205%) | 1,588 | 1 / 1 |
| Candidate, `35bfa9b6660ebee6a514262218af6e274cb7a82c` | 2,552 passed, 12,397 assertions | 0 / 0 / 0 | 15,262 / 16,850 (90.5757%) | 1,588 | 1 / 1 |

The complete candidate run took 30m 00s including the separate verifier. The assertions passed. Both exits reflect coverage below the unchanged 100% gate. The candidate covered 98 more lines against 98 additional executable lines. The uncovered count stayed at 1,588. Clover measured 89/90 lines for the new bank review service, 20/20 in the general-ledger API controller and 97/105 in the bank import service. Coverage in the existing approval, supplier posting and financial-statement services held at 157/164, 66/68 and 214/215 respectively. This checkpoint adds verification of real outcomes across those services. For the remaining coverage work, prioritize persisted approval transitions, supplier posting failure states, invalid legacy bank amounts and the largest uncovered groups in the Filament app (444), models (286), services (200) and HTTP controllers (183). Raw JUnit and Clover are retained privately outside Git. Commits after the measured code SHA contain documentation only.

GitHub returned zero push-triggered workflow runs for the exact code SHA. The release-remediation workflow targets its protected remediation branch or manual dispatch. The local suite and restore results above are independent of GitHub Actions.

**Synthetic demo ready.** The Chromium pilot and independent joined PKR fixture passed.

**Production V1 remains NO-GO.** The fresh independent gate failed and the open release decisions above still apply.
