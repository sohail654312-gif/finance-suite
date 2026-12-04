# Synthetic financial lifecycle evidence

## Verified generated journal review (2026-12-04)

Invoices, bills, customer receipts and supplier payments can submit their generated journal for independent review. Drafts retain source and preparer evidence. Review exposes the persisted debit and credit lines. A changed posting plan requires a new review. The source workflow posts and links the approved draft atomically.

Source a8a7452c run 47281963444: 2502 tests / 11307 assertions, zero failures/errors/skips; 25 PostgreSQL cases / 399 assertions; 24 exact restored tables; static analysis, formatting, audits and builds pass. Mandatory coverage 14760/16378 (90.1209%), 1618 uncovered. Digest-verified artifact 15818820544.

Generic review for reversals and other generated entries remains open. Historical recorder evidence, database enforcement, taxed/credited postings and complete 18-gate and 32-stage acceptance remain open.


## Verified supplier-payment review — 4 December 2026

Exact 1b8afbee run 47162866963: 2500 host tests / 11261 assertions, zero failures/errors/skips; focused stages 122 cases / 584 assertions and 863 cases / 4147 assertions (41 overlapping cases; 944 unique cases / 4529 assertions); 25 PostgreSQL cases / 397 assertions; 24 exact restored tables. PHPStan, full/targeted Pint, audits, builds and manifest checks pass. Coverage 14626/16230 (90.1170671596%); required 100%. Digest-verified artifact 15757487325. No whole-project acceptance.

The existing bill screens now record an already-made supplier payment for posting review. The authenticated recorder is immutable; the team is derived from the persisted bill. Approval binds the exact amount, date, method, reference, bank selection, posted bill and policy. Submitter/recorder self-review is rejected; current membership, accounting role and reviewer role are rechecked. Source or policy changes invalidate approval, and posting also checks its readable approval summary. Reviewed payment records cannot be deleted through model entry points, and posted approval metadata is immutable.

Owners/admins can configure supplier-payment policies through the existing resource, using exact cent thresholds and team-scoped reviewer roles. Policies with review history support deactivation and retain that history during normal, quiet and bulk deletion attempts. Actual policy, bill, pending-approval and payment-history actions are tested. PostgreSQL observes duplicate approval, approval/edit and duplicate posting contention; the backup fixture retains approved supplier cash and review records. Tests assert that no provider payment request is sent. Historical records with unknown makers remain blocked by an applicable payment policy; no maker is invented during migration. A generic JournalEntry policy still blocks automatically generated cash journals until its separate review workflow exists. This is bounded posting control, not complete AP, audit, provider or 32-stage acceptance.

Current raw evidence: finance-suite-1b8-*. ZIP SHA-256: 4848b8e1d1ce77cb99798f74cbf7064404a43078b12422b433014d28b3d296e9. Previous increments below are historical baselines. No merge, release, paid resource or production mutation occurred.


## Verified reporting and authoring increment — 3 December 2026

Exact 73574665 run 47064668204: 2460 host tests / 11066 assertions, zero failures/errors/skips; 904 focused cases / 4335 assertions; 22 PostgreSQL cases / 351 assertions and 24 exact restored tables. PHPStan, full/targeted Pint, audits and builds pass. Artifact 15700898884 ZIP digest verified. Mandatory coverage is 14492/16088 (90.0795624068%); required 100%. Whole-project acceptance remains incomplete.

Actual cash flow now reports exact posted receipts/payments and distinguishes operating, investing and financing activity. Transfers/noncash entries are excluded; unclassified historical cash remains visibly incomplete. Native fixture operating cash is 60.10, financing is 1,000.00 and ending cash is 1,060.10. Consistent reports hold shared team/account locks; three PostgreSQL cases observe a real writer waiting. Native account and journal screens enforce current team/role permissions, exact cents and atomic journal creation. Group reports require independent current access to every member; configuration requires accounting authority. These controls remain separate from full accounting acceptance.

Laravel is patched from 13.40.0 to 13.43.0 for CVE-2026-142611 / GHSA-cq3g-fj94-c8p3. The audited Linux resolver changed no other package and preserved root constraints. Current raw reports are finance-suite-735-*; ZIP SHA-256 d62e2c90f5a9c565fc8a54ca9835666f8677a2e0c2e32cdd276f122a2f41fad2. No merge, release or production deployment occurred.


This milestone implements `tests/Feature/FinancialLifecycleAcceptanceTest.php`. Run it with
`php artisan test --compact tests/Feature/FinancialLifecycleAcceptanceTest.php`.
Execution results and exact SHA belong in the milestone verification report. Until that run succeeds,
the scenarios below are **IMPLEMENTED / EXECUTION PENDING**, not accepted stages.

