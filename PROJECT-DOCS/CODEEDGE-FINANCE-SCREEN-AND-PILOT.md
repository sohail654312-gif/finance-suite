# Codeedge Finance Suite: private pilot handoff

The application sign-in, recovery screens and authenticated workspace use the official Codeedge logo from the Codeedge website repository. Its asset is served locally; the login screen does not load remote branding or send a sign-in to any new provider. Upstream attribution and software licences are unchanged.

The workspace shows operational counts, not a financial statement: posted journal entries dated in the current month, unposted journal entries and bank statements not marked reconciled. Counts and shortcuts follow the current verified workspace and resource permissions. Statements remain available through the accounting tools, with their own date and currency rules; the dashboard does not add balances in different currencies.

## Owner-only pilot

- Use a new isolated database with synthetic records. Set `APP_NAME="Codeedge Finance Suite"`, `FINANCE_SUITE_DEMO=true`, and `FINANCE_SUITE_REQUIRE_SUPPLIER_PAYMENT_REVIEW=true`; keep outbound mail and bank providers disconnected. Never copy client records, credentials or a production database into this setup.
- Use a protected HTTPS preview and keep forwarded ports private. Confirm you can sign in, the workspace name is correct, and the current preparer and reviewer are different users. Seed the approved active supplier review rule at a zero amount threshold for the synthetic pilot. Verify that submitting without an active rule fails closed, that the preparer cannot approve, and that the authorized second user can. No live funds move.
- A soft-closed month may reopen only for its workspace owner with a written reason. A hard-closed month stays closed. Recheck both rules against the intended host before giving a client their own account.
- The included `scripts/supplier-payables-demo.sh` starts an isolated SQLite fixture on a loopback port. See the project setup instructions for locked PHP/Javascript dependencies, a production-grade runtime and its separate release checklist. This owner demonstration is not production acceptance.
