# Finance Suite PKR consolidation acceptance

Checkpoint 10 exercises the modular Consolidation API and two legal entities and books owned by one workspace. A separate workspace holds its own book, posted journal and group. The verified parent is `3c3b5feeecb775739b7318c47e7bce404ff479b2`. The fixture and implementation are at `c41b32e4dcdffe189037b22b56837af858a155c0`.

## Reproduce the synthetic fixture

Use the repository's locked dependencies and PHP 8.5. Run the PostgreSQL command only after confirming the disposable loopback cluster and the database name. The dedicated PostgreSQL fixture runs a fresh migration and leaves its rows available for restore.

```bash
APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL= \
  XDEBUG_MODE=off php artisan test --compact tests/Feature/BookConsolidationAcceptanceTest.php \
  tests/Architecture tests/Feature/AccountingConsolidationTest.php \
  tests/Feature/Api/ConsolidationApiTest.php tests/Feature/Consolidation

APP_ENV=testing DB_CONNECTION=pgsql DB_DATABASE=finance_suite_test DB_URL= \
  DB_HOST=127.0.0.1 DB_PORT=55432 DB_USERNAME=finance_test XDEBUG_MODE=off \
  vendor/bin/pest --compact tests/Postgres/BookConsolidationAcceptancePostgresTest.php
```

1. Open June 2026 in the three modular books. Post capital of PKR 1,000.00 to A and PKR 500.00 to B. Post A's external sale for PKR 300.10 and B's external expense for PKR 80.05. Post PKR 99,999.00 in the separate workspace and leave a PKR 999.00 expense in B in draft.
2. Persist the intercompany service for PKR 125.03 with the existing counterparty and transaction actions. Post A's receivable and revenue and B's expense and payable through the General Ledger posting API. Link both journals to the transaction. Use the existing confirmation and reconciliation actions, record the selected transaction and the target entity, and verify confirmed PKR 125.03 and reconciliation difference PKR 0.00.
3. Use `POST /api/v1/accounting/consolidation` and `/{group}/entities` to create a reporting group with both entities as 100% members. Prepare with `/{group}/prepare` using `period`, `start_date`, `end_date`, the two `book_ids`, `transaction_id` and `reconciliation_id`. The test denies a foreign book, unconfirmed evidence, a reconciliation variance and publication before preparation. The rejected requests preserve the draft group, journals, journal lines and chart.
4. An authorized accountant reads the ready report through the same API and posts `/{group}/publish`. A viewer with a write-capable token cannot publish, and the separate workspace sees only its own group and cannot publish this report. The persisted version links the exact source journals and lines, intercompany transaction, confirmation, reconciliation, preparer and publisher. Preparing the same selection in either book order and publishing again retain the version, amount, evidence, original actor and timestamp. The source ledger and chart snapshots remain identical.
5. Record a local synthetic USD/PKR rate of 280.1250000000. The PKR books use PKR throughout, so the report consumes no rate. The modular `CreateRevaluation` action can calculate positions from supplied book and closing rates. It supplies neither authoritative consolidated rate selection nor the approved ledger treatment required by Gate 16. The publish endpoint rejects a translation override.

### Source-to-report reconciliation

Amounts are PKR. Trial-balance movements use debit-positive and credit-negative signs. The report's two posted source books contain six journals. The draft and the foreign book contribute zero.

| Account | Combined sources | Report-only elimination | Consolidated |
| --- | ---: | ---: | ---: |
| Cash | 1,720.05 | 0.00 | 1,720.05 |
| Intercompany receivable | 125.03 | -125.03 | 0.00 |
| Intercompany payable | -125.03 | 125.03 | 0.00 |
| Capital | -1,500.00 | 0.00 | -1,500.00 |
| Revenue | -425.13 | 125.03 | -300.10 |
| Expense | 205.08 | -125.03 | 80.05 |

- The four elimination lines invert their original posted line IDs and balance at PKR 250.06 per side. The consolidated trial balance balances at PKR 1,800.10 per side.
- The consolidated P&L shows PKR 300.10 in revenue, PKR 80.05 in expenses and PKR 220.05 net income. The modular P&L APIs agree with the source amounts.
- The source balance sheets sum to PKR 1,845.08 assets, PKR 125.03 liabilities and PKR 1,720.05 equity. After elimination the consolidated balance sheet shows PKR 1,720.05 assets, PKR 0.00 liabilities and PKR 1,720.05 equity. Variance is PKR 0.00.

The report groups the posted and reversed ledger history by common chart code with matching name, type and normal balance, and uses the existing statement classification. The intercompany path accepts one dated, confirmed and reconciled pair, with both original journals posted and the balance still open on dedicated accounts. It validates the exact amount, opposing posting sides, source entity and target entity, date, currency and source line links. Book preparation and publication lock the group row and persist a single frozen report and elimination. The version is a SHA-256 digest of the prepared report. The original publication actor and timestamp are added to that version on the first authorized publish.

## Verification

| Check | Result | Evidence |
| --- | --- | --- |
| Focused SQLite, existing consolidation and module architecture | PASS, exit 0 | 29 tests, 860 assertions, 10.48 s. The integrated test contributed 134 assertions. |
| Disposable PostgreSQL fixture | PASS, exit 0 | PostgreSQL 17.12 on loopback, 1 test and 139 assertions, 3.78 s. |
| PostgreSQL suite | PASS, exit 0 | `vendor/bin/pest --compact tests/Postgres` using the same disposable database environment, 31 tests and 752 assertions in 92.27 s. |
| Populated PostgreSQL restore | PASS, exit 0 | Restored a custom `pg_dump` to a second disposable local database using `pg_restore --exit-on-error`. Ordered row-JSON hashes and counts matched in 12 populated tables. A separate SQL reconciliation joined 2 owned books, 6 posted journals, 4 elimination lines, 6 trial rows, and the transaction, confirmation, reconciliation, persisted rate and distinct actor links. It independently reproduced every total above. |
| Static and runtime | PASS, exit 0 | `vendor/bin/pint --test`, `XDEBUG_MODE=off vendor/bin/phpstan analyse --no-progress --memory-limit=1G`, and `composer check-platform-reqs --lock`. PHP 8.5.13, Xdebug 3.5.3, Composer 2.11.3. |
| Browser playback | NOT RUN | This fixture uses the existing authenticated application API. |

