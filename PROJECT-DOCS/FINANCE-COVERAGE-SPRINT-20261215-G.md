# Finance Suite coverage sprint: Wise workspace controls

- Use the existing short-lived, single-use OAuth state bound to the persisted initiating accounting workspace. Invalid state still returns the same 422 status; the user must start again after switching workspaces or after old in-flight state expires.
- A current workspace member can read a credential-free Wise connection summary. Starting an authorization, refreshing balances (which writes a local snapshot), syncing, or disconnecting requires current accounting write access to that same workspace.
- Tests use mocked Wise services and disposable records. They verify successful ordinary authorization, changed workspace handling, and viewer action boundaries without contacting a payment provider. The local disconnect behavior, real OAuth settings, and webhook policy have not been redesigned.
