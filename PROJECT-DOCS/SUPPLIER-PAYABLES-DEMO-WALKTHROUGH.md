# Synthetic PKR supplier-payables demo

Use a disposable Codex Cloud checkout. The demo uses a single bill and a recorded cash payment, with no payment initiation, bank connections, or provider calls. The fixture sets the sandbox chart and reporting currency to PKR. Unposted bill amounts use the workspace's configured currency. Posted bills and payments use consistent currency evidence from the linked journal's accounts. Incomplete or conflicting evidence displays as currency unknown. Native Bill and BillPayment records have no stored transaction currency. Production PKR onboarding is outside this fixture.

## Start and reset

Use PHP 8.5, Composer with locked development dependencies, and SQLite. For the browser, prepare the application's normal Vite build and publish the Filament assets from the installed packages in the disposable checkout.

```bash
composer check-platform-reqs --lock
npm ci
npm run build
APP_ENV=testing php artisan filament:assets
scripts/supplier-payables-demo.sh
```

Before opening the preview, use `scripts/supplier-payables-demo.sh --check` to verify the disposable database and three fictional logins without opening a listener or printing a password. The launcher uses an empty environment directory instead of the checkout's dotenv files, enforces demo mode, uses in-memory mail, and listens only on loopback. The HTTP process also turns off common PHP outbound paths. These are local protections, not a substitute for separate hosted-network and access controls.


The Vite build packages the pinned fonts locally. Leave generated assets out of commits.

Open `http://127.0.0.1:8177/app` in a browser on the Cloud computer. The script prints a fresh synthetic password for this run. Use separate browser profiles or private contexts for the three identities. Stop the server with Ctrl+C and restart the script to reset. Each start migrates and seeds a new temporary SQLite database, creates a fresh key and sessions, and removes its temporary files on orderly exit.

| Identity | Workspace | Purpose |
| --- | --- | --- |
| `ap-preparer@example.test` | A | Owns the workspace, records and posts the payment, and holds the review role so the self-approval check is meaningful |
| `ap-reviewer@example.test` | A | Separate accountant with the fixture's manager review role |
| `ap-foreign@example.test` | B | Owns the separate workspace and has no access to A |

A starts with the synthetic supplier **Demo Office Services** and a PKR 100,000 cash and owner equity opening journal. Both workspaces start with no bills and no recorded payments. The fixture requires an empty migrated testing database.

## Walkthrough

1. As the preparer, sign in to **Dashboard** and verify that **Social links** renders. Open **Bills** and create a bill. Select **Demo Office Services**, set bill date to **2026-12-01** and due date to **2027-01-01**. Add one **Operating Expenses (5100)** line with description **Synthetic office services**, quantity **1**, and unit price **100000.00**. Create it as a draft. In **Bills**, choose **Submit for approval**, then **Post to ledger**. The payment review rule applies to BillPayment. This fixture has no bill approval rule, so the bill submission moves it to an approved, postable state.
2. On the posted bill choose **Record payment for review**. Enter **2026-12-02**, **30000.00**, **Cash**, and reference **DEMO-PKR-30000**. The payment is pending. Keep the posted bill reference for the review evidence. The action records an already-made payment in the synthetic books.
3. Still as the preparer, open the bill's **Payments** section below the edit form and try **Post approved payment**. Confirm the denial and that the payment remains unposted. Open **Pending Approvals** and confirm the payment is absent for the preparer. As the workspace B user, confirm its Bills and Pending Approvals do not show A's records. Open the copied A edit URL and confirm access is denied.
4. Sign in as the workspace A reviewer and check the amount, date, and reference in the bill's **Payments** section. In **Pending Approvals**, select the matching **BillPayment #** row and choose **Approve**. The approval persists the independent reviewer and reviewed source evidence. Return to the bill and confirm the payment is approved and still unposted.
5. As the preparer, open the bill's **Payments** section below the edit form and choose **Post approved payment**. Confirm that the payment is posted and the action is no longer available. The regression test calls the posting service again and checks that it returns the same journal and leaves the books unchanged.
6. In **Journal Entries**, find the payment journal by its `bill-payment:<payment id>` reference. Attempt **Reverse** and confirm the controlled accounts payable correction error. Verify the posted original and payment linkage remain intact. The regression test compares persisted accounting and audit state before and after the denial.
7. Verify the scoped control report using `GET /api/v1/general-ledger/controls?as_of=2026-12-02` with the sandbox workspace A identity and the existing `general-ledger:read` ability. The integration test also checks `GeneralLedgerService::getTrialBalance` for the same date and verifies that workspace B sees zero AP through the reporting API.

