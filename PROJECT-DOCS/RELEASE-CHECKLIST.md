# Release checklist

**Production acceptance withheld. Do not merge.** PR #17 remains DRAFT. Preview must wait for a verified accounting checkpoint and a tested isolated demo boundary.

Evidence refreshed on 14 October 2026. The last executed candidate is ba77d7f; current corrections require new execution. GitHub refuses runners because account payments failed or the spending limit needs increasing. Exact evidence is in [the review baseline](REVIEW-REPAIR-BASELINE.md).

| Gate | Current result | Exact scope / remaining work |
|---|---|---|
| Composer validation / locked audit | PASS local | Strict metadata; zero advisories, zero filters; cloud repeat blocked |
| Locked dependency install | BLOCKED current | ba77d7f cloud Install PASS; no new runner started. Windows pcntl unsupported |
| Architecture boundaries | Corrected source / BLOCKED execution | Explicit core dependencies; 466-package static import/cycle inspection clean; actual suite still required |
| Finance Integrity | BLOCKED current | ba77d7f PASS: 38 accounting/approval, 56 provider/schema, 191 host/security cases; new suites unexecuted |
| Module validation / foundation doctor | BLOCKED current | ba77d7f PASS; fresh execution unavailable |
| Pint | PASS dirty local / BLOCKED full cloud | Changed files formatted; full ba77d7f Pint PASS |
| PHPStan | BLOCKED current | ba77d7f PASS at unchanged level 5; current changes must be analysed |
| Clean migrations | BLOCKED current | ba77d7f Install PASS; new Linux repeat unavailable |
| Full tests | BLOCKED current | Last executed: 1,487 passed, 1 architecture failure / 5,571 assertions; no new count claimed |
| 100% host coverage | FAIL last measured / BLOCKED new measurement | 10,663/14,274 lines (74.7023%), 3,611 uncovered; threshold/source scope unchanged |
| Codecov | BLOCKED external configuration | Owner reported access unavailable; upload failure enforcement retained |
| npm audit / frontend build | BLOCKED current cloud | ba77d7f Install PASS; frontend sources unchanged |
| git diff --check / PHP syntax | PASS local | All changed PHP inspected and parsed |
| Docker image build | BLOCKED current | ba77d7f PASS; new BCMath build-stage declaration requires cloud build; no local Docker |
| Production acceptance / public preview / merge | WITHHELD | Critical boundaries and mandatory gates remain unresolved; PR #17 DRAFT |

Gate counts measure verification evidence, not feature readiness. No production acceptance percentage is inferred from a green build. Local Docker is neither installed nor required.

- [ ] Executed evidence for all 18 integrity requirements.
- [ ] All 32 lifecycle steps reconcile statements, subledgers and history.
- [ ] Critical/High fixed/tested; Medium/Low dispositions recorded.
- [ ] Owned boundaries cover APIs/UI/reports/files/jobs/integrations/AI.
- [ ] One authoritative accounting result with verified migration.
- [ ] Authoritative rule versions and acknowledged live filing; safe sandbox contracts.
- [ ] Human audit opinions and AI mutation/signing safeguards.
- [ ] Complete synthetic demo isolated from production.
- [ ] Licence/attribution preserved.
- [ ] Backup/restore, retries/idempotency, health and rollback verified.
- [ ] Final SHA/branch/commits/files/exact test counts in closure report.

Heavy Linux PHP 8.5/Docker execution runs in cloud CI. Hosted preview additionally requires suitable hosting, persistent database, HTTPS and environment-managed demo credentials. Production operations/providers remain separate unresolved gates. Never place credentials in tracked files/logs; local Docker is not required. Inspect exact candidate CI before recording PASS.
