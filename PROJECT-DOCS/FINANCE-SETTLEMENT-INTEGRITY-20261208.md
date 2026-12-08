# Settlement integrity · 2026-12-08

Published parent `0dd9d1c6190deec8d3f49fb9aa815f9e1a6b80e6` on `codex/finance-period-ledger-controls-20261208`. Baseline measured code `49a4d5b71d6a23862eda34f78021c244acc89445`. This checkpoint measured `01148dd90327321b64d28d65b3274ba25406cef7` on `codex/finance-settlement-integrity-20261208`. The published parent and this checkpoint's evidence commit each add documentation after the corresponding measurement.

## Approved supplier payment cutoff and retry

1. Use the existing Bills workflow for a posted PKR 60.02 bill and a separate PKR 101.07 cash opening. The ordinary Record payment for review action records a synthetic already-made 23.47 payment effective June 2, 2026. The bill has one payment row, its recorded cash summary is 23.47, and its outstanding amount becomes 36.55 at recording.
2. The preparer cannot see their own decision in Pending Approvals. A separate authorized accountant with the existing configured reviewer role approves the payment. The existing generic journal rule additionally requires that reviewer to approve the exact balanced generated draft. The approval requests and ordered step records include the original applicant, decision maker, decision time and reviewed facts. The draft remains unposted and the payment retains a null journal link. The June 2 posted AP control still shows 60.02 and reports one pending bill payment.
3. Set the disposable team's native cutoff to June 3 and use Post approved payment. The ordinary notification identifies the effective date and cutoff. The refused attempt preserves the full approved requests and steps, the payment row and journal draft, recorded allocation and outstanding amount, posted accounts, and the June 2 trial balance and native control report.
4. Restore the open test fixture. The same action posts the same approved draft once. The effective date remains June 2 while the independent posting timestamp is June 3 at 16:00 UTC. The journal debits AP and credits cash by 23.47 each. The bill still has one allocation and the same 36.55 outstanding. The bill and opening journals and both approval chains retain their original evidence. The action is hidden after posting, and a repeated service request returns the same posted journal.

| Posted as-of position | Cash | AP ledger | Posted bill source | AP residual | Pending payments |
| --- | ---: | ---: | ---: | ---: | ---: |
| June 1 | 101.07 | 60.02 | 60.02 | 0.00 | 0 |
| June 2 before successful retry | 101.07 | 60.02 | 60.02 | 0.00 | 1 |
| June 2 after successful retry | 77.60 | 36.55 | 36.55 | 0.00 | 0 |

The expected cash is 101.07 minus 23.47, and expected payable is 60.02 minus 23.47. Both independently agree to the posted GL. The recorded and posted views reconcile after successful posting without deducting the allocation twice. Clearing a synthetic cutoff exercises retry and does not establish an operator reopen workflow.

## Native customer receipt and dated controls

The eligible staff user creates a receipt against their own posted PKR 114.83 invoice. Invalid numeric input leaves the invoice, receipt count, journals, reports and audit rows unchanged. The ordinary receipt form now persists the selected workspace, which previously left the receipt without a usable team. The existing cutoff still denies posting the November 20 receipt when the fixture closes before November 21. The ordinary action now displays the existing refusal instead of surfacing a domain exception. The saved receipt and all ledger and audit snapshots remain unchanged.

Restoring open book conditions allows the November 20 receipt of 39.27 to post on November 21 at 11:11 UTC, leaving 75.56 outstanding and the invoice partial. The later receipt of 75.56 is effective November 25 and posts on November 26 at 12:34 UTC. It settles the invoice. Each receipt debits cash and credits AR by its exact amount. Repeating posting returns the same journal with unchanged totals and source records. The posted invoice journal remains identical.

| Effective as-of date | Expected AR outstanding and GL | Posted cash | AR residual |
| --- | ---: | ---: | ---: |
| November 19 | 114.83 | 0.00 | 0.00 |
| November 20 | 75.56 | 39.27 | 0.00 |
| November 24 | 75.56 | 39.27 | 0.00 |
| November 25 | 0.00 | 114.83 | 0.00 |

Both the control API and posted trial balance match the independent amounts after both receipts exist. The control API rejects November 31 without changing evidence. These are the existing dated posted-only controls. The legacy aging service is current-date and pending-only, so this checkpoint did not use it to attest historical aging of partial invoices. The native receipt shows its persisted invoice link, balanced journal, effective date and posting timestamp. It does not emit a separate actor audit event for the invoice status change. Approval, correction and record-retention decisions remain open.

## Verification

PHP 8.5.13, Xdebug 3.5.3, Composer 2.11.3 and disposable PostgreSQL 17.12. Use testing configuration, synthetic data and the stated disposable database. The serial host run used SQLite memory and local failing proxies for external HTTP.

