# Finance Suite V1 acceptance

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


**NOT ACCEPTED.** Initial correction candidate; no professional tax/IFRS/audit certification.

| Accounting gate | Evidence / disposition |
|---|---|
| 1. Balanced journals | Candidate exact decimals; direct lifecycle/legacy bypass proof remains |
| 2. Cross-tenant journals/accounts impossible | PARTIAL: native and modular API/form boundaries use current persisted team membership and accounting write roles at 73574665; foreign account/book references and stale selection are rejected. Eventless model/SQL ownership changes and complete ledger acceptance remain open. |
| 3. Posted history immutable | Candidate modular insertion/reparent guards; legacy/bulk SQL bypass unresolved |
| 4. Controlled correction/reversal | Modular opposite entries; candidate fixes book/provenance/reports; legacy reversal unsafe |
| 5. Closed-period protection | Candidate configured-period regressions PASS; default missing-calendar rejection and production setup rejection PASS. Disabled module, other ledgers and production database concurrency remain unproven. |
| 6. Authorized reopening/evidence | Reasons/events exist; authenticated approval and durable evidence incomplete |
| 7. Approval bypass prevention | PARTIAL: native invoice, bill, receipt and supplier-payment posting can use source-bound generated journal review at a8a7452c. Reversal review, historical recorder evidence, direct SQL and complete audit acceptance remain open. |
| 8. Account hierarchy | SaveAccount guards cycles/parents; direct/concurrent bypass not proved |
| 9. GL/source reconciliation | PARTIAL: native invoice/receipt/bill/payment sources reconcile to host posted journals at f1642484. Parallel ledgers, credit postings, corrections and complete lifecycle reconciliation remain open. |
| 10. Balanced trial balance | PARTIAL: native source fixture yields exact 1,260.40 per side; dated journal queries ignore the current balance cache. Complete currency/consolidation acceptance remains open. |
| 11. Posted-only statements | PARTIAL: exact native P&L/BS, direct cash flow and concurrent report locks verified at 73574665. Historical classification review, complete FX/consolidation and full lifecycle acceptance remain open. |
| 12. AR control reconciliation | PARTIAL: native invoice 240.25 less posted receipt 100.10 agrees with AR 140.15. Credit applications are reported as unsupported; complete AR acceptance remains open. |
| 13. AP control reconciliation | PARTIAL: native bill/payment ledger controls and independent payment review verified at 1b8afbee. Actual review/post screens and contention pass; taxed/credited AP, provider proof and complete lifecycle acceptance remain open. |
| 14. Explainable bank variance | Summary/sign-off exist; end-to-end fixture not executed |
| 15. Opening double entry | Validation/approval exist; actual GL opening posting not proved |
| 16. Deterministic FX/revaluation | Models/actions exist; decimal/GL reconciliation not executed |
| 17. Tenant-safe consolidation/intercompany | PARTIAL: actual group report/configuration UI rechecks every member permission at 73574665. Modular book/entity ownership, exact arithmetic and complete intercompany elimination remain unaccepted. |
| 18. Year-end audit history | Reference/state workflow; closing journal/reopening history not proved |

## Candidate regressions

2026-12-02 native workflow update: source `f16424844b3bd7f6d41eb3bde73ec25d54747f9f`,
[run 46859381722](https://github.com/sohail654312-gif/finance-suite/actions/runs/46859381722),
passes **812 focused tests / 3,915 assertions**, PHPStan, targeted formatting and the locked
dependency audit. **19 PostgreSQL cases / 312 assertions** and **24 exact restored tables** also
pass, including three native payable lock races. The full suite passes **2,399 cases /
10,720 assertions**, zero failures/errors/skips. Coverage remains release-blocking at
**14,293 / 15,912 = 89.8252890900%**, with **1,619 uncovered lines**; required 100%.
Digest-verified artifact 15594804597 preserves the raw JUnit/Clover evidence.
`NativePayablePostingTest` uses actual invoice, receipt, bill/item and supplier-payment records;
`NativePayableResourceTest` executes real Filament create/approval/post/payment actions.
No SALE-GL or BILL-GL stand-in is used for these native documents. The native subset proves
assets 1,200.25 = liabilities/equity 1,200.25 and net income 180.10. It preserves one-cent
discrepancies, reports pending cash postings, and rejects fabricated historical FX conversion.
It does not accept all 18 gates or the complete 32-stage lifecycle.

2026-12-02 approval update: [modular approval integrity](../tests/Feature/JournalApprovalPostingIntegrityTest.php)
already covers source-bound GL approval. The native candidate adds [persisted evidence and reviewer checks](../tests/Feature/Approval/NativeApprovalEvidenceBoundaryTest.php),
[actual invoice/journal submission and posting](../tests/Feature/Approval/NativeApprovalPostingBoundaryTest.php)
and [two-worker decision races](../tests/Postgres/NativeApprovalConcurrencyTest.php).
Source `8456a738` passed 762 focused cases / 3,619 assertions with the earlier dependency lock;
the patched-lock source `2aaca6b2` passed 2,366 host tests / 10,501 assertions, 16 PostgreSQL cases / 266 assertions and 23-table restoration. The mandatory coverage gate still fails at 89.8141%. This is bounded evidence,
not acceptance of gate 7 or the integrated lifecycle. No gate or lifecycle stage is removed.

At cf9e537, `tests/Feature/FinanceIntegrityRegressionTest.php` passes **33 cases / 76 assertions** in cloud PHP 8.5/SQLite. It covers decimal validation/storage loss, caller lifecycle state, individual posting validation, immutability, entity ownership, reversal/report/drill-through reconciliation, statement signs, strict date normalization, cash balances and configured/setup/production period controls. Provider/schema recovery passes **55 cases / 156 assertions**. Exact run/job evidence is in [the review baseline](REVIEW-REPAIR-BASELINE.md).

Further evidence: at 7ef57f5, the unchanged 33 accounting and 55 provider/schema cases plus 93 host integrity cases PASS. At 53d2a7f, Pint, unchanged level-5 PHPStan and all 1,312 full-suite cases PASS; enforced host coverage FAILS at 66.3530% (9,379/14,135 executable lines). The former green job's forwarded-option ordering bypassed the threshold; this is corrected with an independent fail-closed Clover check and preserved artifact. The 100% requirement remains unmet, not waived. New estimate/setup/schema corrections are under verification. Focused results do not accept V1 or authorize public deployment. Windows pcntl prevents strict local application install; Linux execution supplies the application evidence without local Docker.

## 32-step integrated lifecycle

All remain **BLOCKED / NOT EXECUTED** as one integrated acceptance scenario: entity; fiscal year; currency; chart; opening balances; customer; invoice; receipt; supplier; bill; payment; bank import; reconciliation; asset acquisition; depreciation; accrual/prepayment; tax; trial balance; P&L; balance sheet; cash flow; AR/AP reconciliation; close; closed-period protection; authorized adjustment/reversal; year-end; engagement/workpaper; evidence; review/sign-off; AI analysis; AI non-posting proof; complete audit trail.

The synthetic ledger regression is not a demo tenant or a substitute for this lifecycle. Execute public actions against reproducible fixtures and prove Assets = Liabilities + Equity, balanced trial balance, reconciled controls and complete evidence. Live providers may remain BLOCKED only behind complete safe contract/sandbox boundaries that never fabricate production acknowledgements.

Resolve Critical/High findings, establish supported Linux/authenticated dependency execution, run every release gate and complete the exhaustive review. Main remains unchanged until acceptance is green.
