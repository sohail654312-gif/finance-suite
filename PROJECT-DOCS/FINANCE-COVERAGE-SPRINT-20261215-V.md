# Finance Suite coverage sprint: bank integration authority and disconnect

- Reuse active persisted workspace membership for the native Plaid API and background sync. Expired members are not allowed to initiate or resume bank actions.
- Link refresh, balance reads, and disconnection require Plaid-specific connection identity instead of treating a manual or other-provider entry as Plaid. Demo mode does not initiate external linking, refresh or disconnect.
- Do not report disconnection when the provider does not confirm removal. A confirmed removal clears local link credentials and retains transaction and feed history. This does not claim that provider and local writes are one distributed transaction.
- Tests use mocked or fake provider responses and disposable local records. No real bank action was taken.
