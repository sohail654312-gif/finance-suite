<div class="space-y-4 text-sm">
    <p class="font-semibold">Preview only — not posted or approved.</p>
    @if ($dateInvalid)
        <p role="status">Enter a valid proposed effective date.</p>
    @elseif ($result === null)
        <p>Choose a proposed date to inspect the existing payment. This date is not saved.</p>
    @else
        <dl class="grid grid-cols-2 gap-2">
            <dt>Current bill outstanding</dt>
            <dd>{{ $result['bill']['outstanding'] ?? 'Unverified' }}</dd>
            <dt>Recorded payment</dt>
            <dd>{{ $result['amount'] ?? 'Unverified' }}</dd>
            <dt>Transaction currency</dt>
            <dd>{{ $result['currency'] ?? 'Not recorded' }}</dd>
            <dt>Original recorder evidence</dt>
            <dd>{{ $result['recorder_evidence_present'] ? 'Present' : 'Missing' }}</dd>
            <dt>Linked payment journal</dt>
            <dd>{{ ucfirst(str_replace('_', ' ', $result['payment_journal'])) }}</dd>
            <dt>Linked bill journal</dt>
            <dd>{{ ucfirst(str_replace('_', ' ', $result['bill_journal'])) }}</dd>
            <dt>Proposed effective date</dt>
            <dd>{{ $result['effective_date'] }}</dd>
        </dl>
        <p>No proposed posting or new balance is calculated here while correction policy and source evidence remain unverified.</p>
        <div>
            <h3 class="font-semibold">Items requiring review</h3>
            <ul class="list-inside list-disc">
                @foreach ($result['reason_codes'] as $reason)
                    <li>{{ ucfirst(str_replace('_', ' ', $reason)) }}</li>
                @endforeach
            </ul>
        </div>
    @endif
</div>
