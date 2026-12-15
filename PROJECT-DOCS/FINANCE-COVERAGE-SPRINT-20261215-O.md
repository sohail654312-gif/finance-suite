# Finance Suite coverage sprint: profile and credential save failures

Profile updates and application credential changes no longer report success when the model refuses to persist the update. A failed verified-email change also cannot send a verification notification for an address that was not saved.

Synthetic identity fixtures verify that ordinary validation and successful changes continue to work while a deliberately cancelled write leaves the stored user record unchanged. Notifications are faked; no real accounts, credentials, password-reset operations or outgoing emails are used.
