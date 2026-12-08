# Customer and vendor portal reliability · 2026-12-08

Parent `700b71fa683ed34a8ba9a0d5fd955d659900a2d3` on `codex/finance-v1-coverage-debt-20261208`. Measured candidate `306d3848f79c0221d3af525a2effb8bcea522a31` on `codex/finance-portal-reliability-20261208`. The prior coverage measure belongs to `bcd463b2e63ca59a56ccaaa8b3871d3eecf688bb`; the intervening parent commits changed documentation only.

## Verified behavior

- Filament Shield can evaluate its global staff-role check for a customer or vendor principal. Those identities have no staff roles. A normal staff member still fails the existing Horizon check, and the super-admin fixture still passes it.
- The customer panel uses the customer's stored given and family names. Each portal lists records for its own guard, and the read-only Details action uses the same owner check. Invoice and bill detail show the source number, dates, total and recorded payment status. Bill detail also shows the recorded amount paid.
- The dashboard labels describe the actual calculation. Open invoice and bill totals sum document face amounts where status is other than paid. Partially paid documents contribute their face amount. These figures do not provide aged or net AR/AP balances.
- The invoice PDF works through the existing customer and staff table actions. Both use the same streamed download and source invoice. The template reads the customer address and email from existing fields and reads the persisted item tax amounts. The vendor's existing My Credits history remains available.
- The native invoice portal has no separate receipt or payment-history view. The native vendor panel has no bill PDF action. The existing modular API regression cases were run separately. Posted history, roles, accounting rules and the release verifier are unchanged.

## Local Chromium replay

Use the locked dependencies and republish matching Filament assets into an isolated public directory with `php artisan filament:assets`. Start the app on loopback with `APP_ENV=testing`, a fresh SQLite file, fresh local application key, file sessions and outbound browser requests blocked. Run `php artisan migrate --no-interaction` against that file before creating the fixtures. Do this only in a disposable sandbox. Use the app's model factories and team fixture helper as in `tests/Feature/PortalRenderingTest.php`. For manual sign-in, set generated synthetic passwords on the customer and vendor factories and open separate browser contexts for each account. Remove the SQLite file and sandbox storage after replay.

| Synthetic account | Steps and expected observation in Chromium |
| --- | --- |
| Customer A | `/portal/login` → Dashboard showing Open invoice total 215.42 → My Invoices showing `SMOKE-INVOICE-A` only → Details → Close → PDF. Download name `invoice_SMOKE-INVOICE-A.pdf` and %PDF- signature verified. Text extraction matched the invoice number, customer name and email, and 215.42. |
| Customer B | Sign in independently → Dashboard showing 807.71 → My Invoices showing `SMOKE-INVOICE-B` only → Details → Close. |
| Customer with no records | Sign in independently → Dashboard showing 0.00 → My Invoices showing No invoices yet. |
| Vendor A | `/vendor-portal/login` → Dashboard showing Open bill total 52.17 → My Bills showing `SMOKE-BILL-A` only → Details → Close → My Credits showing 13.49 only. |
| Vendor B | Sign in independently → Dashboard showing 998.27 → My Bills showing `SMOKE-BILL-B` only → Details → Close → My Credits showing 899.31 only. |
| Vendor with no records | Sign in independently → Dashboard showing 0.00 → My Bills showing No bills yet → My Credits showing No credits yet. |

Chromium 156.0.8078.79 passed all six sign-ins and the steps above. The final replay took 45 seconds and exited 0. The replay used temporary assets matching the locked Filament package and waited for Livewire to initialize before clicking detail actions. An independent SQLite digest over invoices, bills, payments, bill payments, credits, journal headers and lines, and accounts stayed equal before and after. The browser fixture tests display values. The feature tests independently post a synthetic receipt and bill payment through the application services, verify partial status and the bill payment amount of 11.04, then compare ordered snapshots of 15 accounting and evidence tables. The browser verifies a functioning PDF download. Domain tests cover scoped records and posted journal links.

## Local checks

PHP 8.5.13, Xdebug 3.5.3, Composer 2.11.3 and disposable PostgreSQL 17.12 on loopback. The focused workflow combines portal rendering and sign-in tests with the existing portal-access tests. The second batch adds vendor and customer history boundaries, staff and modular portal/API checks plus architecture. A third regression run covers native invoice and receipt posting, payables and supplier-payment approval.

