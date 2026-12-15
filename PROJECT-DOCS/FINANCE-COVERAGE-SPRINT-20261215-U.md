# Finance Suite coverage sprint: account token and notification boundaries

- The personal token panel renders only the signed-in user's token metadata and revokes the exact selected record after confirmation. It does not render secret material, keep an editable account identifier, or expose a hidden wildcard issuance action.
- Queued approval notices resolve the current persisted step and active workspace membership, including the effective dates. Completed or stale steps and expired or inactive members are not notified.
- Manual and scheduled payment reminder commands do not send in demo mode or without an active policy. Demo execution does not consume reminder counts.
- Tests use only disposable tokens, fake notifications and synthetic accounts. No real credential, mail, SMS, provider or posting action was used.
