<?php

declare(strict_types=1);

use Tests\Support\ReleaseCandidateLifecycle;

it('reconciles independent bank rows against the same PKR ledger as native documents, approvals and statements', function (): void {
    ReleaseCandidateLifecycle::run($this);
});
