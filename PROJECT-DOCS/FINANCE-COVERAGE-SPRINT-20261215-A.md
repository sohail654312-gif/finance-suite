# Finance Suite coverage sprint: catalogue boundaries and billing readiness

**Base:** `13f41ef5a654a66d77c6b401b97a40851a2bf90f`; exact prior host coverage 92.9882%. This is an isolated review patch. No production deployment, live provider requests, monetary transfers, invoices or filings.

- Native catalogue reads explicitly match both the active panel workspace and the user's persisted authorized selection. Create/edit/delete require existing writable membership and retain the preceding Filament policy checks. Row and edit-page delete explicitly enforce the same check; remove the bulk delete control rather than implying it authorizes each item. The viewer's own records remain visible; the foreign-workspace record is absent. A synthetic accountant has the ordinary same-workspace create/edit/delete permissions, not permissions for a mismatched workspace. Tests assert the existing records are unchanged. This does not change business policy for opening stock or historical item disposal; those flows are not certified here.
- New billing tests use a deny-by-default HTTP fake. Disabled, unconfigured or invalid requests emit no calls; missing provider IDs do not create fabricated checkout/customer state. A simulated provider outage does not change existing entitlement. Synthetic stale/malformed billing events are rejected and a duplicate accepted event does not extend a trial. Restricted users retain access to billing recovery and exports. Staging CSP and removal of version headers are exercised in a synthetic response.
- Tests exercise a failed Wise authorization response that withholds internal error detail, and check consistent amounts, decisions and reasons in expense notifications without sending any messages.

## Verification

Selected SQLite suites passed 59 tests, 642 assertions. Focused PHPStan for the changed runtime files and Pint passed. Final host and PostgreSQL results below.

- Exact full SQLite: **2,635 tests / 14,486 assertions**, zero failures/errors/skips. Host: **15,992 / 17,128 = 93.3676%**. Previous 92.9882%; 78 more lines covered, 14 more lines executable. At the present denominator 280 more covered lines are needed for 95%. The unchanged 100% gate failed.
- Disposable PostgreSQL 17.12: **14 tests / 663 assertions** passed, including both logical restores. Joined restore preserved 11 table digests and matching reports.

## Next verified-control batch

Review provider OAuth workspace binding and persisted write boundaries with synthetic Xero/Sage/QBO data, then payments/report integrity. The sprint target is 95% measured host coverage, not a reduction in the existing 100% release gate. Avoid backfilling unsupported HMRC schemas solely to make unreachable financial-calculation code appear tested.
