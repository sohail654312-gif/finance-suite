# Finance Suite private HTTPS rehearsal

This is a candidate review checklist, not deployment authorization. Do not use
live credentials, real clients, or financial providers in the rehearsal. Never
treat a green test as accounting sign-off.

## Build and connectivity

- The image builds Vite files from the JS lockfile and publishes the pinned
  Filament PHP package's own browser assets. The image build and nonpublishing CI
  check the Vite manifest, every referenced file, and the two core Filament
  runtimes. Do not rely on a tracked or laptop-generated public directory.
- RoadRunner is included from the upstream image digest, with an explicit config.
  CI boots the image with networking disabled and checks local HTTP readiness
  rather than just reporting a successful image build. The default entrypoint
  may be exercised against an isolated PostgreSQL on an internal-only network;
  startup still warms all framework caches, including real view directories.
  Optional modules must not register missing view directories. The image provisions
  its private opcode-cache directory before running as the nonroot user. The Compose default
  binds the app, database, cache and test mail service only to loopback. Its app
  port targets the actual internal RoadRunner listener (8000).
- Keep the PHP backend private and use an approved HTTPS edge with an actual
  access gate. Configure `FINANCE_TRUSTED_HTTPS_PROXIES` only with the immediate
  proxy's verified IP address(es) or narrow CIDR(s). Leave it empty for direct
  HTTPS. Do not supply wildcards or an unreviewed network range. The edge must
  overwrite the external scheme header and supply the intended Host. The
  application accepts only the forwarded scheme from the approved peer; it
  does not use forwarded Host, client identity or port.
- In `staging` or `production`, the existing web CSP continues to disallow
  scripts evaluated from strings. Intentional inline scripts carry the fresh
  response nonce.
  Keep panel protections separate. Do not enable Livewire's strict evaluator
  for the whole Filament panel on these versions: experimental playback found
  incompatible expressions. Do not relax the web policy to work around this.
- The authentication recovery form works with native HTML controls and does not
  require Alpine or inline scripts. Do not remove Fortify's CSRF, rate limit or
  recovery-code replacement controls.

## Hosted private acceptance (not performed by this local rehearsal)

1. Name the accountable owner and independent reviewer. Approve the private
   host, network scope, isolated PostgreSQL database and test-only roles.
2. Verify TLS, host configuration, tight routing, secure session cookies and
   denial for unapproved viewers before uploading any synthetic records.
3. On the approved pilot, create a fictitious supplier bill and record a
   previously made fictitious cash settlement. Try to post before reviewer
   approval; it must fail. Approve separately, post, and try an ordinary
   reversal; it must remain under controlled correction policy.
4. Import the test bank CSV. An invalid record must produce a review warning,
   not a clean-success message. Correct rejected rows before reconciliation.
   Compare the two exact candidates and zero residual
   without saving reconciliation or sign-off. Attach and revise a fictitious
   supplier or invoice supporting file. Readers cannot upload a new version.
   An unrelated tenant must not see the invoice, bill, statement or file.
5. Record the exact image digest. Back up the isolated test database, restore
   into a separate empty database. Back up and restore the attachment files
   separately. Compare ledger/report evidence and the bytes of the current
   attachment; verify old browser sessions no longer grant access.
6. Independent accountant signs the agreed treatments and close/reopen model.
   Do not merge PR #30, tag or release solely because this document passes.

Reference implementations: [Laravel Livewire CSP build](https://livewire.laravel.com/docs/4.x/csp),
[RoadRunner Docker image](https://docs.roadrunner.dev/docs/app-server/docker),
[setup-php coverage drivers](https://github.com/shivammathur/setup-php/blob/main/README.md).
