# Finance Suite client-delivery verification

Updated 2026-12-02 (Asia/Karachi). Scope is Finance Suite only. The
[machine-readable ledger](CLIENT-DELIVERY-STATUS.json) separates bounded engineering
verification from commercial acceptance. **Delivery remains incomplete and release
is blocked.** The canonical [18 accounting gates](FINANCE-SUITE-V1-ACCEPTANCE.md) and
[32-stage lifecycle](FINANCIAL-LIFECYCLE-EVIDENCE.md) remain mandatory.

## Verified engineering candidate

Source `2aaca6b212f1f98aa2a2f87cfa5fb9c0b3ac6628`,
[run 46820863201](https://github.com/sohail654312-gif/finance-suite/actions/runs/46820863201):

- **2,366 full host tests / 10,501 assertions**, zero failures, errors or skips.
- **762 focused cases / 3,619 assertions**.
- **16 PostgreSQL cases / 266 assertions**, including observed customer-credit and native approval lock races.
- **23 tables** agree exactly after isolated backup and restore, including approval and authority records.
- PHPStan, targeted and repository-wide Pint, fresh dependency audits, module/foundation checks, frontend/container builds and deployment-manifest rendering pass.

The overall workflow correctly FAILS the mandatory coverage gate:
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
integrated lifecycle remain open. Engineering includes native AR/AP and parallel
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
