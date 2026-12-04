# Finance Suite client-delivery verification

## Verified generated journal review (2026-12-04)

Invoices, bills, customer receipts and supplier payments can submit their generated journal for independent review. Drafts retain source and preparer evidence. Review exposes the persisted debit and credit lines. A changed posting plan requires a new review. The source workflow posts and links the approved draft atomically.

Source a8a7452c run 47281963444: 2502 tests / 11307 assertions, zero failures/errors/skips; 25 PostgreSQL cases / 399 assertions; 24 exact restored tables; static analysis, formatting, audits and builds pass. Mandatory coverage 14760/16378 (90.1209%), 1618 uncovered. Digest-verified artifact 15818820544.

Generic review for reversals and other generated entries remains open. Historical recorder evidence, database enforcement, taxed/credited postings and complete 18-gate and 32-stage acceptance remain open.


## Verified supplier-payment review — 4 December 2026

Exact 1b8afbee run 47162866963: 2500 host tests / 11261 assertions, zero failures/errors/skips; focused stages 122 cases / 584 assertions and 863 cases / 4147 assertions (41 overlapping cases; 944 unique cases / 4529 assertions); 25 PostgreSQL cases / 397 assertions; 24 exact restored tables. PHPStan, full/targeted Pint, audits, builds and manifest checks pass. Coverage 14626/16230 (90.1170671596%); required 100%. Digest-verified artifact 15757487325. No whole-project acceptance.

The existing bill screens now record an already-made supplier payment for posting review. The authenticated recorder is immutable; the team is derived from the persisted bill. Approval binds the exact amount, date, method, reference, bank selection, posted bill and policy. Submitter/recorder self-review is rejected; current membership, accounting role and reviewer role are rechecked. Source or policy changes invalidate approval, and posting also checks its readable approval summary. Reviewed payment records cannot be deleted through model entry points, and posted approval metadata is immutable.

Owners/admins can configure supplier-payment policies through the existing resource, using exact cent thresholds and team-scoped reviewer roles. Policies with review history support deactivation and retain that history during normal, quiet and bulk deletion attempts. Actual policy, bill, pending-approval and payment-history actions are tested. PostgreSQL observes duplicate approval, approval/edit and duplicate posting contention; the backup fixture retains approved supplier cash and review records. Tests assert that no provider payment request is sent. Historical records with unknown makers remain blocked by an applicable payment policy; no maker is invented during migration. A generic JournalEntry policy still blocks automatically generated cash journals until its separate review workflow exists. This is bounded posting control, not complete AP, audit, provider or 32-stage acceptance.

Current raw evidence: finance-suite-1b8-*. ZIP SHA-256: 4848b8e1d1ce77cb99798f74cbf7064404a43078b12422b433014d28b3d296e9. Previous increments below are historical baselines. No merge, release, paid resource or production mutation occurred.


## Verified reporting and authoring increment — 3 December 2026

Exact 73574665 run 47064668204: 2460 host tests / 11066 assertions, zero failures/errors/skips; 904 focused cases / 4335 assertions; 22 PostgreSQL cases / 351 assertions and 24 exact restored tables. PHPStan, full/targeted Pint, audits and builds pass. Artifact 15700898884 ZIP digest verified. Mandatory coverage is 14492/16088 (90.0795624068%); required 100%. Whole-project acceptance remains incomplete.

Actual cash flow now reports exact posted receipts/payments and distinguishes operating, investing and financing activity. Transfers/noncash entries are excluded; unclassified historical cash remains visibly incomplete. Native fixture operating cash is 60.10, financing is 1,000.00 and ending cash is 1,060.10. Consistent reports hold shared team/account locks; three PostgreSQL cases observe a real writer waiting. Native account and journal screens enforce current team/role permissions, exact cents and atomic journal creation. Group reports require independent current access to every member; configuration requires accounting authority. These controls remain separate from full accounting acceptance.

