# Finance Suite coverage sprint: recurring draft integrity

- Each occurrence and cursor advance share a transaction and a lock on the persisted template. A worker that opened a stale template uses the newly committed cursor, rather than creating a second draft.
- A failed draft, line save, or cursor save aborts the occurrence. The scheduled command still processes other templates and logs the failure class, not the exception text.
- A new draft does not inherit the template's journal link, external accounting identifiers, or reminder delivery history. The system still creates drafts only, without automatically posting or transmitting documents.
- SQLite scenarios cover stale workers, a failing template beside a successful one, and distinct draft identity. The PostgreSQL contention fixture uses two local synthetic workers, a disposable database and no external calls. PostgreSQL row-lock evidence is not a statement about concurrency guarantees on every database engine.
