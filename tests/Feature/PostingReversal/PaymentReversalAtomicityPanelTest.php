<?php

declare(strict_types=1);

use App\Filament\App\Resources\Payments\Pages\ListPayments;
use App\Models\Account;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\User;
use App\Services\PaymentPostingService;
use App\Services\TeamManagementService;
use App\Services\TenantProvisioningService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

it('reports a payment reversal failure without changing an invoice, its source link or ledger balances', function (string $point): void {
    Http::preventStrayRequests();
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    app(TenantProvisioningService::class)->provisionChartOfAccounts($team);
    $customer = Customer::factory()->create(['team_id' => $team->id]);
    $invoice = Invoice::factory()->create(['team_id' => $team->id, 'customer_id' => $customer->id, 'total_amount' => '125.00']);
    $payment = Payment::create(['team_id' => $team->id, 'invoice_id' => $invoice->id, 'payment_amount' => '125.00', 'payment_date' => '2026-06-05']);
    app(PaymentPostingService::class)->post($payment);
    $link = $payment->fresh()->journal_entry_id;
    $count = JournalEntry::count();
    $balances = fn (): array => Account::where('team_id', $team->id)->orderBy('id')->pluck('balance', 'id')->all();
    $before = $balances();
    $refuse = true;
    Event::listen('eloquent.saving: '.Payment::class, function (Payment $source) use ($point, &$refuse): ?bool {
        return $refuse && $point === 'source' && $source->isDirty('journal_entry_id') && $source->journal_entry_id === null ? false : null;
    });
    Event::listen('eloquent.saving: '.Invoice::class, function (Invoice $source) use ($point, &$refuse): ?bool {
        return $refuse && $point === 'status' && $source->isDirty('payment_status') ? false : null;
    });

    $this->actingAs($owner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($team, isQuiet: true);
    $action = TestAction::make('unpost')->table($payment);
    Livewire::test(ListPayments::class)->callAction($action)->assertNotified('Cannot unpost payment');
    expect($payment->fresh()->journal_entry_id)->toBe($link)
        ->and($invoice->fresh()->payment_status)->toBe('paid')
        ->and($balances())->toBe($before)
        ->and(JournalEntry::count())->toBe($count);

    $refuse = false;
    Livewire::test(ListPayments::class)->callAction($action)->assertNotified('Unposted from ledger.');
    expect($payment->fresh()->journal_entry_id)->toBeNull()
        ->and($invoice->fresh()->payment_status)->toBe('pending')
        ->and(JournalEntry::count())->toBe($count + 1);
    Http::assertNothingSent();
})->with(['source', 'status']);
