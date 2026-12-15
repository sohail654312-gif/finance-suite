# Finance Suite coverage sprint: Bank Connections panel

- The list and detail screens share one synchronization action and confirmation. Current accounting membership in the selected workspace is checked before synchronization or a table disconnect; viewers can still read the connection.
- Only a usable Plaid link offers synchronization. A connection needing fresh authorization retains its cursor and no longer offers Sync. Error messages shown in the panel do not contain provider exceptions.
- The coverage scenarios use a simulated Plaid provider and do not contact a bank or real provider. They check committed cents, provider failure, fresh authorization, and ordinary viewer action visibility. This does not change the connection setup workflow, enable production providers, or approve any accounting post.