| After action | Bill recorded outstanding | AP ledger | Posted-source AP | Variance | Unposted payments |
| --- | ---: | ---: | ---: | ---: | ---: |
| Bill posted | PKR 100,000.00 | PKR 100,000.00 | PKR 100,000.00 | PKR 0.00 | 0 |
| Payment recorded for review | PKR 70,000.00 | PKR 100,000.00 | PKR 100,000.00 | PKR 0.00 | 1 |
| Independent approval | PKR 70,000.00 | PKR 100,000.00 | PKR 100,000.00 | PKR 0.00 | 1 |
| Payment posted | PKR 70,000.00 | PKR 70,000.00 | PKR 70,000.00 | PKR 0.00 | 0 |

The linked bill journal debits Operating Expenses and credits AP by PKR 100,000.00. The linked payment journal debits AP and credits Cash by PKR 30,000.00. The final trial balance has PKR 170,000.00 on each side, and Cash is PKR 70,000.00. The persisted payment and approval request identify the preparer. The decided step and payment approval identify the independent reviewer.

## Repeatable verification

```bash
APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL= \
  vendor/bin/pest --compact tests/Feature/SupplierPayablesDemoTest.php
```

The test uses the real `CreateBill`, `ListBills`, `PendingApprovals`, `PaymentsRelationManager`, and `ListJournalEntries` Livewire components. It uses the posting service and report endpoints for checks requiring server-side evidence. Each test resets through Laravel's disposable database setup.

| Checkpoint evidence | Result |
| --- | --- |
| SQLite Livewire and scoped report API demo | PASS, 1 test and 120 assertions |
| Focused SQLite accounting regression | PASS, 92 tests and 699 assertions |
| PostgreSQL demo and existing acceptance and concurrency suite | PASS, 27 tests and 534 assertions |
| Cloud Chromium playback | PASS for Dashboard, Bills, early-post denial, workspace isolation, independent approval, payment posting, scoped PKR reports, and reversal denial |
| Bills currency presentation | PASS for PKR, EUR, missing currency and conflicting evidence, with exact cents |
| Production release and native AP reversal | NOT RUN |

Cloud Chromium signed in through Dashboard, followed Bills, and verified the scoped report results using a disposable read-only sandbox token. The integration test verifies immutable records and idempotent retries. Browser assets used local fallback fonts and republished Filament files.

### Bank statement panel follow-up

The browser's application panel has no Filament route tenant. Bank Statements
uses the user's persisted, active workspace selection in that panel. A routed
tenant must agree with that selection. In the loopback browser, Livewire's
testing upload disk and PHP's multipart scratch directory are both confined
to the disposable launcher directory. The browser uses the same 5 MiB file
limit as the bank import form. Read-only members can review the list
but cannot create, edit, delete, import, or run reconciliation. The posted
ledger preview remains read-only and does not sign off the bank statement.

For a synthetic check, create a statement for Cash (1000) ending December 31,
with 100,000.00 credits, 30,000.00 debits and 70,000.00 closing. Import only the
fictional opening amount on December 1 and the fictional payment on December 2,
then choose Review posted ledger. Expect two candidate matches and zero
unexplained variance. Do not click Reconcile as part of this read-only check.
