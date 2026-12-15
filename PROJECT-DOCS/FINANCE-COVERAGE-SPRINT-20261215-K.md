# Finance Suite coverage sprint: read-only supplier correction evidence

- The correction preview identifies imported records with incomplete bill or vendor linkage.
- A balanced journal still needs the expected payment lines. A split or wrong-account posting does not become valid merely because its debits equal its credits.
- These scenarios snapshot financial and audit data before opening the preview and assert it is unchanged after each check. All postings in the fixtures are synthetic in disposable databases. No correction, posting, approval or external action is enabled by the production code change (there is no production code change in this tranche).
