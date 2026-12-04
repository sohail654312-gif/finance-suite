# Finance Suite — Project Overview

14 October CI/security phase: starting ba77d7f passed 1,487 tests with one architecture failure and 74.7023% host coverage. Explicit dependency and financial ownership/approval/reconciliation/job corrections are prepared with regression suites. Local syntax/Pint/Composer checks pass; current cloud verification and coverage measurement are BLOCKED because GitHub refuses runners for account billing/spending-limit reasons. The 100% gate remains unmet; no production, merge or deployment acceptance is claimed. Exact evidence is in REVIEW-REPAIR-BASELINE.md.

## Vision
Build a professional Accounting, Tax and Audit platform using an existing open-source accounting foundation rather than starting from zero.

## Main Goals
- International-standard accounting foundation
- IFRS-oriented reporting and compliance controls
- Country-specific tax modules
- ISA-oriented audit workflow
- Strong audit trail and approvals
- Multi-company / multi-client support
- AI Accountant and AI Audit Assistant later

## Development Principle
Accounting accuracy comes first.
Tax and Audit must sit on top of a reliable accounting ledger.

## Project Separation
This project is completely separate from Codeedge.

DO NOT modify:
sohail654312-gif/codeedge

Finance Suite will have its own repository.

## Current State (7 October 2026)

Live source: Laravel 13, PHP 8.5, Filament 5, Livewire 4, 466 module directories, legacy and modular accounting, migrations, domain actions, APIs and tests. Finance Suite V1 is **NOT ACCEPTED for production**.

The audit found missing modular tenant ownership, disconnected journal approval controls, incomplete ledger/subledger integration and unsafe legacy history. Candidate repairs now enforce configured periods, restrict unconfigured books to explicit non-production setup, restore provider classes/schema and patch the reported dependency advisories. Complete production acceptance remains withheld.

At 7ef57f5, cloud Finance Integrity passes 33 accounting, 55 provider/schema and 93 host integrity cases; module validation, foundation doctor, locked Composer audit, Install and Docker pass. At 53d2a7f, all 1,312 full-suite cases and Pint/PHPStan pass, but enforced host coverage FAILS at 66.3530%. Further estimate/setup/schema repairs are under verification. No verified checkpoint or preview branch exists. See [review evidence](REVIEW-REPAIR-BASELINE.md), [implementation status](CURRENT-IMPLEMENTATION-STATUS.md), [acceptance](FINANCE-SUITE-V1-ACCEPTANCE.md), [security review](SECURITY-REVIEW.md) and [release checklist](RELEASE-CHECKLIST.md). Existing MIT notices are preserved; no professional compliance or live filing certification is claimed.
