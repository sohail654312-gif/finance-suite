# Finance Suite coverage sprint: consolidated report rejection evidence

The synthetic two-book acceptance scenario now requires the public application API to reject:
- A selected reconciliation reference with no evidence.
- Additional posted activity on a control account reserved for the single intercompany elimination.
- Books that use the same account code with incompatible account descriptions.

Each refusal leaves the draft unprepared and preserves the accounting source snapshot. Temporary fixture changes are discarded using savepoints before the original balanced prepare/publish acceptance path is run. This is test evidence, not a change to production consolidation behavior or release policy.
