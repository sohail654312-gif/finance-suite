# Finance Suite coverage sprint: approval evidence exclusions

Tests verify that an approved-looking header cannot authorize a posting without the expected individual reviewer step, and that recorded approval remains historical evidence after a member loses authorization. A missing source, unpersisted document, unsupported source or unrecorded payout currency does not become verified approval evidence.

Only disposable records and fake notifications are used. These tests assert no journal is posted and do not enable a correction, approval shortcut or provider execution.
