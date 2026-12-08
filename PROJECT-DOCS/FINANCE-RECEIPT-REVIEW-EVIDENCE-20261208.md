# Finance Suite checkpoint 17 — native customer receipt review

The verified parent is `ca79af520b20ed4c24e27f5e92c338a0d4446708` on `codex/finance-settlement-integrity-20261208`. The clean checkout branched as `codex/finance-receipt-review-evidence-20261208`. Code and tests were measured at `50f1a5f265c80f247b1c4aa6faf9de2b21ddfde8`. This evidence commit changes documentation only.

## Revised receipt workflow

The [native acceptance contract](FINANCE-SUITE-V1-ACCEPTANCE.md) requires a new review when source facts change. The receipt editor retains the ordinary unposted workflow. The existing generated-journal service detects the changed amount and requires the revised draft to receive its own decision. The posted edit restriction uses the existing Filament authorization path and rechecks the database row when saving.

1. Open Payments as the staff preparer in a synthetic PKR workspace. Use the posted invoice for PKR 123.89 and record a receipt of PKR 31.27 effective November 18, 2026. The receipt has a persisted invoice and workspace and no posted journal link.
2. Choose **Submit ledger journal for review**. From **Pending Approvals**, a separate accountant with the configured reviewer role sees the receipt reference, the effective date and both PKR 31.27 lines. The preparer, who also has the configured reviewer role in the fixture, cannot see their own review. Approve independently at 11:00 UTC.
3. From Payments, use **Edit** and **Save changes**. Invalid numeric input leaves the receipt, invoice, journals, decisions, account balances and audit rows unchanged. Saving PKR 42.36 at 12:00 UTC updates the same unposted receipt. The original PKR 31.27 journal draft and its approved request, reviewer and decision timestamp remain identical.
4. Choose **Post to ledger**. The action refuses to post and directs the operator to submit the current generated journal for review. There is still only one receipt draft at this point. Posted AR is PKR 123.89 and cash is zero. No financial or review evidence changes on the refused attempt.
5. Submit the revised receipt from Payments and review it in **Pending Approvals**. The new approved request and new journal refer to the same receipt, have a different fingerprint and present balanced PKR 42.36 lines. The new independent decision is recorded at 13:10 UTC. Both approval decisions are visible in persisted evidence. Both drafts remain unposted until the staff post action.
6. Post once from Payments. The final journal is effective November 18 and is posted November 19 at 08:45 UTC in the automated fixture. Its two lines debit cash and credit AR by PKR 42.36. The posted invoice journal remains unchanged and the invoice becomes partial. The old draft stays unposted and its approval and review step remain identical.
7. Payments no longer offers **Edit** or **Post to ledger** on the posted receipt. The ordinary Edit URL returns HTTP 403. Repeating the existing posting service returns the same journal without changing evidence. The edit save checks the fresh receipt under the same row lock used for posting.

| Effective date | Posted receipt cash | Posted AR source and GL | Residual |
| --- | ---: | ---: | ---: |
| November 17 | 0.00 | 123.89 | 0.00 |
| November 18, before approved posting | 0.00 | 123.89 | 0.00 |
| November 18, after approved posting | 42.36 | 81.53 | 0.00 |

PKR 81.53 is the independently calculated difference between the invoice and the final receipt. The dated native controls report and operating cash-flow report reconcile it against the posted journals. Journal and decision rows supply the audited amounts, parties and times. No separate actor event is recorded for the invoice status transition.

## Rejected and pending drafts in dated reports

The second fixture saves a zero amount and uses the existing review action. Submission refuses the nonpositive amount and creates no journal or approval. A valid PKR 31.27 draft is independently rejected with the persisted reviewer, time and reason. Posting is refused with the full receipt, journal, approval, audit and balance snapshot unchanged. The preparer saves PKR 16.24 and submits a new pending draft. The original rejection remains on file.

On November 17, 18 and 19, cash reports show zero opening, zero operating receipts, zero closing and zero variance. Posted AR matches the sole posted invoice journal at PKR 123.89 with zero variance. The recorded receipt appears as one pending posting. An inverted cash-flow date range returns 422, with no financial or audit mutation on any of the reads.

The legacy native aging service is current-date and pending-only. Historical partial aging and a PKR receipt or aging PDF were not used as proof. The existing document PDF is an invoice presentation and its template uses a fixed dollar symbol. A historical aging basis and a currency-aware PDF contract remain separate decisions.

## Reproduction

Run on PHP 8.5.13 with Composer 2.11.3 and Xdebug 3.5.3. For SQLite commands, use `APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL=`. PostgreSQL uses `APP_ENV=testing DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=55432 DB_DATABASE=finance_suite_test DB_USERNAME=finance_test DB_PASSWORD= DB_URL=` only on the disposable local PostgreSQL 17.12 cluster. Confirm server identity and data directory before running the PostgreSQL test command.

