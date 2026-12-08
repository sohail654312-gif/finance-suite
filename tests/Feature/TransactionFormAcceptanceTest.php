<?php

declare(strict_types=1);

use App\Filament\App\Resources\Transactions\Pages\CreateTransaction;
use App\Filament\App\Resources\Transactions\Pages\EditTransaction;
use App\Filament\App\Resources\Transactions\Pages\ListTransactions;
use App\Models\Account;
use App\Models\Currency;
use App\Models\ExchangeRate;
use App\Models\JournalEntry;
use App\Models\Transaction;
use App\Models\User;
use App\Services\TeamManagementService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

beforeEach(function (): void {
    Http::preventStrayRequests();
    $owner = User::factory()->create();
    $this->team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->owner = $owner->fresh();
    $this->actingAs($this->owner);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($this->team);
    $this->cash = Account::factory()->create([
        'team_id' => $this->team->getKey(), 'account_name' => 'Synthetic checking', 'balance' => '120.00',
    ]);
    $this->otherAccount = Account::factory()->create([
        'team_id' => $this->team->getKey(), 'account_name' => 'Synthetic clearing', 'balance' => '0.00',
    ]);
    Currency::query()->where('is_default', true)->update(['is_default' => false]);
    $this->baseCurrency = Currency::updateOrCreate(['code' => 'PKR'], [
        'name' => 'Pakistani Rupee', 'symbol' => 'Rs', 'is_default' => true,
    ]);
    $this->foreignCurrency = Currency::updateOrCreate(['code' => 'EUR'], [
        'name' => 'Euro', 'symbol' => '€', 'is_default' => false,
    ]);
    ExchangeRate::query()->create([
        'from_currency_id' => $this->foreignCurrency->getKey(), 'to_currency_id' => $this->baseCurrency->getKey(),
        'rate' => '1.125678', 'date' => '2026-12-01',
    ]);
});

it('validates and edits an ordinary Filament transaction with a stored rate and no ledger posting', function (): void {
    $create = Livewire::test(CreateTransaction::class)
        ->fillForm([
            'transaction_date' => '2026-12-02', 'transaction_description' => 'Synthetic cash listing',
            'amount' => '101.37', 'debit_account_id' => $this->cash->getKey(),
            'credit_account_id' => $this->otherAccount->getKey(),
        ])
        ->set('data.currency_id', $this->foreignCurrency->getKey())
        ->assertSchemaStateSet(['exchange_rate' => 1.125678]);
    $create->call('create')->assertHasNoFormErrors();

    $transaction = Transaction::query()->sole();
    expect($transaction->amount)->toBe('101.37')->and($transaction->exchange_rate)->toBe('1.125678')
        ->and($transaction->currency->getKey())->toBe($this->foreignCurrency->getKey())
        ->and($transaction->team_id)->toBe($this->team->getKey())
        ->and($transaction->user_id)->toBe($this->owner->getKey());
    $before = $transaction->getRawOriginal();
    Livewire::test(EditTransaction::class, ['record' => $transaction->getRouteKey()])
        ->fillForm(['amount' => 'invalid', 'transaction_description' => 'Rejected edit'])->call('save')
        ->assertHasFormErrors(['amount' => 'numeric']);
    expect($transaction->fresh()->getRawOriginal())->toBe($before)
        ->and($transaction->auditLogs()->pluck('event')->all())->toBe(['created']);

    Livewire::test(EditTransaction::class, ['record' => $transaction->getRouteKey()])
        ->set('data.currency_id', $this->baseCurrency->getKey())
        ->assertSchemaStateSet(['exchange_rate' => 1])
        ->fillForm(['amount' => '102.38', 'transaction_description' => 'Corrected cash listing'])
        ->call('save')->assertHasNoFormErrors();
    $transaction->refresh();
    Livewire::test(ListTransactions::class)
        ->assertSee('Synthetic checking')->assertSee('Synthetic clearing')
        ->searchTable('Corrected cash')->assertCanSeeTableRecords([$transaction])
        ->searchTable('Synthetic checking')->assertCanSeeTableRecords([$transaction])
        ->searchTable('Synthetic clearing')->assertCanSeeTableRecords([$transaction]);
    expect($transaction->currency->getKey())->toBe($this->baseCurrency->getKey())
        ->and($transaction->exchange_rate)->toBe('1.000000')->and($transaction->amount)->toBe('102.38')
        ->and($transaction->getAmountInDefaultCurrency())->toBe('102.38')
        ->and($transaction->auditLogs()->orderBy('id')->pluck('event')->all())->toBe(['created', 'updated'])
        ->and($this->cash->fresh()->balance)->toBe('120.00')
        ->and($this->otherAccount->fresh()->balance)->toBe('0.00')->and(JournalEntry::count())->toBe(0);
});

it('rejects invalid currency and rate changes through the API and keeps exact persisted cents and rate', function (): void {
    $payload = [
        'account_id' => $this->cash->getKey(), 'transaction_date' => '2026-12-02',
        'description' => 'Synthetic foreign transaction', 'amount' => '100.00',
    ];
    $this->postJson('/api/transactions', $payload + ['currency_id' => 999999, 'exchange_rate' => 'invalid'])
        ->assertUnprocessable()->assertJsonValidationErrors(['currency_id', 'exchange_rate']);
    expect(Transaction::count())->toBe(0);

    $this->postJson('/api/transactions', $payload + ['currency_id' => $this->foreignCurrency->getKey()])
        ->assertCreated()->assertJsonPath('data.amount', '100.00');
    $transaction = Transaction::query()->sole();
    expect($transaction->exchange_rate)->toBe('1.125678')
        ->and($transaction->currency_id)->toBe($this->foreignCurrency->getKey())
        ->and(number_format($transaction->getAmountInDefaultCurrency(), 6, '.', ''))->toBe('112.567800');

    $path = '/api/transactions/'.$transaction->getKey();
    $before = $transaction->getRawOriginal();
    $this->putJson($path, ['transaction_date' => 'incorrect', 'exchange_rate' => 'incorrect', 'amount' => '101.09'])
        ->assertUnprocessable()->assertJsonValidationErrors(['transaction_date', 'exchange_rate']);
    expect($transaction->fresh()->getRawOriginal())->toBe($before)
        ->and($transaction->auditLogs()->pluck('event')->all())->toBe(['created']);

    $this->putJson($path, ['amount' => '101.09', 'exchange_rate' => '1.250001'])
        ->assertOk()->assertJsonPath('data.amount', '101.09');
    $change = $transaction->auditLogs()->where('event', 'updated')->sole();
    expect($transaction->fresh()->exchange_rate)->toBe('1.250001')
        ->and((string) $change->old_values['exchange_rate'])->toBe('1.125678')
        ->and($change->user_id)->toBe($this->owner->getKey())
        ->and($this->cash->fresh()->balance)->toBe('120.00')->and(JournalEntry::count())->toBe(0);
});
