# Finance Suite V1: supplier payment correction preview

Starting GitHub commit: `a7e80b09a0aa0af93e427c62fb4515819a0a0c9a` on `review/reconciliation-evidence-20261215`.

## Delivered surface

In the native app panel, open a supplier bill and its **Payments** history, then **Preview correction** on a payment with a journal link. Enter a proposed effective date. The panel uses the existing correction preview service under the existing selected-team accounting writer boundary, also rechecked when the preview renders. It shows observed payment and outstanding amounts, transaction currency as recorded or **Not recorded**, recorder evidence, linked journal status, and existing blocking reasons. A date is explicit and unsaved. The modal has no submit, approval or post action. There is no new public API, ability, role, accounting rule, or migration.

Native payments lack a recorded transaction currency under the current source semantics. The UI does not substitute workspace settings or book-currency display labels as evidence of the transaction currency. It does not show a computed correction as if eligible for posting. Passing the existing date cutoff is not proof of an open posting period.

## Numerical illustration only — not a product posting

A fictional PKR 100,000.00 bill with one separately verified PKR 30,000.00 posted payment has PKR 70,000.00 outstanding. If a full correction of that payment were independently authorized under an agreed policy, its exact opposite would debit cash PKR 30,000.00 and credit accounts payable PKR 30,000.00, with the hypothetical outstanding returning to PKR 100,000.00. This is an arithmetic illustration, not a proposed entry for an actual native payment. No such correction was written by the application or the preview test.

The screen test uses a fictional 60.02 bill, an actual test-fixture posting of 30.01, and 30.01 remaining. Selecting a preview date changes no source amount, bill, settlement, journal, audit, or approval record. The existing no-write service tests and new Livewire tests verify the accounting tables they exercise. The bank cutoff test continues to prove the posted GL arithmetic separately.

## Verification

- SQLite: supplier correction suite, **13 passed / 126 assertions**.
- PostgreSQL 17.12 (new disposable loopback database): supplier correction and bank-ledger suites, **16 passed / 186 assertions**.
- The UI tests mount the actual native Payments relation-manager action and assert the date-specific modal output. An independent desktop browser session is not claimed.
- Pint passed the changed PHP files; no production or deployment action was taken.

## Release decisions still open

Confirm the source of immutable transaction-currency and original-recorder evidence, authorized full-payment correction scope, date/open-period policy, and independent reviewer and retention rules. Bank duplicate-reference and sign-off/reopening authority remain separate decisions. Do not sign off production correction or promote the last release matrix solely on this preview.

| Decision for the owner/accountant | Conservative option to review (not approved) | Implementation that stays disabled |
| --- | --- | --- |
| Correction scope | One complete payment row on one bill; take multi-payment, vendor-credit and partial-row corrections out of initial scope. | Settlement offsets and changes to a bill balance. |
| Evidence | Require a linked posted bill and payment journal plus an independently verifiable original actor and transaction currency. Leave legacy unknowns unresolved. | Currency inference and historical recorder backfill. |
| Effective date | A separately supplied date in a verified open accounting period; reopening is its own decision. | Posting-date defaults or period reopening. |
| Approval and retention | Name the reviewer role and retention period explicitly; require independent review of the exact proposed adjustment and retain superseded decisions. | Posting, bank final sign-off, and release approval. |

Separate baseline observation: `php artisan route:list --except-vendor` could not reflect the existing Xero webhook route because its configured controller class was not present in this checkout. This patch does not modify that route or its runtime. No webhook request was sent. Treat Xero as outside this preview verification and check its controller wiring before declaring the whole staging route inventory healthy.

## Full host suite and release coverage

On this implementation, the complete PCOV-instrumented host suite passed **2,615 tests and 14,269 assertions**, with no failures, errors, or skips (approximately 292 seconds). The independent coverage verifier calculated **15,838 / 17,041 executable host lines = 92.9406%**; **1,203 lines remain uncovered** and the unchanged 100% release gate correctly failed. These are ChatGPT cloud-workspace tests, not an exact-SHA GitHub Actions run.
