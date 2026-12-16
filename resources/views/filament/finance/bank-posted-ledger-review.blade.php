<div class="space-y-4 text-sm">
    <p class="font-semibold">Read-only review — no matching, posting or sign-off is saved.</p>
    @if ($reason !== null)
        <p role="status">Review unavailable: {{ $reason }}</p>
    @elseif ($result !== null)
        <p>{{ $result['period']['start'] }} to {{ $result['period']['end'] }} · {{ $result['currency'] }}</p>
        <p role="status" class="font-semibold">
            {{ $result['balanced'] ? 'Balances agree after known uncleared movement.' : 'Items or differences still need review.' }}
        </p>
        @if ($result['same_account_month_statement_count'] > 0)
            <p role="status">More than one statement is recorded for this account this month. Check date coverage and duplicate imports before signing off.</p>
        @endif
        <dl class="grid grid-cols-2 gap-2">
            <dt>Bank opening (implied)</dt><dd>{{ $result['statement']['opening_implied_by_statement'] }}</dd>
            <dt>Posted ledger opening</dt><dd>{{ $result['ledger']['opening_posted'] }}</dd>
            <dt>Bank closing</dt><dd>{{ $result['statement']['closing'] }}</dd>
            <dt>Posted ledger closing</dt><dd>{{ $result['ledger']['closing'] }}</dd>
            <dt>Known uncleared ledger movement</dt><dd>{{ $result['uncleared_movement'] }}</dd>
            <dt>Unexplained closing difference</dt><dd>{{ $result['residual_variance'] }}</dd>
            <dt>Opening difference</dt><dd>{{ $result['opening_variance'] }}</dd>
            <dt>Imported credit difference</dt><dd>{{ $result['statement_credit_variance'] }}</dd>
            <dt>Imported debit difference</dt><dd>{{ $result['statement_debit_variance'] }}</dd>
        </dl>
        <p>Amounts are shown in {{ $result['currency'] }}. A zero unexplained difference is not an approval.</p>
        <dl class="grid grid-cols-2 gap-2">
            <dt>Unique candidate matches</dt><dd>{{ count($result['matches']) }}</dd>
            <dt>Ambiguous groups</dt><dd>{{ count($result['ambiguous']) }}</dd>
            <dt>Bank rows without a matching ledger item</dt><dd>{{ count($result['unmatched_statement']) }}</dd>
            <dt>Known uncleared ledger rows</dt><dd>{{ count($result['uncleared_ledger']) }}</dd>
            <dt>Bank rows outside the period</dt><dd>{{ count($result['out_of_period_statement_ids']) }}</dd>
        </dl>
        @if ($result['ambiguous'] !== [] || $result['unmatched_statement'] !== [] || $result['uncleared_ledger'] !== [] || $result['out_of_period_statement_ids'] !== [])
            <div class="space-y-2">
                <h3 class="font-semibold">Evidence to review</h3>
                <p>Showing up to 10 entries per category. The totals above include all entries.</p>
                <ul class="list-inside list-disc">
                    @foreach (array_slice($result['ambiguous'], 0, 10) as $group)
                        <li>Ambiguous: {{ $group['statement'][0]['date'] }}, {{ $group['statement'][0]['amount'] }}; {{ count($group['statement']) }} bank rows and {{ count($group['ledger']) }} ledger lines.</li>
                    @endforeach
                    @foreach (array_slice($result['unmatched_statement'], 0, 10) as $row)
                        <li>Bank row #{{ $row['transaction_id'] }}: {{ $row['date'] }}, {{ $row['amount'] }}</li>
                    @endforeach
                    @foreach (array_slice($result['uncleared_ledger'], 0, 10) as $row)
                        <li>Journal #{{ $row['journal_id'] }}: {{ $row['date'] }}, {{ $row['amount'] }}</li>
                    @endforeach
                    @foreach (array_slice($result['out_of_period_statement_ids'], 0, 10) as $id)
                        <li>Outside period: bank row #{{ $id }}</li>
                    @endforeach
                </ul>
            </div>
        @endif
    @endif
</div>
