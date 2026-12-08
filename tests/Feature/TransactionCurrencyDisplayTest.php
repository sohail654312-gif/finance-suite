<?php

declare(strict_types=1);

use App\Filament\App\Resources\Transactions\Pages\ListTransactions;
use App\Models\AuditLog;
use App\Models\Currency;
use App\Models\JournalEntry;
use App\Models\Transaction;
use App\Models\User;
use App\Services\TeamManagementService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Number;
use Livewire\Livewire;

it('renders stored document amounts in their own currency and leaves legacy amounts neutral', function (): void {
    Http::preventStrayRequests();
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->actingAs($owner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($team);
    config(['app.locale' => 'de_DE']);
    Currency::query()->where('is_default', true)->update(['is_default' => false]);
    $base = Currency::query()->updateOrCreate(['code' => 'PKR'], ['name' => 'Pakistani rupee', 'symbol' => 'Rs', 'is_default' => true]);
    $foreign = Currency::query()->updateOrCreate(['code' => 'EUR'], ['name' => 'Euro', 'symbol' => '€', 'is_default' => false]);
    $record = fn (?Currency $currency, string $description, string $amount, string $rate): Transaction => Transaction::factory()->create([
        'team_id' => $team->getKey(), 'transaction_description' => $description, 'description' => $description,
        'currency_id' => $currency?->getKey(), 'exchange_rate' => $rate, 'amount' => $amount,
    ]);
    $domestic = $record($base, 'Synthetic PKR amount', '1234.56', '1.000000');
    $document = $record($foreign, 'Synthetic EUR amount', '2345.67', '1.125678');
    $legacy = $record(null, 'Synthetic legacy amount', '3456.78', '1.000000');
    $transactionSnapshot = fn (): array => Transaction::query()->orderBy('transaction_id')->get()->map->getRawOriginal()->all();
    $auditSnapshot = fn (): array => AuditLog::query()->orderBy('id')->get()->map->getRawOriginal()->all();
    $before = $transactionSnapshot();
    $audit = $auditSnapshot();

    Livewire::test(ListTransactions::class)
        ->assertCanSeeTableRecords([$domestic, $document, $legacy])
        ->assertSee(Number::currency(1234.56, in: 'PKR', locale: 'de_DE', precision: 2))
        ->assertSee(Number::currency(2345.67, in: 'EUR', locale: 'de_DE', precision: 2))
        ->assertSee('3.456,78 (currency unknown)')
        ->assertDontSee(Number::currency(2345.67, in: 'USD', locale: 'de_DE', precision: 2));

    $this->getJson('/api/transactions/'.$document->getKey())->assertOk()->assertJsonPath('data.amount', '2345.67');
    expect($document->fresh()->exchange_rate)->toBe('1.125678')
        ->and($transactionSnapshot())->toBe($before)->and($auditSnapshot())->toBe($audit)
        ->and(JournalEntry::count())->toBe(0);
});
