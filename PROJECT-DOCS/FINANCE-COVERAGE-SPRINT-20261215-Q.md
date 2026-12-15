# Finance Suite coverage sprint: FX quotes and recorded asset currency

- Provider refresh is disabled in demo mode and without a configured endpoint, key, or base currency. A single-pair cache miss only refreshes that pair from the configured default base.
- Timeout, malformed values, invalid or excessively precise amounts and future-only dated stored rates do not overwrite or masquerade as usable quotes. Historical accounting reports still use their existing date-specific persisted-rate checks.
- Native legacy asset cost and salvage are displayed as currency unknown rather than labeled USD. Assets do not store their own currency.
- All provider requests and errors in the verification use a fake HTTP transport. Figures are synthetic, not live market rates.
