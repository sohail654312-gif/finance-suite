<?php

declare(strict_types=1);

namespace Liberu\Accounting\Consolidation\Contracts;

use Liberu\Accounting\Consolidation\Models\ConsolidationGroup;

interface BookReportPreparer
{
    public function authorize(ConsolidationGroup $group): void;

    /** @param array{period: string, start_date: string, end_date: string, book_ids: list<int>, transaction_id: int, reconciliation_id: int} $selection */
    public function prepare(ConsolidationGroup $group, array $selection): ConsolidationGroup;
}
