<?php

declare(strict_types=1);

use Tests\Support\BookConsolidationAcceptance;

it('publishes a reconciled same-currency consolidation without changing either source ledger', function (): void {
    BookConsolidationAcceptance::run($this);
});