Laravel is patched from 13.40.0 to 13.43.0 for CVE-2026-142611 / GHSA-cq3g-fj94-c8p3. The audited Linux resolver changed no other package and preserved root constraints. Current raw reports are finance-suite-735-*; ZIP SHA-256 d62e2c90f5a9c565fc8a54ca9835666f8677a2e0c2e32cdd276f122a2f41fad2. No merge, release or production deployment occurred.


Updated 2026-12-03 (Asia/Karachi). Scope is Finance Suite only. The
[machine-readable ledger](CLIENT-DELIVERY-STATUS.json) separates bounded engineering
verification from commercial acceptance. **Delivery remains incomplete and release
is blocked.** The canonical [18 accounting gates](FINANCE-SUITE-V1-ACCEPTANCE.md) and
[32-stage lifecycle](FINANCIAL-LIFECYCLE-EVIDENCE.md) remain mandatory.

## Previous native implementation (2 December baseline)

Source `f16424844b3bd7f6d41eb3bde73ec25d54747f9f`,
[run 46859381722](https://github.com/sohail654312-gif/finance-suite/actions/runs/46859381722),
passes **2,399 full host tests / 10,720 assertions**, zero failures/errors/skips,
**812 focused cases / 3,915 assertions**, **19 PostgreSQL cases / 312 assertions**,
and **24 exact restored tables**. Static analysis, targeted formatting, fresh audits,
frontend and container checks pass. The unchanged 100% coverage gate FAILS at
**14,293 / 15,912 executable lines = 89.8252890900%**, leaving **1,619 uncovered lines**.
The absolute uncovered gap grew by 30 while this functional scope was added. Artifact
**15594804597** was verified against ZIP SHA-256
`7119977f0b20ff544cb2fda9c24c81c1df5aa20610c6b9f8b6d796216b5d8edc`.
Current raw reports and logs are preserved as `finance-suite-f164-*` in task outputs.

Actual bill creation, approval submission, ledger posting and recording an already-paid
supplier payment now execute through the existing bill screens. The journal links and
posting services retain the host invoice/receipt ledger. Dated reporting derives actual
posted journal lines instead of today's balance cache; P&L and balance-sheet totals use
exact decimals, including one-cent amounts and cost-of-goods separation. Trial-balance
and balance API monetary fields now return decimal strings; consumers should preserve
them for arithmetic and format only at presentation. Historical currency display uses
persisted rates on or before the report date and fails when required evidence is absent.

The native fixture reconciles AR **140.15**, AP **20.15** and cash **1,060.10**. Trial
balance is **1,260.40 per side**, net income **180.10**, and assets and liabilities/equity
are each **1,200.25**. PostgreSQL proves duplicate bill/payment retries and competing
partial payments under observed locks. Backup now retains native posted bills, items
and supplier cash records. This is bounded implementation evidence, not complete
accounting acceptance or proof of an external money transfer.

## Previous full verification baseline

Source `2aaca6b212f1f98aa2a2f87cfa5fb9c0b3ac6628`,
[run 46820863201](https://github.com/sohail654312-gif/finance-suite/actions/runs/46820863201):

- **2,366 full host tests / 10,501 assertions**, zero failures, errors or skips.
- **762 focused cases / 3,619 assertions**.
- **16 PostgreSQL cases / 266 assertions**, including observed customer-credit and native approval lock races.
- **23 tables** agree exactly after isolated backup and restore, including approval and authority records.
- PHPStan, targeted and repository-wide Pint, fresh dependency audits, module/foundation checks, frontend/container builds and deployment-manifest rendering pass.

That previous baseline correctly FAILED the mandatory coverage gate:
**14,011 / 15,600 executable host lines = 89.8141025641%; required 100%**.
**1,589 lines remain uncovered.** Relative to cb3, covered lines increased by 393,
executable lines by 418 and uncovered lines by 25. A higher percentage does not
mean the absolute coverage backlog has been eliminated.

Artifact **15577721096** was downloaded and verified against ZIP SHA-256
`d634260b310d0abab28cff34159efd5c58110639a2ab1014789f3cb3bd4ec77e`.
Source-specific raw JUnit/Clover reports, parsed coverage gaps and PostgreSQL
counts are preserved as `finance-suite-2aaca-*` in task outputs. Older raw reports
remain historical; they are not substituted for this source.

## Customer-credit controls

Allocated credit memo source fields, applications and item updates are guarded
atomically. Actual forms and single/bulk actions preserve applied history; a zero
valued draft can receive its first real line. Customer forms validate required
and unique contact fields before persistence. Selected-team membership and write
roles are rechecked from persisted records; revoked membership conceals the record
with 404, while role downgrade remains 403. Reference fields reject foreign sources.

Customer-credit races exercise application/application and application/item changes
under observed parent-lock contention. Customer records have no archive/inactive
field; credit hold was not repurposed. Other posted-customer history, native AR/GL,
statutory tax precision and raw SQL are separate unfinished requirements.

## Source-bound native approval

Approval records bind an authenticated submitter to exact persisted source and
policy snapshots. Quiet persistence cannot rewrite submitted evidence. Decisions
recheck current scoped reviewer roles and membership, enforce maker/checker
separation, reject changed candidates and serialize terminal outcomes. Invoice and
manual-journal posting check evidence; actual table actions submit them for review.
Queued recipients use persisted membership and role scope without ambient team state.

PostgreSQL approve/approve and approve/reject races each observed two waiting
workers and exactly one successful terminal decision. Historical requests receive
no fabricated snapshots and require resubmission when a matching policy is enforced.
Canonical approval gate 7 remains PARTIAL: payment-specific and AP settlement
approval, direct SQL, complete audit acceptance and a generated-journal review
workflow remain open. A generic journal policy blocks an automatically generated
invoice journal until it has its own review; invoice approval does not substitute.

## Dependency remediation

The fresh 2026-12-02 audit initially reported **23 advisories in seven Filament
packages**. Normal Linux Composer proposal
[46815582260](https://github.com/sohail654312-gif/finance-suite/actions/runs/46815582260)
resolved Filament 5.12.1, Livewire 4.4.9, required Composer class-map/PCRE libraries
and Tiptap 2.2.1. Laravel Prompts only gained publication metadata. No package was
removed; root constraints and content hash are unchanged. The generated lock was
applied without manual edits. Fresh local and Linux audits report **zero advisories
and zero abandoned packages**; full compatibility checks above pass.

Proposal ZIP SHA-256:
`001caf4990374fab8ed5d7dd171ba363661b9b9f976601d1606dbedda8854fc0`.
Applied lock SHA-256:
`6739efef678e440858e8e74ad54ba2a11ba0a012a22516584373e886f0836afe`.
Both hashes were verified before applying the lock. No advisory, platform or
coverage check was bypassed. The public Git transport resolved an API-authentication
failure without introducing credentials or changing the root manifest.

Primary references: [Filament advisory](https://github.com/filamentphp/filament/security/advisories/GHSA-qvqf-qc49-v7f8),
[Filament 5.12.1](https://github.com/filamentphp/filament/releases/tag/v5.12.1),
[Livewire 4.4.9](https://github.com/livewire/livewire/releases/tag/v4.4.9),
[Composer Git transport](https://getcomposer.org/doc/06-config.md#use-github-api).

## Remaining acceptance work

Meaningful 100% host coverage, all canonical accounting gates and the complete
integrated lifecycle remain open. Engineering includes complete taxed/credited AR/AP and parallel
ledgers, direct SQL posting/history, complete approval/payment controls, inventory,
tax/FX, reports, period/year-end evidence and provider acknowledgements. Missing
statutory schema is not replaced with test-only columns or simplified tax assertions.
Model cash records do not certify bank settlement or complete GL/audit history.

The AI Accountant, authorized financial tools, English/Urdu/Roman Urdu conversation,
controlled drafts and automation, onboarding, extraction and voice remain separate
work. The Copilot request recorder is not conversational inference or an authoritative
financial executor.

Production is not deployed. Authorized infrastructure and independent operations
and release review remain external requirements after engineering gates pass.
No paid resources, protected merge, release or production action was performed.
No overall completion percentage or commercial acceptance is claimed.
