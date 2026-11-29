# Finance Suite client-delivery verification

Scope remains Finance Suite only. The [machine-readable requirement ledger](CLIENT-DELIVERY-STATUS.json)
separates implementation, verification and acceptance. Other Codeedge repositories
remain unchanged. The canonical [18 accounting gates](FINANCE-SUITE-V1-ACCEPTANCE.md)
and [32-stage lifecycle](FINANCIAL-LIFECYCLE-EVIDENCE.md) remain the acceptance basis.

Verified source: `cb3f54e3351411bc1bc4265620a190a9743aa644`.
[Run 46275505741](https://github.com/sohail654312-gif/finance-suite/actions/runs/46275505741)
passed **2,234 host tests / 9,948 assertions**, with zero failures, errors or skips.
Focused regressions passed **607 tests / 2,989 assertions**. PostgreSQL passed
**twelve cases / 164 assertions**, including real competing allocation requests,
and thirteen isolated restored tables matched. PHPStan, full/targeted formatting,
strict audits, module validation, foundation checks, frontend/container builds
and deployment-manifest rendering passed. Nothing was deployed or published.

The unchanged coverage gate correctly **FAILS**: **13,618 / 15,182 = 89.6983%**;
**1,564 executable lines remain uncovered**, and 100% is required. Artifact
15316621955 was downloaded and verified against archive SHA-256
`726c910640e272760e8cc9943f75e7f0552faa968e95b2fee569ae5327dd1deb`.
Raw JUnit/Clover reports and the parsed gap summary are preserved in task outputs.
Earlier results remain historical; no result is transferred to changed source.

Bounded verified fixes include compatible Symfony 8.1.12 security updates from a
normal Linux Composer proposal, decimal reconciliation, persisted Copilot/automation
authority, eventless journal persistence guards, locked PAYE/CT child snapshots,
vendor-credit allocation and allocated bill/vendor history protection. Valid
posting, reversal, filing linkage, ordinary notes and unallocated deletion controls
remain covered. Vendor inactivation is available when history prevents deletion.

The initial allocated-bill candidate exposed a test-snapshot error and missing UI
visibility wiring. The strict raw-row comparison now begins with a persisted
snapshot, and both delete actions use the resource guard. The final 3193b787 run
passed those actual API, model and Livewire regressions; no assertion or gate was removed.

The next increment addresses independent legacy BillPayment writes: raw positive
cents, transaction-held source/authority checks, exact cash-plus-credit caps,
derived summaries and exact amount due. Two further PostgreSQL scenarios exercise
cash/cash and cash/credit contention, and the restore proof will include
bill_payments. This bounded payment work is VERIFIED at the source above, including two observed
PostgreSQL races and thirteen-table restoration; native AP/GL acceptance remains open.

The cash-settlement candidate at `cb3f54e3351411bc1bc4265620a190a9743aa644`
passed 607 focused tests / 2,989 assertions, unchanged PHPStan/audits/formatting,
frontend/container checks and twelve PostgreSQL cases / 164 assertions. Thirteen
isolated restored tables matched. Its complete host suite passed; no later
customer-credit changes inherit those results.

The further customer-credit increment is IMPLEMENTED_UNVERIFIED. It protects
allocated source fields and customer deletion, makes item/application callbacks
atomic, supports a zero-valued draft before its first real line and guards actual
single/bulk app actions. App customer/credit queries use persisted selected-team
membership and accounting write roles because the app panel has no configured
tenant route. Form references and mid-request revocation are rechecked. Customer
records have no inactive/archive field; no credit-hold setting is repurposed.
The installed framework's [bulk processing](https://raw.githubusercontent.com/filamentphp/actions/d52683c6624d7adbae5979dc5474632b3299f47f/src/DeleteBulkAction.php)
and [action authorization](https://raw.githubusercontent.com/filamentphp/actions/d52683c6624d7adbae5979dc5474632b3299f47f/src/Concerns/CanBeAuthorized.php)
contracts informed explicit per-record guards. New model/UI/race tests still need
their own Linux execution. Tax formulas and native AR/GL acceptance remain open.

Remaining engineering includes direct SQL posting/history boundaries, full native
AR/AP and parallel-ledger reconciliation, inventory, tax/FX, reports, complete
period/year-end evidence and meaningful coverage of every remaining host line.
Statutory PAYE/CT calculations remain unavailable where persisted schema is missing;
test-only columns or simplified tax expectations do not certify them. Model payment
records are not live provider acknowledgements or proof of GL posting/audit completeness.

The AI Accountant, authorized financial tools, English/Urdu/Roman Urdu conversation,
controlled drafts/automation, onboarding, extraction and voice remain separate work.
The existing Copilot request recorder is not conversational inference or authoritative
tool execution. No model receives unrestricted SQL, commands or provider credentials.

Production is not deployed. Authorized infrastructure and independent operational
and release review remain external requirements after the engineering gates.
No paid resources, protected merge, release tag or production action was used.
Commercial delivery is not accepted, and no overall completion percentage is claimed.
