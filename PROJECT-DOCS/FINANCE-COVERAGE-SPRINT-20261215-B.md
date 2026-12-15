# Finance Suite coverage sprint: accounting connector workspace controls

**Base:** `08d1dfff83d43448f6c7cbc4700c0d4f5a726847` (93.3676% host coverage). Scope: QuickBooks Online, Sage and Xero web API and simulated providers. Do not infer production connection, no public webhook registration, and no actual provider activity or deployment.

- Pending authorization uses the persisted writable workspace at initiation and consumption, a ten-minute lifetime, and the existing provider/user key. Legacy in-flight states stored as strings no longer validate and must restart. This does not certify distributed cache races or production OAuth redirect configuration.
- Connection listing uses persisted read membership; provider authorization, sync and disconnect use persisted write membership plus exact workspace ownership. The view shows safe connection summary fields only. Tests cover owner scope and viewer denial; endpoint success asserts the return shape using a stub, never a live provider session.
- Reconnection records its validated workspace at creation/update, not in a second controller save. A previously owned connection is not moved to a different workspace. QBO can reject a conflict before exchanging credentials because the realm is already provided. Sage/Xero learn the organization from the provider and fail rather than creating an incomplete connection when it is absent. Same-org conflicts remain conservative, not an automatic ownership migration.
- Scope is limited to the three named controllers. Does not change bank or Plaid provider behavior, commercial integration readiness, financial posting, or release policy.

## Verification

Focused PHPStan on the changed controllers, grant, and services passed. All evidence below uses synthetic data, no live calls. The report distinguishes application coverage from completion or release acceptance.

## Next verification tranche

Keep the provider work isolated. Move on to different control areas: review accounting period/credit memo transitions, source reconciliation edge cases, and safe report presentation. Do not fake payroll or tax schemas to reach a numeric goal. Keep the same independent 100% release threshold even when the 95% sprint milestone is met.
