# Native supplier-payment correction readiness

This checkpoint documents a proposed correction contract and adds a read-only evidence preview. A correction needs an approved accounting contract and an implementation that keeps AP and GL in agreement.

## Established behavior

| Rule | Existing implementation and verification |
|---|---|
| Native payment and allocation | A host `BillPayment` belongs to one bill and records cash already paid. The modular payment proposal is a separate record. Multiple payment rows can settle the same bill. Supplier credits use separate immutable applications. Cash plus credits is capped by the bill total, and the bill derives its outstanding amount from settlement history. [BillPayment](../app/Models/BillPayment.php) · [Bill](../app/Models/Bill.php) · [VendorCreditApplication](../app/Models/VendorCreditApplication.php) · [Settlement tests](../tests/Feature/BillPaymentSettlementBoundaryTest.php) · [Modular payment proposal](../modules/accounting-bill-payments/src/Models/BillPaymentProposal.php) |
| Authority and original recorder | Native write authority uses the current persisted selected team and owner, admin, or accountant membership. The recorder is stamped from the authenticated actor into immutable `BillPayment.requested_by`. Journal ownership and later edit or approval actors provide different evidence. A legacy null remains unknown. [PersistedTeamAccess](../app/Support/PersistedTeamAccess.php) · [BillPayment](../app/Models/BillPayment.php) · [Posting approval tests](../tests/Feature/Approval/BillPaymentPostingApprovalTest.php) |
| Existing approval | The supplier-payment posting rule governs an unposted payment. Approval binds the payment amount, date, method, reference, bank selection, posted bill, and policy. Decisions exclude the preparer and known recorder. Posting rechecks the chain and the persisted approval summary. A separate journal rule can govern the original generated journal. [ApprovalCandidateSnapshot](../app/Services/ApprovalCandidateSnapshot.php) · [ApprovalService](../app/Services/ApprovalService.php) · [BillPaymentPostingService](../app/Services/BillPaymentPostingService.php) · [Posting approval tests](../tests/Feature/Approval/BillPaymentPostingApprovalTest.php) |
| Journal, close cutoff, and source link | Posting debits AP and credits cash in one balanced journal. The service links the payment and journal in the same transaction and returns the original journal on a valid retry. The host journal rejects dates before the team's `books_locked_before` cutoff. The native payment and journal retain their posted history. [BillPaymentPostingService](../app/Services/BillPaymentPostingService.php) · [HasPayableLedgerPosting](../app/Concerns/HasPayableLedgerPosting.php) · [JournalEntry](../app/Models/JournalEntry.php) · [Journal history tests](../tests/Feature/LegacyJournalPostingHistoryTest.php) · [PostgreSQL posting races](../tests/Postgres/NativePayablePostingConcurrencyTest.php) |
| AP/GL coherence and containment | Dated AP control compares posted bill totals less posted supplier cash with the GL payable balance. It surfaces credit applications separately. Source-linked supplier-payment journals are blocked at the shared generic reversal method before a compensating journal can be created. [NativeControlReconciliationService](../app/Services/NativeControlReconciliationService.php) · [Journal reversal guard](../app/Models/JournalEntry.php) · [Control and guard tests](../tests/Feature/NativePayablePostingTest.php) |
| Audit and transaction evidence | Approval requests and steps retain the candidate, reviewer, decision, and timestamps. Source and journal links anchor the original records. Native settlement writers serialize allocation checks on the bill. Existing records provide posting evidence. A correction needs its own durable request and decision history. [ApprovalRequest](../app/Models/ApprovalRequest.php) · [ApprovalStep](../app/Models/ApprovalStep.php) · [ApprovalSourceLock](../app/Services/ApprovalSourceLock.php) · [PostgreSQL settlement races](../tests/Postgres/BillSettlementConcurrencyTest.php) |

## Proposed correction contract for approval

- Limit the first correction to one known-recorder posted payment on one bill. Record the reason, original payment/bill/journal identities, source lines and amounts, currency evidence, and a separately chosen effective date. A legitimate partial settlement of a bill is represented by a full payment row for less than the bill total.
- Require an eligible independent reviewer to approve the exact source facts, effective date, proposed AP allocation effect, and reversing entries under an explicitly authorized correction policy. Exclude the preparer and verified original recorder. Revalidate current authority, approved evidence, allocation state, original journal, period, and control accounts inside the posting transaction. Supersede stale approvals with fresh review.
- Use the authorized effective date in an explicitly verified open period. Preserve the original bill, payment, journal, approval evidence, and historical settlement. Post the exact opposite AP/cash entries for the approved amount with immutable links to the original and correction decision.
- Record a dated compensating AP allocation alongside the journal in the same transaction. Offset the approved cash allocation by its approved amount and recompute outstanding amounts and status from effective-dated settlement history. Earlier as-of results must retain the original allocation. A failed posting must leave AP, GL, source links, and audit evidence consistent.
- Enforce one posted correction per authorized source in the first supported scope. A successful retry returns the existing linked correction, and a conflicting request fails. Coordinate source and settlement locks with the existing bill, payment, credit, and journal writers. Require database-backed uniqueness and PostgreSQL contention evidence before release.

