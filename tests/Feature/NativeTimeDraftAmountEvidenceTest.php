<?php

declare(strict_types=1);

use App\Filament\App\Resources\TimeEntries\Pages\CreateTimeEntry;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\TimeEntry;
use App\Models\User;
use App\Services\TeamManagementService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

it('uses the current form values for a synthetic time preview and persists the same verified amount', function (): void {
    Http::preventStrayRequests();
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->actingAs($owner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($team, isQuiet: true);
    $customer = Customer::factory()->create(['team_id' => $team->getKey()]);
    $invoice = Invoice::factory()->create(['team_id' => $team->getKey(), 'customer_id' => $customer->getKey(), 'total_amount' => '0.00']);

    $screen = Livewire::test(CreateTimeEntry::class)
        ->set('data.hourly_rate', '80.00');
    expect($screen->get('data.total_amount'))->toBeNull();
    $screen->fillForm(['customer_id' => $customer->getKey(), 'invoice_id' => $invoice->getKey(),
        'description' => 'Synthetic installation draft', 'start_time' => '2026-12-15 09:00:00',
        'end_time' => '2026-12-15 09:45:00'])->set('data.hourly_rate', '83.15');
    expect((string) $screen->get('data.total_amount'))->toBe('62.36');
    $screen->call('create')->assertHasNoFormErrors();
    $stored = TimeEntry::sole();
    expect($stored->total_amount)->toBe('62.36')
        ->and($invoice->calculateTotalFromTimeEntries())->toBe('62.36')
        ->and($invoice->fresh()->total_amount)->toBe('0.00')
        ->and(JournalEntry::count())->toBe(0);

    $stored->update(['end_time' => '2026-12-15 10:00:00', 'total_amount' => '62.36']);
    expect($stored->fresh()->total_amount)->toBe('83.15')
        ->and($invoice->fresh()->total_amount)->toBe('0.00')
        ->and(JournalEntry::count())->toBe(0);
    Http::assertNothingSent();
});

it('does not create a charge from an incomplete or backwards synthetic time interval', function (?string $start, ?string $end, ?string $rate): void {
    $draft = new TimeEntry(['start_time' => $start, 'end_time' => $end, 'hourly_rate' => $rate]);
    expect(fn () => $draft->calculateTotalAmount())->toThrow(DomainException::class, 'valid ordered interval')
        ->and($draft->total_amount)->toBeNull();
})->with([
    [null, '2026-12-15 10:00:00', '95.00'],
    ['2026-12-15 09:00:00', null, '95.00'],
    ['2026-12-15 09:00:00', '2026-12-15 10:00:00', null],
    ['', '2026-12-15 10:00:00', '95.00'],
    ['2026-12-15 09:00:00', '', '95.00'],
    ['2026-12-15 09:00:00', '2026-12-15 10:00:00', ''],
    ['2026-12-15 10:00:00', '2026-12-15 09:00:00', '95.00'],
    ['2026-12-15 09:00:00', '2026-12-15 10:00:00', '-10.00'],
]);
