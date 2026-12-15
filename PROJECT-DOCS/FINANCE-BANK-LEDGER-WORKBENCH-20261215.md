# Finance V1: read-only bank-to-ledger review

Baseline: 035353a39a77e3529215d93f16c9cd9b938ab97d, the synthetic pilot and recovery checkpoint.

## Operator workflow

Open **Banking → Bank Statements → Review posted ledger** on an owned statement. This new modal is independent of the existing categorization/reconcile action, which this change does not modify. The review uses the persisted selected workspace and is available only where the app panel's current workspace, ordinary statement view policy and existing accounting-writer authorization all agree. No new role, endpoint, ledger logic, write, export, or deployment was introduced.

- Record the review cutoff and recorded currency. Compare the statement's implied opening and closing against posted-ledger opening and closing.
- Read **Known uncleared ledger movement** separately from **Unexplained closing difference**. An adjusted arithmetic tie is not approval, reconciliation, or sign-off. Do not modify the ledger merely to force a tie.
- Review ambiguous groups, bank-only rows, uncleared ledger IDs, and rows outside the period. Counts cover all results; each evidence list displays at most 10 samples to keep the modal usable. Seek the independently verified bank reference before selecting any candidate match in a separate approved workflow.
- If the recorded currency or a posted opening basis cannot be established, the review explains why it is unavailable rather than changing the account or displaying a fabricated zero.


## Currency labels

The bank-statement list and legacy discrepancy display had hard-coded USD labels. They now use the linked, same-workspace account's recorded ISO currency. When the account currency is missing or untrusted, amounts explicitly say **currency unknown**; the form no longer prelabels entered amounts as dollars. This is presentation only, not a change to transaction currency, the stored statement, or reconciliation maths. It does not independently establish the currency of a historical statement.

## Synthetic acceptance

| Scenario | Verified behaviour |
| --- | --- |
| Ambiguous and unmatched inputs | The real native modal reports the synthetic PKR 13.02 residual, ambiguous group, and out-of-period row. The source statement and imported rows remain unchanged. |
| Unverified account basis | The modal reports that the review is unavailable and does not render ledger totals. An ordinary viewer cannot open the accounting-writer action. |
| Joined pilot | The modal displays posted closing PKR 108,799.93 and uncleared movement PKR −1,200.12. The adjusted residual is zero; the modal explicitly distinguishes it from approval. The existing AP preview, duplicate-import proof, dated controls and no-write checks remain in the same synthetic workflow. |
| Currency presentation | A single synthetic list displays PKR 108.33 and EUR 46.07 correctly; an account with no currency shows 19.29 (currency unknown), never USD. |
| Recovery | The existing disposable PostgreSQL restore replays and compares all 11 digested tables, links and dated reports after the newly extended native lifecycle fixture. No real data or provider is used. |

## What remains deliberately disabled

The 18-gate/32-stage release matrix is not promoted by a user-facing review alone. Before implementing real sign-off, agree authoritative bank references for same-date/same-amount items, overlapping statements and opening outstanding items; assign independent review and reopening authority; and record evidence retention. No automatic matching rule or sign-off button has been introduced. The separate incomplete Xero callback remains outside this work. A protected hosted pilot still requires its setup and recovery sign-off; no staging or production deployment occurred.

### Decision worksheet for the accountant and owner

| Open decision | Conservative starting proposal, not an approved rule | Proof needed before automation |
| --- | --- | --- |
| Authoritative bank reference | Accept the source bank's documented stable reference for a specific account; treat identical date/amount without an authoritative reference as ambiguous. | At least two anonymized examples of true duplicates, legitimate repeated values, and overlap across files; identify which fields are guaranteed by that bank. |
| Overlap and timing | Keep overlapping source files and explain exceptions; do not silently drop or automatically carry opening outstanding items. | Confirm the bank's statement boundary and whether each outstanding opening item comes from a prior dated reconciliation. |
| Review and reopen | Keep the preparer and final reviewer separate. Reopening is a discrete authorized decision with a reason, linked evidence and timestamp. | Name eligible roles, agree who can reopen, and confirm how approved work is superseded without changing history. |
| Evidence retention | Retain the original statement reference, source receipt, review values, supporting evidence and reviewer decision according to an agreed retention policy. | Confirm who owns the archive and the retention period; test retrieval and restoration without sending live data to an unauthorized destination. |

Suggested pilot sign-off evidence: a dated copy of the above decisions, a synthetic replay with both a tied and an ambiguous statement, re-review after restoring into a fresh database, and evidence that no permission was expanded. An adjusted arithmetic tie is not a reviewer decision.

## Targeted verification

- SQLite: bank-ledger, joined lifecycle, statement resource integrity and CSV suites — **16 passed / 323 assertions**. The modal assertions used the real Livewire bank statement action, not a separate desktop browser session.
- PostgreSQL 17.12, disposable localhost: bank-ledger and both logical restore suites — **6 passed / 497 assertions**. The joined pilot restore completed in **1.486 seconds** with the same 11 table digests and linked report values; this synthetic timing is not a production recovery objective.
- Pint and diff checks passed. An earlier full run was stopped when the currency presentation fix was added; its partial output is not used as verification.

### Exact final host suite

The final full SQLite host suite passed **2,616 tests / 14,298 assertions**, zero failures, errors or skips (294.83 seconds). The independent PCOV verifier measured **15,862 / 17,066 executable lines = 92.9450%**; **1,204 lines are uncovered** and the unchanged 100% production gate still fails. Relative to the prior measured run, 23 more executable lines were covered and the executable inventory grew by 29. These are application-cloud results, not GitHub Actions or a live deployment.
