<?php

declare(strict_types=1);

use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Estimate;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Transaction;
use App\Models\User;
use App\Services\TeamManagementService;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

beforeEach(function (): void {
    Http::preventStrayRequests();
    $owner = User::factory()->create();
    $this->team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->owner = $owner->fresh();
});

it('validates, updates and removes an owned unposted document without posting anything', function (string $resource, string $model, string $dateField, string $deadline): void {
    Sanctum::actingAs($this->owner, [$resource.':read', $resource.':write']);
    $customer = Customer::factory()->create(['team_id' => $this->team->getKey()]);
    $uri = '/api/v1/'.$resource;
    $draft = $this->postJson($uri, ['customer_id' => $customer->getKey(), $dateField => '2026-12-01',
        $deadline => '2026-12-20', 'total_amount' => '85.05', 'notes' => 'Synthetic draft'])->assertCreated()->json();
    $key = $draft[(new $model())->getKeyName()];
    $resourceUri = $uri.'/'.$key;
    $before = $model::findOrFail($key)->getRawOriginal();

    $this->putJson($resourceUri, [$deadline => 'invalid date', 'notes' => 'Must not be saved'])
        ->assertUnprocessable()->assertJsonValidationErrors($deadline);
    expect($model::findOrFail($key)->getRawOriginal())->toBe($before);
    $this->putJson($resourceUri, ['customer_id' => $customer->getKey(), $deadline => '2026-12-24',
        'total_amount' => '85.17', 'notes' => 'Agreed draft terms'])->assertOk()->assertJsonPath('notes', 'Agreed draft terms');
    $record = $model::findOrFail($key);
    expect(bcadd((string) $record->total_amount, '0', 2))->toBe('85.17')
        ->and($record->{$deadline}->toDateString())->toBe('2026-12-24')
        ->and($record->team_id)->toBe($this->team->getKey());
    $this->deleteJson($resourceUri)->assertOk()->assertExactJson(['deleted' => true]);
    $this->getJson($resourceUri)->assertNotFound();
    expect($model::find($key))->toBeNull()->and(JournalEntry::count())->toBe(0);
})->with([
    'invoice' => ['invoices', Invoice::class, 'invoice_date', 'due_date'],
    'estimate' => ['estimates', Estimate::class, 'estimate_date', 'expiration_date'],
]);

it('returns and records the ordinary transaction CRUD history without an automatic journal', function (): void {
    Sanctum::actingAs($this->owner);
    $account = Account::factory()->create(['team_id' => $this->team->getKey(), 'opening_balance' => '0.00', 'balance' => '0.00']);
    $base = '/api/transactions';
    $record = $this->postJson($base, ['account_id' => $account->getKey(), 'amount' => '21.08',
        'transaction_date' => '2026-12-01', 'description' => 'Synthetic receipt'])->assertCreated();
    $transaction = Transaction::query()->sole();
    $path = $base.'/'.$transaction->getKey();
    $record->assertJsonPath('data.amount', '21.08');
    $this->getJson($path)->assertOk()->assertJsonPath('data.description', 'Synthetic receipt');
    $this->putJson($path, ['amount' => 'text'])->assertUnprocessable()->assertJsonValidationErrors('amount');
    expect($transaction->fresh()->amount)->toBe('21.08');
    $this->putJson($path, ['amount' => '22.09', 'description' => 'Corrected receipt memo'])->assertOk()->assertJsonPath('data.amount', '22.09');
    $this->deleteJson($path)->assertNoContent();
    $this->getJson($path)->assertNotFound();
    $events = AuditLog::query()->where('auditable_type', Transaction::class)->where('auditable_id', $transaction->getKey())->orderBy('id')->get();
    expect($events->pluck('event')->all())->toBe(['created', 'updated', 'deleted'])
        ->and($events->pluck('user_id')->unique()->all())->toBe([$this->owner->getKey()])
        ->and($events[1]->new_values['description'])->toBe('Corrected receipt memo')
        ->and(JournalEntry::count())->toBe(0)->and($account->fresh()->balance)->toBe('0.00');
});
