<?php

declare(strict_types=1);

use Tests\Support\ReleaseCandidateLifecycle;

it('reconciles independent bank rows against the same PKR ledger as native documents, approvals and statements', function (): void {
    ReleaseCandidateLifecycle::run($this);
});

it('carries a fictional accepted quote through invoice, partial collections, approved supplier payment and bank review', function (): void {
    ReleaseCandidateLifecycle::run($this, fromQuote: true);
});
