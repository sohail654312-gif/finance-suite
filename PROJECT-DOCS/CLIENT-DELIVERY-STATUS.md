# Finance Suite client-delivery work — 28 November 2026

The latest mission is Finance Suite only. Other Codeedge repositories remain unchanged.
The [machine-readable ledger](CLIENT-DELIVERY-STATUS.json) separates implementation,
verification and acceptance. It supplements the canonical 18 accounting gates and
32-stage lifecycle; it does not replace them or change the 100% host coverage gate.

Verified test baseline: `fdd092fd4bca7c31da68d8c98339913494e8569a`, 1,894 host tests /
8,249 assertions, zero failures/skips, eight dedicated PostgreSQL cases / 96 assertions
and exact isolated restoration across eight tables. Host coverage is
13,201/14,797 = 89.2140%; the 100% release gate correctly fails. The one-day artifact
has expired; completed logs remain available. Earlier 8003 raw reports and the
continuation package are preserved separately in the task's outputs directory.

Phase A is active: resolve twelve fresh Symfony advisories with a normal Linux
Composer-generated lock; repair reconciliation precision, locked HMRC detail
mutations, and persisted Copilot/automation membership and role boundaries.
Parallel writers own non-overlapping paths; only the primary writer commits/pushes.
Every source change requires focused and full exact-SHA evidence before VERIFIED.

The normal Linux dependency proposal passed in [run 45934915524](https://github.com/sohail654312-gif/finance-suite/actions/runs/45934915524).
Its artifact 15170731054 was hash-verified and applied unchanged: seven Symfony
packages, including the required http-foundation companion, now use 8.1.12.
Current local strict metadata validation and locked audit pass with zero advisories.
Application compatibility passed both focused and full Linux suites at fdd092fd. The vendor
documents the [HTTP client fix](https://symfony.com/cve-2026-133750) and
[Mailer TLS fix](https://symfony.com/cve-2026-133751) at that version boundary.

Reconciliation now uses decimal strings and exact comparisons, rejects matched
foreign action accounts and rolls direct reconciliation writes back atomically.
Its 26 new cases passed in the focused Linux run below. Copilot/automation API changes
recheck persisted selected-team membership and restrict record mutations to
persisted owners/admins/accountants while retaining read operations. Their actual
API regressions passed in that focused run. These boundary repairs do not turn the existing
Copilot request recorder into a conversational or authoritative AI Accountant.

At exact source `fdd092fd4bca7c31da68d8c98339913494e8569a`,
[run 45945529405](https://github.com/sohail654312-gif/finance-suite/actions/runs/45945529405)
passed 139 focused tests / 631 assertions, PHPStan, strict locked dependency audit,
frontend audit/build, image build and manifest rendering, and PostgreSQL concurrency
and isolated backup/restore. All 1,894 full tests passed; the unchanged 100% coverage
gate failed. These results precede the following patches and do not verify them.

The next candidate adds persisted-state PAYE/CT detail guards with 138 new cases,
including stale company, parent linkage, totals, payloads and database defaults.
Valid provider first-linkage remains supported. It also adds 22 journal regressions
and persistence guards for forged posted creation or eventless promotion. Direct SQL
posting, mutable HMRC parent history and missing statutory schema remain open.
Vendor-credit allocation now validates raw positive cents, locks credit/bill/vendor
rows, checks persisted accounting roles and derives balances from actual applications.
It preserves the persisted total and vendor during stale saves, prohibits foreign
header links, and displays application history read-only. Two PostgreSQL scenarios
will require observed contention and one successful allocation with the other
rejected for insufficient remaining balance. The restore proof expands to twelve
tables while preserving earlier ledger fixtures. These changes passed the focused
Linux run below; full and PostgreSQL evidence remain pending. Native AP/GL reconciliation, coordination with payment
paths, direct SQL and parent cascades remain separate open controls.

The 8f3bff01 candidate failed PHPStan before runtime execution because the new
vendor-credit tenant field and vendor relation needed precise model annotations.
These were corrected without suppression at `47746d125ffba3b3f2bb47405ffde373893b85f0`;
[run 46165159058](https://github.com/sohail654312-gif/finance-suite/actions/runs/46165159058)
passed 483 focused cases / 2,470 assertions, unchanged PHPStan, formatting and locked
audit. PostgreSQL passed ten cases / 127 assertions, including both allocation races;
twelve-table isolated restore comparisons, container and frontend checks also passed.
Its full run is superseded by the next candidate without inheriting a full-suite result.

The next increment adds 55 allocated-bill and vendor-history cases, plus two actual
vendor-resource flows. It bounds bill source edits by exact settled totals, preserves
source identity and history, maps API denials to validation errors and atomically rolls
back rejected recordPayment inserts. A vendor with allocation history cannot be deleted;
the resource supports inactivation instead. Syntax, formatting and workflow checks pass;
these later files still need Linux runtime verification. Independent legacy BillPayment writes and raw SQL remain
open; neither these repairs nor passing tests establish native AP/GL reconciliation.

Phase B/C remain open: complete native accounting and authoritative subledger,
inventory/report reconciliation, every canonical acceptance scenario and meaningful
coverage of all remaining host lines. Statutory calculations cannot be certified
through fabricated schema or simplified financial expectations.

AI Accountant, secure financial tools, multilingual conversation, automation,
onboarding, receipt extraction and voice are tracked independently. Existing Copilot
recording is not conversational AI. No model receives unrestricted SQL, commands,
provider credentials or authority to post financial records. No paid inference or
external financial action is authorized by this engineering mission.

Production is not deployed. Missing hosting credentials and independent reviews
remain external requirements after software gates; unresolved code is engineering
work rather than an external blocker. No release acceptance or completion percentage
is claimed.
