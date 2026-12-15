# Finance Suite coverage sprint: receivables and reminder correctness

- Mail and SMS use the invoice's recorded due date when present rather than its issue date. An invoice lacking a due date gets a neutral reminder without an invented date.
- A reminder no longer guesses USD or represents an invoice's face amount as a verified outstanding balance. The email directs the recipient to the existing invoice link to review the balance.
- Tests build reminder text without sending real messages. Existing command boundary tests use a fake notification sink.
- Synthetic receivables tests cover customer and invoice credit filters, exclusion of fully applied credit, and preservation of a delayed charge's original invoice when the same charge is submitted twice.
- This is not authorization to send reminders, approve accounting corrections, enable real integrations, or deploy. The host release coverage threshold is unchanged.