Restore comparisons use `count(*)` and `md5(string_agg(row_to_json(t)::text, ',' ORDER BY id))` from the original and restored database for the legal entities, books, periods, chart accounts, journal entries, journal lines, intercompany counterparties, transactions, confirmations, reconciliations, rates and consolidation groups. For the published group `Synthetic group A and B`, expand `report.members[].journal_ids` and restrict the SQL to the owned books and posted history through the selected date. Join `report.intercompany.lines[]` back to journal lines and sum the inverted amounts by chart code. Compare the resulting trial rows to `report.trial_balance.accounts` and regroup to derive P&L and balance-sheet totals. Join the transaction, confirmation and reconciliation referenced by ID and check the publication actor and timestamp. The restore database and archive were removed after verification.

## 18-gate and 32-stage evidence update

These rows extend the [V1 mission](FINANCE-V1-MISSION-EVIDENCE-20261208.md) and [year-end evidence](FINANCE-YEAR-END-ACCEPTANCE-20261208.md). Unlisted rows retain their previous evidence. All results below cite `c41b32e4`.

| Gate or stage | Result and evidence | Remaining action |
| --- | --- | --- |
| Gates 1 and 3. Balanced postings and immutable history | PASS for the PKR fixture. Six source journals balance, the four elimination lines balance, and repeated preparation/publication preserve both source ledgers and the separate workspace. | Recheck any future elimination or posting type against its approved contract. |
| Gate 2. Tenant bounds | BLOCKED for the universal gate. The fixture proves separate workspace list and publish scope, rejects selection of a foreign book and requires the existing write role for publication. | Verify remaining independently supported boundaries before accepting the universal gate. |
| Gates 10 and 11. Trial balance and statements | PASS for the integrated two-book PKR fixture. Exact trial amounts, source API agreement, exclusion of draft and foreign entries, P&L and balance sheet survived restore. | Extend to other formally approved reporting cases and cash-flow classification when supported. |
| Gate 16. FX | BLOCKED. The synthetic historical rate persists and restores. PKR amounts are unchanged and translation override is denied. | Approve functional/reporting currency determination, rate type/date by account and transaction, translation and revaluation postings, FX difference attribution and rounding, and reconciliation rules. |
| Gate 17. Intercompany consolidation | PASS for this scoped PKR fixture. The authorized report is a frozen version with linked matched intercompany source, ledger, preparer and publisher evidence. Production gate remains BLOCKED. | Specify and prove approved ownership/mapping variants, multiple and settled pairs, version retention and independent accountant sign-off. |
| Stages 18–20. Trial balance, P&L and balance sheet | PASS for the integrated fixture, with the exact PKR totals above. | Extend to approved currencies and other source types. |
| Stage 21. Cash flow | NOT RUN in this consolidation fixture. | Use approved cash-flow classifications and reconcile supporting source data. |
| Stage 28. Evidence | PASS for the published fixture's exact links and independently restored rows. | Attach formal review evidence when the sign-off policy is approved. |
| Stages 29 and 32. Sign-off and complete audit trail | BLOCKED globally. A separate authorized accountant read and published the prepared version. Publication retained actor, timestamp and source references through restore. | Define separate review/sign-off requirements and durable evidence retention across the approved scope. |

**Consolidation demo** ready for replay through the authenticated API on the synthetic PKR fixture. **Production** blocked pending the release gate and the open accounting and governance decisions above.

## Serial host release verification

Run from the verified code candidate with PHP 8.5 and Xdebug. Use a private output directory for the new JUnit and Clover files.

```bash
export APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL=
XDEBUG_MODE=coverage php artisan test --compact --coverage --min=100 \
  --coverage-clover=/workspace/work/consolidation-clover.xml \
  --log-junit=/workspace/work/consolidation-junit.xml
php scripts/verify-host-coverage.php /workspace/work/consolidation-clover.xml
```

| Measurement | Tests and assertions | Failures / errors / skips | Covered / executable | Uncovered | Runner / verifier exit |
| --- | --- | --- | --- | ---: | --- |
| Historical year-end serial run | 2,547 tests, 2,546 passed, 12,123 assertions | 0 / 1 / 0 | 15,010 / 16,587 (90.4926%) | 1,577 | 2 / 1 |
| Fresh serial run on `c41b32e4dcdffe189037b22b56837af858a155c0` | 2,548 tests passed, 12,258 assertions | 0 / 0 / 0 | 15,164 / 16,752 (90.5205%) | 1,588 | 1 / 1 |

The fresh run completed in 29m 22s including the independent verifier. All test assertions passed. The runner exited 1 because coverage fell below the configured 100% minimum. The independent verifier also exited 1 and confirmed the exact Clover denominator. The candidate covered 154 more lines across 165 additional executable lines and left 11 more uncovered. The new preparation service covered 154/164 executable lines. Prioritize supported negative cases for missing or reversed journal links, mismatched account mappings and intercompany balances with other activity. JUnit and Clover remain in the private Cloud workspace. The commits after the measured code SHA contain documentation only.
