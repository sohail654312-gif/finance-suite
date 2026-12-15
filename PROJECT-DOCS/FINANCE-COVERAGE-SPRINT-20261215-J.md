# Finance Suite coverage sprint: Wise balance evidence

- Reject malformed profile lists, invalid or repeated profile identities, malformed or repeated balance rows, mismatched currency labels, missing amounts, and values not representable to exact cents.
- A failed provider result rolls back the complete local snapshot update, leaving the last verified snapshot unchanged. Preserve negative balances without rounding or silently changing the currency.
- The existing provider balance presentation convention remains in place; no transaction is posted and no real funds, tokens, or provider requests are used in these scenarios.
