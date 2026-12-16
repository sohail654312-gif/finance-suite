# Host-app coverage boundary review

This cumulative review includes regression tests for synthetic native accounting,
provider adapters with faked HTTP, and normal recoverable application failures.
It targets the existing host-app coverage verifier; the verifier, source scope,
and required threshold are unchanged.

The final exercises include protected payable approval and posting if a stored
reference can no longer be verified, delayed charge and journal draft integrity,
read-only consolidation when a required book account is absent, and local credit
maintenance without a browser session. The suite checks that failed validation
does not change journals, credits, draft invoices, or a bank sync cursor. Provider
fixtures never send a real request, dispatch a real payment, or access customer data.

The two legacy member actions keep the same validators with or without configured
roles. The bank statement upload uses the same CSV and OFX handlers through one
dispatcher. The bootstrap's existing broadcasting route and channels remain active;
no second provider is necessary to register them.

Release requires independent confirmation beyond line coverage. This branch is
for review, not a production readiness decision or permission to merge or deploy.