```bash
# Exact two fixed entry-point cases on SQLite.
XDEBUG_MODE=off php artisan test --compact tests/Feature/NativeReceiptSettlementTest.php \
  tests/Feature/Approval/BillPaymentPostingApprovalTest.php \
  --filter='reconciles a partial and final receipt|retains approved payment and journal evidence'

XDEBUG_MODE=off php artisan test --compact tests/Architecture \
  tests/Feature/{NativeReceiptSettlementTest,NativePayablePostingTest,FinancialReportConsistencyTest,HostAccountingReportingIntegrityTest}.php \
  tests/Feature/Approval/BillPaymentPostingApprovalTest.php tests/Feature/PaymentPosting

# Use the verified finance_suite_test database on PostgreSQL loopback port 55432.
XDEBUG_MODE=off php artisan test --compact tests/Postgres tests/Feature/NativeReceiptSettlementTest.php \
  tests/Feature/Approval/BillPaymentPostingApprovalTest.php

vendor/bin/pint --test
XDEBUG_MODE=off vendor/bin/phpstan analyse --memory-limit=1G --no-progress
composer check-platform-reqs --lock
composer validate --no-check-publish
git diff --check 0dd9d1c6..01148dd9

XDEBUG_MODE=coverage php artisan test --compact --coverage --min=100 \
  --coverage-clover=/workspace/work/settlement-integrity-final-clover.xml \
  --log-junit=/workspace/work/settlement-integrity-final-junit.xml
php scripts/verify-host-coverage.php /workspace/work/settlement-integrity-final-clover.xml
```

| Check | Outcome |
| --- | --- |
| SQLite two entry-point cases | 2 tests, 164 assertions, 5.95 s, exit 0. |
| SQLite focused and architecture | 136 tests, 1,513 assertions, 68.30 s, exit 0. |
| PostgreSQL focused and existing concurrency | 76 tests, 1,275 assertions, 162.86 s, exit 0. |
| Pint, PHPStan, Composer platform and validation, Git whitespace | All exit 0. |
| Chromium 156.0.8078.79 | Exit 0 in 23 s. Signed-in staff observed both cutoff notifications and one successful retry per document after clearing the disposable fixture cutoff. Independent SQLite reads found one posted supplier payment, one posted receipt and balances of 116.87 cash, 36.55 AP and 75.56 AR in the combined browser fixture. |
| GitHub Actions | No push or pull-request runs for the exact measured code. Event filters do not select this isolated branch. |

For the browser replay on a fresh migrated local SQLite database, seed an approved synthetic bill payment and a prepared receipt, lock their effective dates, sign in as the ordinary staff owner, and attempt the two post actions from the bill payment history and Payments list. After checking the refusal messages, restore the open test fixture and post through the same actions. Verify the two original rows, linked journal IDs, hidden repeat actions and separate exact balance reads. Remove the disposable database afterward.

## Comparable serial host coverage

The archived baseline and candidate use PHP 8.5.13/Xdebug 3.5.3 and the same app-line Clover scope.

| Revision | Tests | Assertions | Failures | Errors | Skips | Covered / executable | Coverage | Uncovered |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Baseline `49a4d5b7` | 2,592 | 13,254 | 0 | 0 | 0 | 15,671 / 16,915 | 92.6456% | 1,244 |
| Candidate `01148dd9` | 2,594 | 13,418 | 0 | 0 | 0 | 15,683 / 16,919 | 92.6946% | 1,236 |

The changes are +12 covered lines and +4 executable lines, with 8 fewer uncovered lines. JUnit recorded 1,994.53 s and the runner took 2,016 s at the shell. Artisan reported 2,006.77 s. The coverage runner with `--min=100` exited 1. The independent Clover verifier exited 1. The 100% host gate failed.

| Area | Baseline covered / executable | Candidate covered / executable | Absolute change in uncovered lines |
| --- | ---: | ---: | ---: |
| Bills Filament | 263/275 | 263/275 | +0 |
| Pending approvals and generated journal action | 70/77 | 72/77 | -2 |
| AP payment and approval services | 422/435 | 422/435 | +0 |
| Receipt Filament | 73/88 | 83/92 | -6 |
| Receipt model and posting service | 54/56 | 54/56 | +0 |
| Native control and ledger reports | 183/189 | 183/189 | +0 |

## Checklist and verdict

The [18-gate and 32-stage matrix](FINANCE-V1-RELEASE-CANDIDATE-20261208.md#unified-accounting-gates) adds this checkpoint's bounded evidence. Accounting gates remain at 8 verified, 6 partial and 4 blocked. Lifecycle stages remain at 19 verified, 7 partial, 4 blocked and 2 not run. No eligibility or policy status changed.

**Synthetic DEMO ready** for the verified native payable and receipt cutoff and retry workflows. **Production NO-GO** under the unchanged host gate and [open accountant decisions](FINANCE-V1-COVERAGE-DEBT-20261208.md#accountant-decision-sheet). Native reopen, controlled AP reversal and allocations, credits, tax, FX, bank overlap and review, closing evidence and independent sign-off remain open.

Next safe task is to exercise the existing staff Edit Payment and Submit ledger journal for review actions for an unposted receipt. After editing an independently reviewed draft's amount, verify the prior approval cannot post it, a fresh approved draft posts once, and the dated AR and cash reports use the new exact amount. The service path already has a regression for changed receipt facts. The added check would join it to the ordinary staff actions.
