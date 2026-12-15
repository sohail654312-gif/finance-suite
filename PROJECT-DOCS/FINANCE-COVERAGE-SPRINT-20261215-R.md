# Finance Suite coverage sprint: delayed charges become real draft invoice lines

- The previous “Add to Invoice” action only changed status. It now records one line, validates the updated subtotal, and links the source charge in the same transaction. A state or line persistence failure rolls back the entire action.
- A destination must be an unposted, pending invoice for the same workspace/customer, with supported existing lines and no existing approval chain. A voided or already linked charge cannot be reused. The panel scopes lists and available destination options and does not guess USD.
- The tests use disposable charges and invoices and confirm no journal posting or network effects. Existing tax calculation or policy is not changed; normal taxes and approval still require their own review.
