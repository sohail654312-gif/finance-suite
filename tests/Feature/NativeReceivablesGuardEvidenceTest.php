<?php

declare(strict_types=1);

use App\Filament\App\Resources\Customers\Pages\ListCustomers;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\TeamManagementService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

it('shows the configured exact credit-limit boundary using only pending synthetic customer balances', function (): void {
    Http::preventStrayRequests();
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->actingAs($owner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($team, isQuiet: true);
    $customer = Customer::factory()->create(['team_id' => $team->getKey(), 'credit_limit' => '100.00']);
    $second = Customer::factory()->create(['team_id' => $team->getKey(), 'credit_limit' => '100.00', 'current_balance' => '80.00']);
    $invoice = Invoice::factory()->create(['team_id' => $team->getKey(), 'customer_id' => $customer->getKey(),
        'total_amount' => '20.00', 'payment_status' => 'pending']);
    Invoice::factory()->create(['team_id' => $team->getKey(), 'customer_id' => $customer->getKey(),
        'total_amount' => '80.00', 'payment_status' => 'pending']);
    Invoice::factory()->create(['team_id' => $team->getKey(), 'customer_id' => $customer->getKey(),
        'total_amount' => '50.00', 'payment_status' => 'paid']);

    $customer->updateBalance();
    expect((float) $customer->fresh()->current_balance)->toBe(100.0)
        ->and($customer->fresh()->isOverCreditLimit())->toBeTrue();
    Livewire::test(ListCustomers::class)->filterTable('over_credit_limit')
        ->assertCanSeeTableRecords([$customer])->assertCanNotSeeTableRecords([$second]);

    $invoice->update(['payment_status' => 'paid']);
    $customer->updateBalance();
    expect((float) $customer->fresh()->current_balance)->toBe(80.0)
        ->and($customer->fresh()->isOverCreditLimit())->toBeFalse()
        ->and(JournalEntry::count())->toBe(0);
    Http::assertNothingSent();
});

it('removes only an unlinked synthetic customer draft from a local maintenance page', function (): void {
    Http::preventStrayRequests();
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->actingAs($owner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($team, isQuiet: true);
    $discard = Customer::factory()->create(['team_id' => $team->getKey()]);
    $retained = Customer::factory()->create(['team_id' => $team->getKey()]);
    $before = $retained->fresh()->getRawOriginal();

    Livewire::test(ListCustomers::class)
        ->callAction(TestAction::make('delete')->table($discard))
        ->assertHasNoActionErrors();
    expect($discard->fresh())->toBeNull()
        ->and($retained->fresh()->getRawOriginal())->toBe($before)
        ->and(JournalEntry::count())->toBe(0);
    Http::assertNothingSent();
});