```bash
XDEBUG_MODE=off php artisan test --compact tests/Feature/NativeReceiptReviewTest.php
XDEBUG_MODE=off php artisan test --compact tests/Feature/NativeReceiptReviewTest.php \
  tests/Feature/NativeReceiptSettlementTest.php tests/Feature/Approval \
  tests/Feature/HostAccountingReportingIntegrityTest.php tests/Feature/FinancialReportConsistencyTest.php
XDEBUG_MODE=off php artisan test --compact tests/Postgres tests/Feature/NativeReceiptReviewTest.php \
  tests/Feature/NativeReceiptSettlementTest.php tests/Feature/Approval/NativeApprovalPostingBoundaryTest.php
vendor/bin/pint --dirty --format agent
vendor/bin/pint --test
XDEBUG_MODE=off vendor/bin/phpstan analyse --memory-limit=1G --no-progress
composer check-platform-reqs --lock
composer validate --no-check-publish
git diff --check
XDEBUG_MODE=coverage php artisan test --compact --coverage --min=100 \
  --coverage-clover=/workspace/work/receipt-review-final-clover.xml \
  --log-junit=/workspace/work/receipt-review-final-junit.xml
php scripts/verify-host-coverage.php /workspace/work/receipt-review-final-clover.xml
```

For Chromium use a fresh, loopback SQLite app with an array mailer, seed a provisioned PKR chart, an ordinary team owner, a separate accountant, the PKR 123.89 posted invoice and the existing generated-journal reviewer rule. Sign in separately as each actor and follow the walkthrough. Match both review modals to the debit and credit amounts, check the stale decision notice, and check the receipt link and control balances after posting. Discard the SQLite fixture and its temporary login credentials.

For populated restore, use new loopback PostgreSQL source and destination databases. Seed the same approved and revised receipt through the existing services, then `pg_dump --format=custom --no-owner --no-privileges` and `pg_restore --exit-on-error --no-owner --no-privileges` into the destination. Independently join `payments` to `invoices` and the posted journal, and each generated journal's `Payment:<id>` source to its request and decision step. Verify two independent approvals, the original and revised amounts and decision timestamps, and that only the revised journal is linked and posted. Sum posted journal lines through November 18 separately from the invoice less receipt amount. Replay the existing posting call and the dated native control on the restored data and compare ordered table digests again.

## Verification

| Check | Result |
| --- | --- |
| Closest baseline receipt and approval regressions | PASS · 11 tests, 164 assertions, 8.78 s, exit 0. |
| New focused SQLite regressions | PASS · 2 tests, 205 assertions, 7.54 s, exit 0. |
| Related SQLite approval, native receipt and accounting reports | PASS · 150 tests, 1,209 assertions, 103.74 s, exit 0. |
| Focused PostgreSQL and existing contention tests | PASS · 46 tests, 1,233 assertions, 200.40 s, exit 0. |
| Populated PostgreSQL dump, restore and replay | PASS · 13 populated tables match ordered row digests before and after an idempotent replay. Independent restore SQL found two approved revisions, one linked and posted, cash 42.36, AR 81.53 from both GL and source, and signed trial-balance residual 0.00. The existing service returned the same posted journal. Exit 0, 16 s. |
| Signed-in Chromium 156.0.8078.79 | PASS · Two separate signed-in contexts exercised create, exact journal review, edit, stale approval refusal, fresh approval, post and Edit denial. Independent SQLite reads confirmed both revisions, one journal link and cash 42.36 / AR 81.53. A draft form opened before posting also received HTTP 403 when it tried to save after posting. Exit 0 in 56 s. |
| Static and locked runtime checks | PASS · lint, Pint, PHPStan, Composer platform requirements and validation exit 0. |
| Full serial PHP/Xdebug | PASS for tests · 2,596 passed, 13,623 assertions, 0 failures, 0 errors, 0 skips. Runner exit 1 at its 100% coverage threshold, 2062 s wall time. |
| Independent host coverage verifier | FAIL · 15,695 / 16,926 lines (92.7272%), 1,231 uncovered, verifier exit 1. |

## Comparable host coverage

The prior raw JUnit and Clover reports identify `01148dd90327321b64d28d65b3274ba25406cef7`. Only documentation differs between that measured baseline and this checkpoint's published parent.

| Measurement | Tests | Assertions | Failures | Errors | Skips | Covered / executable | Coverage | Uncovered |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Prior host baseline | 2,594 | 13,418 | 0 | 0 | 0 | 15,683 / 16,919 | 92.6946% | 1,236 |
| Candidate host run | 2,596 | 13,623 | 0 | 0 | 0 | 15,695 / 16,926 | 92.7272% | 1,231 |

Net uncovered-line change is -5. Covered lines changed by +12 and executable lines changed by +7.

| Representative area | Prior covered / executable | Candidate covered / executable | Uncovered change |
| --- | ---: | ---: | ---: |
| Receipt Filament | 83/92 | 93/99 | -3 |
| Generated journal and reviewer UI | 72/77 | 74/77 | -2 |
| Receipt posting, approval and journal review | 301/311 | 301/311 | +0 |
| Posted reports | 294/294 | 294/294 | +0 |

The first coverage batch selected the ordinary receipt editor from the baseline Clover report, including the page's unexercised edit flow. The second selected the generated-journal submission refusal, extending it through rejection and a new pending revision in the dated AR and cash reports. The report checks add behavioral evidence irrespective of line movement. The 100% threshold and source filters remain unchanged. Raw JUnit and Clover reports are retained privately outside the repository.

**Synthetic demo ready** for the supported receipt revision workflow. **Production NO-GO** under the unchanged [accounting gates](FINANCE-V1-RELEASE-CANDIDATE-20261208.md#unified-accounting-gates) and [accountant decision sheet](FINANCE-V1-COVERAGE-DEBT-20261208.md#accountant-decision-sheet). Native reopening, supplier corrections and credit allocations, tax, FX, bank overlap, year-end and independent sign-off remain open. The next safe receipt check is to verify the ordinary Payments bulk-action contract against posted history and replay a narrowly scoped save/post contention test on PostgreSQL.
