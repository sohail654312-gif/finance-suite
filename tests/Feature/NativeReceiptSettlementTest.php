<?php

declare(strict_types=1);

use App\Filament\App\Resources\Payments\Pages\CreatePayment;
use App\Filament\App\Resources\Payments\Pages\ListPayments;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\Team;
use App\Models\User;
use App\Services\GeneralLedgerService;
use App\Services\InvoicePostingService;
use App\Services\NativeControlReconciliationService;
use App\Services\PaymentPostingService;
use App\Services\TenantProvisioningService;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

it('reconciles a partial and final receipt on their effective dates after closed-period refusal', function (): void {
    Http::preventStrayRequests();
    $this->travelTo(new DateTimeImmutable('2026-11-05T09:00:00Z'));
    $owner = User::factory()->create();
    $team = Team::forceCreate(['id' => 4201, 'name' => 'Synthetic receipts workspace', 'user_id' => $owner->getKey(), 'personal_team' => true]);
    $owner->switchTeam($team);
    $this->actingAs($owner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant(null);

    app(TenantProvisioningService::class)->provisionChartOfAccounts($team);
    $accounts = Account::query()->where('team_id', $team->getKey());
    $pk = Currency::query()->firstOrCreate(['code' => 'PKR'], ['name' => 'Pakistani rupee', 'symbol' => 'Rs']);
    (clone $accounts)->update(['currency_id' => $pk->getKey()]);
    $cash = (clone $accounts)->where('account_number', 1000)->sole();
    $receivable = (clone $accounts)->where('account_number', 1100)->sole();
    $customer = Customer::factory()->create(['team_id' => $team->getKey()]);
    $invoice = Invoice::factory()->create(['team_id' => $team->getKey(), 'customer_id' => $customer->getKey(),
        'invoice_date' => '2026-11-05', 'due_date' => '2026-11-15', 'total_amount' => '114.83', 'payment_status' => 'pending']);
    app(InvoicePostingService::class)->post($invoice);
    $originalInvoiceJournal = $invoice->fresh()->journalEntry->load('lines')->toArray();

    $audit = fn (): array => AuditLog::query()->orderBy('id')->get()->map->getRawOriginal()->all();
    $control = fn (string $asOf): array => app(NativeControlReconciliationService::class)->snapshot($asOf);
    $trial = fn (string $asOf): array => app(GeneralLedgerService::class)->getTrialBalance($asOf)->keyBy('account_id')->all();
    $book = fn (): array => [
        $invoice->fresh()->getRawOriginal(),
        $invoice->payments()->orderBy('payment_id')->get()->map->getRawOriginal()->all(),
        JournalEntry::query()->where('team_id', $team->getKey())->with('lines')->orderBy('id')->get()->toArray(),
        $cash->fresh()->balance, $receivable->fresh()->balance, $audit(), $control('2026-11-20'), $trial('2026-11-20'),
    ];

    $this->travelTo(new DateTimeImmutable('2026-11-20T10:00:00Z'));
    $firstForm = ['invoice_id' => $invoice->getKey(), 'payment_date' => '2026-11-20', 'payment_amount' => '39.27'];
    $beforeInvalid = $book();
    Livewire::test(CreatePayment::class)->fillForm([...$firstForm, 'payment_amount' => 'invalid'])
        ->call('create')->assertHasFormErrors(['payment_amount' => 'numeric']);
    expect($book())->toBe($beforeInvalid)->and(Payment::count())->toBe(0);

    Livewire::test(CreatePayment::class)->fillForm($firstForm)->call('create')->assertHasNoFormErrors();
    $first = $invoice->payments()->sole();
    expect($first->team_id)->toBe($team->getKey())->and($first->payment_amount)->toBe('39.27')
        ->and($first->journal_entry_id)->toBeNull()->and($invoice->fresh()->payment_status)->toBe('pending');
    $team->forceFill(['books_locked_before' => '2026-11-21'])->save();
    $beforeRefusal = $book();
    Livewire::test(ListPayments::class)->callTableAction('postToLedger', $first)
        ->assertNotified(Notification::make()->title('Cannot post payment')
            ->body('Cannot save journal entry dated 2026-11-20: the books are closed before 2026-11-21.')->danger());
    expect($book())->toBe($beforeRefusal)
        ->and($control('2026-11-20')['pending_postings']['receipts'])->toBe(1);

    $team->forceFill(['books_locked_before' => null])->save();
    $this->travelTo(new DateTimeImmutable('2026-11-21T11:11:00Z'));
    Livewire::test(ListPayments::class)->callTableAction('postToLedger', $first->fresh())->assertHasNoActionErrors();
    $firstEntry = $first->fresh()->journalEntry;
    expect($firstEntry->posted_at->equalTo(now()))->toBeTrue()->and($invoice->fresh()->payment_status)->toBe('partial');

    $this->travelTo(new DateTimeImmutable('2026-11-26T12:34:00Z'));
    $remaining = bcsub('114.83', '39.27', 2);
    Livewire::test(CreatePayment::class)->fillForm([...$firstForm, 'payment_date' => '2026-11-25', 'payment_amount' => $remaining])
        ->call('create')->assertHasNoFormErrors();
    $last = $invoice->payments()->where('payment_id', '!=', $first->getKey())->sole();
    expect($last->team_id)->toBe($team->getKey());
    Livewire::test(ListPayments::class)->callTableAction('postToLedger', $last)->assertHasNoActionErrors();
    $lastEntry = $last->fresh()->journalEntry;
    expect($lastEntry->posted_at->equalTo(now()))->toBeTrue()->and($invoice->fresh()->payment_status)->toBe('paid');
    foreach ([[$firstEntry, '2026-11-20', '39.27'], [$lastEntry, '2026-11-25', '75.56']] as [$journal, $date, $amount]) {
        expect($journal->isBalanced())->toBeTrue()->and($journal->entry_date->toDateString())->toBe($date)
            ->and($journal->lines()->where('account_id', $cash->getKey())->sole()->debit_amount)->toBe($amount)
            ->and($journal->lines()->where('account_id', $receivable->getKey())->sole()->credit_amount)->toBe($amount);
    }
    expect($invoice->fresh()->journalEntry->load('lines')->toArray())->toBe($originalInvoiceJournal)
        ->and(JournalEntry::count())->toBe(3)->and($cash->fresh()->balance)->toBe('114.83')->and($receivable->fresh()->balance)->toBe('0.00');
    $after = $book();
    expect(app(PaymentPostingService::class)->post($last)->getKey())->toBe($lastEntry->getKey())->and($book())->toBe($after);

    Sanctum::actingAs($owner->fresh(), ['general-ledger:read']);
    $endpoint = '/api/v1/general-ledger/controls?as_of=';
    foreach ([['2026-11-19', '114.83', '0.00'], ['2026-11-20', $remaining, '39.27'],
        ['2026-11-24', $remaining, '39.27'], ['2026-11-25', '0.00', '114.83']] as [$date, $ar, $cashBalance]) {
        $this->getJson($endpoint.$date)->assertOk()->assertJsonPath('receivables.ledger_balance', $ar)
            ->assertJsonPath('receivables.posted_source_balance', $ar)->assertJsonPath('receivables.variance', '0.00')
            ->assertJsonPath('cash_ledger_balance', $cashBalance)->assertJsonPath('balances_agree', true);
        $ledger = $trial($date);
        expect($ledger[$cash->getKey()]['debit'])->toBe($cashBalance)->and($ledger[$receivable->getKey()]['debit'])->toBe($ar);
    }
    $this->getJson($endpoint.'2026-11-31')->assertUnprocessable()->assertJsonValidationErrors('as_of');
    expect($book())->toBe($after);
});