```bash
# From the repository checkout with the configured host PHP 8.5 and locked dependencies.
XDEBUG_MODE=coverage php artisan test --compact \
  tests/Feature/PortalRenderingTest.php tests/Feature/PortalSignInWorkflowTest.php tests/Feature/Portal \
  --coverage-clover=/workspace/work/portal-focus-clover.xml

XDEBUG_MODE=off php artisan test --compact tests/Architecture \
  tests/Feature/VendorHistoryResourceBoundaryTest.php tests/Feature/CustomerCreditResourceBoundaryTest.php \
  tests/Feature/Api/{CustomerPortalApiTest,SupplierPortalApiTest}.php \
  tests/Feature/Accounting{Customer,Supplier}PortalTest.php

XDEBUG_MODE=off php artisan test --compact \
  tests/Feature/InvoicePosting tests/Feature/PaymentPosting \
  tests/Feature/NativePayablePostingTest.php tests/Feature/Approval/BillPaymentPostingApprovalTest.php

# Set the existing test DB environment to the verified disposable PostgreSQL cluster.
XDEBUG_MODE=off php artisan test --compact \
  tests/Feature/PortalRenderingTest.php tests/Feature/PortalSignInWorkflowTest.php tests/Feature/Portal
XDEBUG_MODE=off php artisan test --compact tests/Postgres

vendor/bin/pint --test
XDEBUG_MODE=off vendor/bin/phpstan analyse --memory-limit=1G --no-progress
composer check-platform-reqs --lock
composer validate --no-check-publish
git diff --check 700b71fa..306d3848

# Fresh serial SQLite test run using loopback-only outbound proxies.
XDEBUG_MODE=coverage php artisan test --compact --coverage --min=100 \
  --coverage-clover=/workspace/work/portal-final-clover.xml \
  --log-junit=/workspace/work/portal-final-junit.xml
php scripts/verify-host-coverage.php /workspace/work/portal-final-clover.xml
```

| Check | Result |
| --- | --- |
| Portal SQLite | Final candidate rerun 16 tests, 154 assertions in 21.93 s, exit 0. Earlier focused Xdebug run 16 tests, 154 assertions in 34.07 s, exit 0. |
| SQLite architecture, role history and modular portal/API | 42 tests, 849 assertions in 17.65 s, exit 0. |
| SQLite native posting and supplier-payment approval | 103 tests, 581 assertions in 38.69 s, exit 0. |
| Portal PostgreSQL | 16 tests, 154 assertions in 20.37 s, exit 0. |
| PostgreSQL acceptance and concurrency | 32 tests, 851 assertions in 142.58 s, exit 0. |
| Pint, PHPStan, Composer platform and validation, Git whitespace | All exit 0. |
| Exact-SHA GitHub Actions lookup | No push or pull-request runs for the review branch. The existing workflow event filters do not match this branch push. |

## Comparable serial host coverage

Both measurements use the PHP 8.5.13/Xdebug 3.5.3 host suite and Clover app-line scope. The baseline is the archived measurement named above. This branch adds a fresh candidate run.

| Revision | Tests | Assertions | Failures | Errors | Skips | Covered / executable | Coverage | Uncovered |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Baseline `bcd463b2` | 2,577 | 12,799 | 0 | 0 | 0 | 15,490 / 16,851 | 91.9233% | 1,361 |
| Candidate `306d3848` | 2,584 | 12,920 | 0 | 0 | 0 | 15,604 / 16,892 | 92.3751% | 1,288 |

The candidate has +114 covered and +41 executable lines, with 73 fewer uncovered lines. The serial run took 1,884.16 s in JUnit. Artisan reported 1,895.30 s and the shell measured 1,904 s for the runner. The runner exited 1 with `--min=100`. The separate Clover verifier exited 1. The independent 100% release gate failed.

| Representative area | Baseline covered / executable | Candidate covered / executable | Change in uncovered lines |
| --- | ---: | ---: | ---: |
| Customer panel | 17/41 | 58/58 | -24 |
| Vendor panel | 8/44 | 60/65 | -31 |
| Shared portal access controller and notification | 29/41 | 41/41 | -12 |
| Staff invoice table | 149/153 | 146/150 | +0 |
| Models | 1759/2027 | 1771/2032 | -7 |
| Staff Filament | 4861/5175 | 4857/5172 | +1 |
| Services | 4709/4883 | 4709/4883 | +0 |
| Controllers | 1566/1702 | 1568/1702 | -2 |

The only newly uncovered staff Filament line is the existing closing-journal badge color arm in `JournalEntryResource.php`. The journal resource itself is identical to the baseline. The five uncovered native vendor panel lines are the resource declarations denying edit/delete on bills and create/edit/delete on credits. The workflow exercises the owned read-only screens and unchanged snapshots. Other worthwhile existing no-provider targets include transaction validation and inventory state, which have 17 and 22 uncovered lines respectively in the full report.

## Verdict and remaining work

**Synthetic portal demo ready.** Walkthrough and accounting snapshot checks passed on disposable fixtures. **Production NO-GO.** The existing matrix's policy and evidence requirements still apply, including native AP corrections, allocation and tax treatment, bank overlap and review evidence, asset and close rules, FX/consolidation treatment and independent sign-off. See the [18-gate and 32-stage matrix](FINANCE-V1-RELEASE-CANDIDATE-20261208.md#unified-accounting-gates) and [decision sheet](FINANCE-V1-COVERAGE-DEBT-20261208.md#accountant-decision-sheet).
