# Finance Suite Codex Cloud handoff

Updated 4 December 2026.

Open [sohail654312-gif/finance-suite](https://github.com/sohail654312-gif/finance-suite) in Codex Cloud and select `finance-suite/release-remediation-20261126`. This branch is the head of [draft PR #30](https://github.com/sohail654312-gif/finance-suite/pull/30). Its target is `finance-suite/coverage-security-85-90-20261106`. The latest verified application revision is `a8a7452c11124b40aae32c41383af0f18503d91d`. Later commits on the handoff branch carry evidence and documentation.

## Start here

1. Read the [delivery ledger](CLIENT-DELIVERY-STATUS.json) for current evidence and remaining work. Use the [18 accounting gates](FINANCE-SUITE-V1-ACCEPTANCE.md) and [32-stage lifecycle](FINANCIAL-LIFECYCLE-EVIDENCE.md) to decide what to complete next.
2. Check the Cloud checkout's current branch, revision, and working tree. Read the repository's `AGENTS.md`. Use the PHP 8.5 and dependency setup in [the verification workflow](../.github/workflows/release-remediation.yml), including Horizon's required extensions. Use disposable test databases and the repository's test configuration.
3. Compare [the separate bank reconciliation branch](https://github.com/sohail654312-gif/finance-suite/tree/finance-suite/golden-glass-bank-reconciliation) before doing more bank import work. Its commit [50cd5051](https://github.com/sohail654312-gif/finance-suite/commit/50cd50515354116e8591025de173469ff35505aa) adds CSV import deduplication and synthetic reconciliation checks. Review and verify it against the current candidate before integrating it.

Scope is the existing Finance Suite. Release requires 100% host coverage, the complete accounting gates, and end-to-end lifecycle acceptance. Keep PR #30 in draft while the gates remain open. Use existing authorized infrastructure and synthetic test fixtures. Production and live financial-provider work require their established approvals.

## Verified application baseline

[Run 47281963444](https://github.com/sohail654312-gif/finance-suite/actions/runs/47281963444) passed **2,502 host tests with 11,307 assertions**, with zero failures, errors, or skips. PostgreSQL passed 25 cases with 399 assertions and matched exact rows across 24 restored tables. Static analysis, formatting, dependency audits, and both builds passed.

Host coverage measured **14,760 / 16,378 executable lines = 90.1209%**. The **1,618 uncovered lines** keep the release gate open. This is a test coverage measurement. Accounting and operational acceptance remain open.

- [Saved raw JUnit and Clover reports](cloud-evidence/a8a7452/reports.zip) preserve the exact GitHub Actions artifact **15818820544** after its download expires.
- [Coverage totals and uncovered lines](cloud-evidence/a8a7452/verification-summary.json) help select missing behavior to test.
- [PostgreSQL restore evidence](cloud-evidence/a8a7452/postgres-evidence.json) records the test groups, restored tables, and source run.
- [Laravel lock provenance](cloud-evidence/a8a7452/laravel-lock-provenance.json) and [Composer audit](cloud-evidence/a8a7452/composer-audit.json) record Laravel 13.45.0 and the clean audit at this checkpoint. Audit the locked dependencies again on the next candidate.
- [SHA-256 checksums](cloud-evidence/a8a7452/SHA256SUMS.txt) cover the saved evidence in this directory.

## Archived laptop work

- [Historical V1 snapshot](https://github.com/sohail654312-gif/finance-suite/tree/finance-suite/laptop-v1-snapshot-20261204) at `84b82875a67227eadb8142265f9853b07b5f216f` preserves 27 edited files and three previously untracked tests from the older checkout. Its `PROJECT-DOCS/archive/HMRC-history-unverified.patch` preserves an isolated HMRC history draft whose patch context differs from the current candidate. Treat the snapshot and patch as unverified research.
- [Retained earnings date repair](https://github.com/sohail654312-gif/finance-suite/tree/finance-suite/laptop-retained-earnings-20261204) at `9070dbcdf4c10cb359c7698594bc4f1dd6250440` preserves the earlier laptop-only branch and its commits.

Use the remediation branch for implementation. Compare these archives against it before adapting any code. Local runtimes, dependency caches, credentials, and machine configuration stay with the laptop.
