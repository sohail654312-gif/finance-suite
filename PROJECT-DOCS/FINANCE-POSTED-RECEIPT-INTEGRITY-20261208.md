# Finance Suite checkpoint 18 — posted receipt integrity

The verified parent is `061dd96dae1ff39e15f76051e97d185728065fb5` on `codex/finance-receipt-review-evidence-20261208`. The clean checkout branched as `codex/finance-posted-receipt-integrity-20261208`. The measured code and tests are `89cf01f477a214a2affd765fdba7d1b509a017eb`. The evidence commit changes documentation only.

## Staff Payments deletion

The [native acceptance contract](FINANCE-SUITE-V1-ACCEPTANCE.md) retains posted history and the exact journal under review. The existing Bills and Credit Memos bulk actions use per-record selection handling. Payments now follows that handling and preserves the existing Filament policy check and the persisted selected-workspace write check. Both the Edit page Delete action and Payments list Delete selected action exclude receipts with a journal link or authoritative generated-journal evidence. The model checks the persisted receipt again under the same lock used by posting, so a previously loaded copy cannot delete a receipt that has since posted.

1. Use a disposable PKR workspace with a posted invoice for 123.89. Record one 20.58 receipt and post it after independent review. Record and post a separate 9.13 receipt below the rule threshold. It has a direct native journal link without generated-journal review evidence. Submit a third receipt for review and leave it pending. Record two plain drafts for 6.12 and 8.14.
2. Open the 6.12 draft through Payments and use **Delete**. Only that draft disappears. The reviewed but unposted receipt has no Delete action on its Edit page. The posted receipt's ordinary Edit URL returns 403.
3. From Payments select the 8.14 draft, both posted receipts and the reviewed draft. Open **Bulk actions** and confirm **Delete selected**. The eligible draft is removed. The posted sources, both journal links, posted lines, the pending review and the independent posted decision remain unchanged. Selecting the two posted receipts by themselves changes nothing. A delete attempt through the ordinary model persistence method on the previously loaded 9.13 draft also refuses after the receipt has posted.
4. The before/after checks compare invoice state, all retained receipt rows, journals and lines, approval requests and steps, audit rows and accounts. Posted cash remains 29.71 in the dated control for the selected workspace. The invoice less posted receipts leaves AR at 94.18 in both the source and GL, with zero variance.

A reviewed but unposted receipt retains its source evidence. Withdrawal and retention rules for reviewed drafts require a separate decision. A legacy record with a retained direct journal link is protected regardless of whether it has generated approval evidence. This checkpoint does not infer historical association from free-text references where both authoritative links are absent.

## Separately committed PostgreSQL save and post

Two signed-in application sessions use the real Payments edit and post Livewire actions. The preparer owns the test workspace, the poster is a current accountant, and a separate accountant holds the existing reviewer role. Fixtures are committed before starting the sessions. Each request uses its own PostgreSQL backend and transaction. The test observes `pg_blocking_pids` identifying the earlier operation as the later operation's blocker before the first commit.

| First operation | Observed later operation | Final approved and posted receipt | Dated AR | Dated cash |
| --- | --- | ---: | ---: | ---: |
| Save 41.36 over the reviewed 29.71 | Post waits and refuses the stale approval. A fresh reviewed draft then posts through Payments. | 41.36 | 64.81 | 41.36 |
| Post the approved 29.71 | Save waits and receives HTTP 403 after reading the newly posted row. The amount remains 29.71. | 29.71 | 76.46 | 29.71 |

Both outcomes use a posted invoice for 106.17. On November 17 the opening position is AR 106.17 and cash zero. The receipt journal is effective November 18 and posts November 19. In each ordering one balanced two-line journal is linked, the receipt value equals the approved amount, and dated source and GL AR reconcile at zero variance. The earlier approval decision and original invoice journal remain identical. An ordinary repeat posting request returns the same journal and report values.

## Independent coverage batches

- The earlier Clover report showed five uncovered lines in the existing `payments:post` command for a posting failure and an already-posted repeat. The command now has a regression for the missing and pending approval cases, where the receipt, journals, requests, steps, audit and balances remain unchanged. A correctly reviewed PKR 31.27 receipt posts once through the command and the repeat is reported as skipped. Cash is 31.27 and AR is 92.62.
- The earlier Clover report showed an uncovered return for missing authoritative posted currency evidence. The ordinary Bills list now has a read-only regression for an imported synthetic posting whose original reference does not identify a native bill currency. The display shows 27.43 with currency unknown. The related posted AP reports show 0.00 before the posting date and 27.43 with zero source-to-GL variance on the effective date. Bill and journal records are unchanged. This verifies the existing neutral convention and dated amount controls without defining any currency conversion rule.

Native historical partial aging and currency-aware PDF remain separate contracts. The current-date legacy aging and fixed-symbol invoice PDF do not provide that proof.

## Reproduction

Use PHP 8.5.13, Composer 2.11.3 and Xdebug 3.5.3. SQLite tests use `APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL=`. PostgreSQL tests use `APP_ENV=testing DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=55432 DB_DATABASE=finance_suite_test DB_USERNAME=finance_test DB_PASSWORD= DB_URL=` on verified loopback PostgreSQL 17.12. Confirm that the selected database is disposable before migrating or testing.

