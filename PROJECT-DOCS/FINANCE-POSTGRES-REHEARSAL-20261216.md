# Finance Suite: PostgreSQL release rehearsal

**Tested code:** [`0e0f017cf1e0ae2ee2abf027ba6ff6c3b0d4e1f9`](https://github.com/sohail654312-gif/finance-suite/commit/0e0f017cf1e0ae2ee2abf027ba6ff6c3b0d4e1f9), tree `437e4f65a2a247a726af736a2e4cb94024d9e3dd`. The rehearsal used the exact tracked blobs and modes with locked dependencies. This note changes documentation only.

## Verified on 16 December 2026

- PostgreSQL 17.12: **39 tests, 1457 assertions**, 0 failed, 0 errors, 0 skipped. Ran the entire `tests/Postgres` directory against a fresh disposable loopback database. No real customer data or live providers.
- Synthetic PKR pilot: ledger closing **108,799.93** and unexplained bank variance **0.00**; receivables **10,000.15** and payables **69,999.83**. A second database restored from a logical dump matched 11 table digests, approval links and financial reports. Restore command: **1.156s** for this fixture only, not a production recovery time.
- The separate comparative statements backup/restore case also passed, with matching digests and report drill-through. The suite includes ledger, approval, credit and inventory contention and year-end/consolidation fixtures.
- Prior exact-code evidence: 3,152 SQLite tests passed; unchanged verifier reported 17,530 of 17,530 host lines covered. This rehearsal did not rerun the SQLite suite.

## Release decision

**Local rehearsal PASS. Production not approved.** This is not a hosted staging run, a production recovery test, an accountant's sign-off, or execution of all 32 lifecycle stages as one scenario. No deployment or main merge; no live bank, tax, payment or customer effects.

Next: obtain approval for a **private hosted staging rehearsal** using a disposable PostgreSQL database, individual accounts for operator/reviewer and disabled outbound integrations. In parallel, ask the accountable finance reviewer to sign or reject the documented decisions on opening balances, bank ambiguities, credits/corrections, closing/reopening, tax, FX and year-end evidence. Require an exact-candidate release pipeline, staging access/role checks, and a staging backup, restore and rollback before a hosted customer pilot decision. Keep open gates in the [release candidate matrix](FINANCE-V1-RELEASE-CANDIDATE-20261208.md) open until independently verified.