The authoritative lifecycle is the 32-step sequence in `FINANCE-SUITE-V1-ACCEPTANCE.md`.
This suite advances one reconciled ledger path; it does not certify all 32 stages.
No provider, bank, tax, payment, deployment, or production integration is invoked.

## Verified native document subset

Source `f16424844b3bd7f6d41eb3bde73ec25d54747f9f` passes **812 focused cases / 3,915 assertions**
in [run 46859381722](https://github.com/sohail654312-gif/finance-suite/actions/runs/46859381722).
The original modular ledger fixture below remains distinct. The new native fixture uses
`InvoicePostingService`, `PaymentPostingService`, `BillPostingService` and `BillPaymentPostingService`
against actual persisted document records and their journal links. The bill is also exercised through
the existing create, approval, posting and record-payment screens. Recording payment describes cash
already paid; it does not send money to a provider.

Native amounts: posted invoice 240.25; receipt 100.10; supplier bill 60.15; payment 40.00; posted
capital 1,000.00. AR is 140.15, AP 20.15 and cash 1,060.10. Trial-balance totals are exactly
1,260.40 each side; net income is 180.10; assets and liabilities/equity are each 1,200.25.
The earlier-date report excludes both later cash postings. A deliberately corrupted current balance
cache does not change dated journal reports. One-cent cost of goods appears exactly once.

This advances bounded portions of stages 5–11, 18–20 and 22. Historical FX display is covered;
FX revaluation, provider payment, taxed/credited bills, full cash-flow classification, independent
payment approvals, concurrent statement snapshots and parallel-ledger unification remain open.
The complete 32-stage scenario is not accepted. This exact source also passes **19 PostgreSQL
cases / 312 assertions**, including three observed native payable lock races, and **24 tables** agree
exactly after backup/restore with posted bills, bill items and supplier payments retained. Full host
tests pass **2,399 cases / 10,720 assertions**, zero failures/errors/skips. Mandatory coverage still
fails at **89.8252890900%**, leaving **1,619 lines** uncovered. The artifact ZIP digest was verified.

## Fixture and independent reconciliation

Two independent users own separate persisted teams. Tenant A creates a USD accrual entity, book,
2026 fiscal calendar and chart through authenticated APIs. January and February accounting periods
are created through the public `CreatePeriod` action. No setup-mode or approval policy is disabled.
There are no configured approval thresholds in this fixture; it does not prove reviewer approval.

Seven accounts start at zero. The following six January journals are created and posted through the
general-ledger HTTP API. `SALE-GL`, `BILL-GL`, receipts and payments are deliberately named ledger
fixtures: they are not sales-invoice, purchase-bill or payment-subledger acceptance.

| Reference | Debit | Credit | USD |
|---|---|---|---:|
| CAPITAL | Cash | Capital | 1,000.00 |
| SALE-GL | Receivable | Revenue | 240.25 |
| RECEIPT-GL | Cash | Receivable | 100.10 |
| BILL-GL | Expense | Payable | 60.15 |
| PAYMENT-GL | Payable | Cash | 40.00 |
| ACCRUAL | Expense | Accrued liability | 25.05 |

Expected January turnover is **1,465.55 debits = 1,465.55 credits**. Account balance assertions use
BC Math independently of report presentation: cash 1,060.10; receivable 140.15; payable credit 20.15;
accrued liability credit 25.05; capital credit 1,000.00; revenue credit 240.25; expense debit 85.20.
The trial-balance signed sum is exactly zero. January net income is 155.05, assets 1,200.25,
liabilities 45.20 and equity 1,155.05. Assets equal liabilities plus equity.

A balanced but unposted 99,999.99 draft must have no financial effect. Tenant B is denied journal
reads, posting and statements. Six report endpoint regressions independently reject Tenant B's book
from Tenant A, including comparative and drill-through. Cached identities with a revoked persisted
selection are rejected. Filament and Livewire reject a foreign book; Livewire rechecks ownership
after revocation between requests.

January is soft-closed through `TransitionPeriod`; posting the draft must fail with no state change.
The public `ReverseJournal` action creates a balanced 25.05 compensating entry in open February,
preserves the original posting timestamp and provenance, and rejects a second reversal. January
income remains 155.05. February cumulative assets remain 1,200.25; liabilities become 20.15 and
equity 1,180.10. The drill-through includes the original January expense rows. Posting actor,
posting timestamp, tenant ID, reversal link, state and line amounts are asserted as persisted evidence.
This is not proof of a complete tamper-resistant audit log.

## 32-stage disposition

“Pending” means executable assertions exist but their final CI result must be recorded. “Blocked”
means this scenario does not establish that stage; it is not a claim that every associated module is absent.

| # | Authoritative stage | Initial state / action / expected result | Disposition |
|---:|---|---|---|
| 1 | Entity | Owned user/team; API creates entity and book with persisted ownership | Pending |
| 2 | Fiscal year | No calendar; API creates 2026 calendar; action creates non-overlapping Jan/Feb periods | Pending |
| 3 | Currency | Entity configured USD; all fixture amounts USD; no FX or currency-change workflow | Partial, pending |
| 4 | Chart | Empty chart; API creates seven accounts with debit/credit normal balances | Pending |
| 5 | Opening balances | Zero ledger; CAPITAL posts 1,000.00 each side; opening-balance module not exercised | Partial, pending |
| 6 | Customer | No customer subledger object is created | Blocked |
| 7 | Invoice | SALE-GL verifies ledger effect only; actual invoice lifecycle unexecuted | Blocked |
| 8 | Receipt | RECEIPT-GL leaves receivable 140.15; allocation/payment records unexecuted | Blocked |
| 9 | Supplier | No supplier subledger object is created | Blocked |
| 10 | Bill | BILL-GL verifies ledger effect only; actual bill lifecycle unexecuted | Blocked |
| 11 | Payment | PAYMENT-GL leaves payable credit 20.15; provider/payment workflow unexecuted | Blocked |
| 12 | Bank import | No bank feed imported | Blocked |
| 13 | Reconciliation | Cash movement reconciles to ledger, but no bank statement matching/sign-off | Blocked |
| 14 | Asset acquisition | No asset register object or acquisition journal | Blocked |
| 15 | Depreciation | No depreciation run | Blocked |
| 16 | Accrual/prepayment | ACCRUAL posts 25.05 and reverses next period; prepayment workflow unexecuted | Partial, pending |
| 17 | Tax | No computation/filing/acknowledgement workflow | Blocked |
| 18 | Trial balance | Posted account turnover 1,465.55 per side and signed balances exactly zero; draft excluded | Pending |
| 19 | P&L | API net income 155.05 from posted 240.25 revenue minus 85.20 expense | Pending |
| 20 | Balance sheet | API assets 1,200.25 equal liabilities 45.20 plus equity 1,155.05 | Pending |
| 21 | Cash flow | API beginning zero, movement/ending 1,060.10; classification explicitly remains incomplete | Partial, pending |
| 22 | AR/AP reconciliation | Ledger receivable/payable reconcile, but customer/supplier open items unexecuted | Blocked |
| 23 | Close | Open January transitions to soft-closed; full operational closing checklist unexecuted | Partial, pending |
| 24 | Closed-period protection | January draft posting rejected and remains draft, balances unchanged | Pending |
| 25 | Authorized adjustment/reversal | Authenticated owner context; compensating February entry and duplicate rejection; independent reviewer threshold not exercised | Partial, pending |
| 26 | Year-end | No year-end closing/reopening workflow | Blocked |
| 27 | Engagement/workpaper | No engagement object created | Blocked |
| 28 | Evidence | Posting/reversal record evidence checked; engagement evidence workflow unexecuted | Blocked |
| 29 | Review/sign-off | Independent human review/sign-off workflow unexecuted | Blocked |
| 30 | AI analysis | No AI invoked | Blocked |
| 31 | AI non-posting proof | No adversarial AI action scenario | Blocked |
| 32 | Complete audit trail | Persisted timestamps/actors/provenance checked; full lifecycle durable audit evidence unexecuted | Blocked |

## Reporting isolation correction and limits

Previously, the six statement HTTP actions checked only the report capability and the raw query
checked book existence. Filament and Livewire similarly accepted a book ID after authentication.
`OwnedStatementBook` now refreshes the persisted identity and checks selected-team membership,
book ownership and the book's legal entity ownership at every public report read. Drill-through
also requires the account to belong to that book's entity/team. Filament's book ID is locked and
both UI surfaces repeat authorization before fetching report data.

The raw `StatementQuery` remains an internal query taking an explicit book ID. Its callers must
establish authority; this batch does not certify all jobs, exports or other indirect callers. The
report engine still presents rounded floating-point totals and cash movements remain unclassified;
large-value precision and complete cash-flow classification remain separate release work.

These tests run with synthetic isolated data. SQLite execution alone cannot prove PostgreSQL
concurrency or production acceptance. All original release gates, including 100% host executable
line coverage and the complete 32-stage lifecycle, remain mandatory.