## Owner and accountant decisions

| Decision | Approval needed |
|---|---|
| Economic event and effective date | Define which recorded mistakes versus actual returned funds qualify and who supplies the corrected date. Select the authoritative native open-period source and its relationship to the host cutoff. Define the separate authority and audit process for any reopening. |
| Allocation scope | Confirm full correction of one payment row. Decide whether to permit partial correction of a row, bills with multiple payments or vendor credits, replacement payments, and status or ageing effects. A multi-bill payment allocation requires a separate model decision. |
| Identity, currency, and evidence | Approve acceptable immutable provenance and currency sources. The host payment lacks transaction currency and legacy rows can lack a recorder. Define authorized evidence recovery or keep such records out of scope. |
| Authority and audit | Approve the correction submitters, independent reviewer roles, thresholds, evidence retention, and treatment of rejected or superseded requests. Decide how to handle prior ledger-only reversals and reconcile historical AP differences under a separate approved workflow. |

## Read-only preview

`SupplierPaymentCorrectionPreview::inspect(paymentId, effectiveDate)` is an internal application boundary for the persisted selected team's accounting writers. It returns observed evidence and reason codes. Foreign and missing payment IDs share the scoped lookup outcome. The preview uses the native cutoff as a date check. Passing the cutoff still produces `open_period_unverified` because the correction requires a verified open accounting period. Transaction currency comes from the existing source semantics, so the preview reports it as unrecorded for native payments. Multiple cash payments and supplier credits are reported as observed allocations that require a scope decision. [Preview service](../app/Services/SupplierPaymentCorrectionPreview.php) · [Preview tests](../tests/Feature/SupplierPaymentCorrectionPreviewTest.php)

## Verification

The clean starting worktree was `29cb41aedc4ec815e68b900443db845b2ed3a1aa`. Draft PR #30 pointed to `8cfd98e914ae9cae6330fea4595b5fbbe782ba70`. The candidate application tree is `7dacfa06ce29096bd8a55d0b851394a85be89896`. Both serial host runs used PHP 8.5.13, Xdebug 3.5.3, SQLite, matching dependency locks, and the repository's PHPUnit configuration in separate worktrees.

```sh
XDEBUG_MODE=coverage php artisan test --compact --coverage --min=100 --coverage-clover="$REPORT_PREFIX-clover.xml" --log-junit="$REPORT_PREFIX-junit.xml"
php scripts/verify-host-coverage.php "$REPORT_PREFIX-clover.xml"
```

| Serial host run | Tests | Assertions | Failures / errors / skips | Covered / executable | Uncovered | Coverage |
|---|---:|---:|---:|---:|---:|---:|
| Baseline | 2,514 | 11,457 | 1 / 0 / 0 | 14,836 / 16,440 | 1,604 | 90.2433% |
| Candidate | 2,525 | 11,563 | 0 / 0 / 0 | 14,933 / 16,551 | 1,618 | 90.2242% |

Both independent coverage checks exited 1 against the 100% gate. The baseline Plaid webhook dispatch test failed in the full run and passed when rerun alone. The candidate passed the full run. The 16,411 distinct executable locations common to both reports counted 14,810 covered on baseline and 14,808 on candidate, so aggregate movements should be read alongside the differing inventories and baseline outcome.

Focused SQLite passed 220 tests and 1,345 assertions. The final preview-only SQLite run passed 9 tests and 86 assertions. PostgreSQL 17.12 passed 84 feature tests and 573 assertions plus 13 existing concurrency tests and 201 assertions. Pint, PHPStan, and the locked dependency audit passed. The added regressions covered the incomplete approval-chain rejection and inactive cash-control rejection in the serial Clover comparison.

Next evidence targets are an invalid existing supplier-payment journal link on posting retry, invalid persisted policy evidence at decision time, and preview handling of a previously linked reversal or invalid historical amounts. Production correction authority, allocation policy, and audited accounting-period evidence remain open.
