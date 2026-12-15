# Finance Suite coverage sprint: current workspace membership evidence

The native access helper now follows the organizations module’s existing active membership window: no read or write after expiry or before the effective start; read requires an active workspace, and write still requires the accounting role. The explicitly selected dashboard can read another active authorized workspace without altering the user's saved selection. Its lookup avoids ambient model scopes only for the authenticated actor's identity and exact workspace membership; reporting queries stay scoped.

Synthetic tests exercise active, not-yet-effective, expired and inactive memberships, viewer read-only and inactive workspaces without exposing or changing financial records.