```bash
XDEBUG_MODE=off php artisan test --compact tests/Feature/NativeReceiptReviewTest.php tests/Feature/NativePayableResourceTest.php
XDEBUG_MODE=off php artisan test --compact tests/Feature/NativeReceiptReviewTest.php \
  tests/Feature/NativeReceiptSettlementTest.php tests/Feature/NativePayableResourceTest.php \
  tests/Feature/NativePayablePostingTest.php tests/Feature/Approval tests/Feature/PaymentPosting \
  tests/Feature/HostAccountingReportingIntegrityTest.php tests/Feature/FinancialReportConsistencyTest.php
XDEBUG_MODE=off php artisan test --compact tests/Postgres/ReceiptPostingConcurrencyTest.php
XDEBUG_MODE=off php artisan test --compact tests/Postgres tests/Feature/NativeReceiptReviewTest.php \
  tests/Feature/NativeReceiptSettlementTest.php tests/Feature/NativePayableResourceTest.php
vendor/bin/pint --dirty --format agent
vendor/bin/pint --test
XDEBUG_MODE=off vendor/bin/phpstan analyse --memory-limit=1G --no-progress
composer check-platform-reqs --lock
composer validate --no-check-publish
git diff --check
XDEBUG_MODE=coverage php artisan test --compact --coverage --min=100 \
  --coverage-clover=/workspace/work/posted-receipt-final-clover.xml \
  --log-junit=/workspace/work/posted-receipt-final-junit.xml
php scripts/verify-host-coverage.php /workspace/work/posted-receipt-final-clover.xml
```

To replay Chromium, use a fresh loopback SQLite workspace and array mail, seed a posted PKR 123.89 invoice, a historically linked posted receipt of 29.71, a reviewed draft of 37.24 and plain drafts of 6.12 and 8.14. Sign in as the fixture owner. Use single Delete on 6.12, inspect the posted and reviewed Edit pages, then use Delete selected on 29.71, 37.24 and 8.14. Independently check both retained receipt rows, the posted journal ID, the pending review and cash 29.71 / AR 94.18. Discard the SQLite fixture and browser session.

## Verification and comparable host coverage

| Check | Result |
| --- | --- |
| Closest tests at the parent | PASS · 13 tests, 369 assertions, 13.76 s, exit 0. |
| Focused SQLite and related cases | PASS · Core tests 14 / 503 assertions, 22.37 s. Related tests 213 / 1,813 assertions, 149.22 s. Both exit 0. |
| PostgreSQL receipt race | PASS · 2 tests, 112 assertions, 7.42 s, exit 0. Both predetermined orderings observed at an actual PostgreSQL lock. |
| PostgreSQL related cases | PASS · 50 tests, 1,566 assertions, 199.41 s, exit 0. The two receipt race orderings also passed three separate isolated repeats, 112 assertions per repeat. |
| Signed-in Chromium 156.0.8078.79 | PASS · Signed-in single and mixed deletion through Payments. The UI reports one of three selected records deleted, retains posted and reviewed rows and denies posted Edit. Independent SQLite checks confirm the same journal link, pending decision, cash 29.71 and AR 94.18. Exit 0 in 47 s. |
| Static and locked runtime checks | PASS · PHP lint, Pint, PHPStan, Composer platform requirements and validation, exit 0. |
| Full serial PHP/Xdebug | PASS for tests · 2,599 passed, 13,740 assertions, 0 failures, 0 errors, 0 skips. Runner exit 1 at its 100% coverage threshold, 1962 s wall time. |
| Independent host coverage verifier | FAIL · 15,713 / 16,940 lines (92.7568%), 1,227 uncovered, verifier exit 1. |

The prior raw reports identify measured code `50f1a5f265c80f247b1c4aa6faf9de2b21ddfde8`. The published parent differs from that code only by documentation.

| Measurement | Tests | Assertions | Failures | Errors | Skips | Covered / executable | Coverage | Uncovered |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Prior host baseline | 2,596 | 13,623 | 0 | 0 | 0 | 15,695 / 16,926 | 92.7272% | 1,231 |
| Candidate host run | 2,599 | 13,740 | 0 | 0 | 0 | 15,713 / 16,940 | 92.7568% | 1,227 |

Net uncovered-line change is -4. Covered lines changed by +18 and executable lines changed by +14.

| Representative area | Prior covered / executable | Candidate covered / executable | Uncovered change |
| --- | ---: | ---: | ---: |
| Receipt model and Filament | 95/101 | 108/115 | +1 |
| Native receipt posting command | 9/14 | 14/14 | -5 |
| Legacy bill display and posted controls | 77/79 | 78/79 | -1 |
| Generated journal review and decisions | 309/320 | 309/320 | +0 |

The receipt model's remaining uncovered deletion branch is the fallback for a model instance that has never been saved. The ordinary guarded deletion paths are exercised.

The raw JUnit and Clover reports are retained outside Git. Local verification and GitHub Actions are checked separately. The 18-gate and 32-stage matrix records the new evidence with the existing statuses and criteria.

**Synthetic demo ready** for ordinary receipt operations. **Production NO-GO** under the independent 100% gate and the [accountant decision sheet](FINANCE-V1-COVERAGE-DEBT-20261208.md#accountant-decision-sheet). Review withdrawal and retention, historical aging, native reopening, supplier corrections and credit allocations, tax, FX, bank overlap, year-end and independent sign-off remain open. Next safe milestone is a separately committed PostgreSQL race between ordinary receipt deletion and posting, to verify both orderings at the new deletion guard.
