<?php

declare(strict_types=1);

use App\Filament\App\Resources\RevenueSchedules\Pages\CreateRevenueSchedule;
use App\Filament\App\Resources\RevenueSchedules\Pages\ListRevenueSchedules;
use App\Models\Account;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\RevenueSchedule;
use App\Models\User;
use App\Services\RevenueRecognitionService;
use App\Services\TeamManagementService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

it('validates schedule accounts and saves exact unfunded recognition amounts without posting journals', function (): void {
    Http::preventStrayRequests();
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->actingAs($owner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($team);
    $customer = Customer::factory()->create(['team_id' => $team->getKey()]);
    $invoice = Invoice::factory()->create(['team_id' => $team->getKey(), 'customer_id' => $customer->getKey(),
        'invoice_date' => '2026-10-01', 'total_amount' => '101.00']);
    $deferred = Account::factory()->create(['team_id' => $team->getKey(), 'account_type' => 'liability', 'normal_balance' => 'credit']);
    $revenue = Account::factory()->create(['team_id' => $team->getKey(), 'account_type' => 'revenue', 'normal_balance' => 'credit']);
    $fields = ['invoice_id' => $invoice->getKey(), 'periods' => 3, 'deferred_account_id' => $deferred->getKey()];
    Livewire::test(CreateRevenueSchedule::class)->fillForm($fields + ['revenue_account_id' => $deferred->getKey()])
        ->call('create')->assertNotified('Cannot create revenue schedule');
    expect(RevenueSchedule::count())->toBe(0)->and(JournalEntry::count())->toBe(0);
    Livewire::test(CreateRevenueSchedule::class)->fillForm($fields + ['revenue_account_id' => $revenue->getKey()])
        ->call('create')->assertHasNoFormErrors();
    $schedule = RevenueSchedule::query()->sole();
    $entries = $schedule->entries()->orderBy('period_number')->get();
    expect($entries->pluck('amount')->all())->toBe(['33.67', '33.67', '33.66'])
        ->and($entries->map(fn ($entry) => $entry->recognition_date->toDateString())->all())->toBe(['2026-10-01', '2026-11-01', '2026-12-01'])
        ->and(app(RevenueRecognitionService::class)->recognizeDue($schedule))->toBe(0)
        ->and($schedule->entries()->where('recognized', true)->count())->toBe(0)
        ->and(JournalEntry::count())->toBe(0);
    Livewire::test(ListRevenueSchedules::class)->assertCanSeeTableRecords([$schedule])->assertSee('0 / 3');
});
