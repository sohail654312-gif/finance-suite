# Finance Suite coverage sprint: manual bank connection management

- The bank panel reads the persisted selected workspace, and creation, edit, deletion and provider-link initiation are limited to its current accounting users. Demo mode cannot initiate the provider-link action.
- The manual form cannot assign a reserved provider identity. Linked provider records are not editable/deletable through manual management. Connections with transactions, feed records, or balance evidence cannot be deleted through the panel; the server repeats eligibility checks on a locked record.
- Synthetic Livewire tests cover successful manual creation/edit, the viewer's read-only experience, and preserving imported records. No real provider connection, contact or data removal was performed. The existing provider-link destination was not redesigned.
