# Finance Suite coverage sprint: native fixed asset schedules

- The schedule view now reads saved depreciation rows in the active persisted workspace, rather than invoking a missing model method or implying a calculation happened. Empty history is identified explicitly and no currency is guessed.
- The native asset panel scopes records to the workspace and limits create/edit/delete and calculation actions. New records and generated depreciation evidence retain their workspace. Existing calculations and acquisitions are protected from routine deletion, and a repeated calculation leaves saved rows untouched.
- Invalid life, cost or salvage inputs do not generate rows. Reducing-balance calculation caps expense at the amount remaining above the recorded salvage value. These are checks of the application's existing administrative calculation, not tax rules or approval to post accounting entries.
- Browser component tests use disposable assets and assert no journal posting.
