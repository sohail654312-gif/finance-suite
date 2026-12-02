# Finance Suite V1 acceptance

**NOT ACCEPTED.** Initial correction candidate; no professional tax/IFRS/audit certification.

| Accounting gate | Evidence / disposition |
|---|---|
| 1. Balanced journals | Candidate exact decimals; direct lifecycle/legacy bypass proof remains |
| 2. Cross-tenant journals/accounts impossible | Candidate cross-entity checks; owning-user boundary unresolved and Critical |
| 3. Posted history immutable | Candidate modular insertion/reparent guards; legacy/bulk SQL bypass unresolved |
| 4. Controlled correction/reversal | Modular opposite entries; candidate fixes book/provenance/reports; legacy reversal unsafe |
| 5. Closed-period protection | Candidate configured-period regressions PASS; default missing-calendar rejection and production setup rejection PASS. Disabled module, other ledgers and production database concurrency remain unproven. |
| 6. Authorized reopening/evidence | Reasons/events exist; authenticated approval and durable evidence incomplete |
| 7. Approval bypass prevention | PARTIAL: modular GL binds posting to source approval; host invoice/manual-journal guards and two PostgreSQL decision races are verified at 2aaca6b2. Payment approval, direct SQL, complete audit acceptance and generated-journal review remain open. |
| 8. Account hierarchy | SaveAccount guards cycles/parents; direct/concurrent bypass not proved |
| 9. GL/source reconciliation | Candidate reversal history fix; parallel ledgers unresolved |
| 10. Balanced trial balance | Query exists; full posted/subledger fixture not executed |
| 11. Posted-only statements | Candidate retains original posted effects plus opposite reversal; draft exclusion tests pending |
| 12. AR control reconciliation | NOT VERIFIED; open items/listener not proof of posted GL reconciliation |
| 13. AP control reconciliation | NOT VERIFIED; payment records not proof of posted GL reconciliation |
| 14. Explainable bank variance | Summary/sign-off exist; end-to-end fixture not executed |
| 15. Opening double entry | Validation/approval exist; actual GL opening posting not proved |
| 16. Deterministic FX/revaluation | Models/actions exist; decimal/GL reconciliation not executed |
| 17. Tenant-safe consolidation/intercompany | NOT VERIFIED; owned book/entity boundary missing |
| 18. Year-end audit history | Reference/state workflow; closing journal/reopening history not proved |

## Candidate regressions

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
