# Finance Suite coverage sprint: approved and cancelled order conversions

- Purchase requests, accepted estimates and sales orders are re-read under a lock in the transaction that creates a draft. An old screen or another worker's cached record cannot substitute stale approval, cancellation, or direct-invoice status.
- If a new invoice cannot be paired with its persisted sales order status, the transaction aborts instead of retaining an untracked invoice.
- Existing test workflows use synthetic source records and assert no journal posting or external dispatch. This change does not replace independent authorization, accounting review, or production release checks.
