<?php

declare(strict_types=1);

use App\Filament\App\Resources\Invoices\Pages\ListInvoices;
use App\Models\Account;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\User;
use App\Services\InvoicePostingService;
use App\Services\TeamManagementService;
use App\Services\TenantProvisioningService;
use App\Support\BillDisplayCurrency;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

beforeEach(function (): void {
    Http::preventStrayRequests();
    $owner = User::factory()->create();
    $this->currencyWorkspace = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->actingAs($owner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($this->currencyWorkspace, isQuiet: true);
    $this->currencyCustomer = Customer::factory()->create(['team_id' => $this->currencyWorkspace->getKey()]);
});

it('uses workspace currency for an unposted synthetic invoice, and otherwise explicitly says it is unknown', function (?string $code, string $label): void {
    $this->currencyWorkspace->forceFill(['accounting_setup' => $code === null ? [] : ['currency' => $code]])->save();
    $invoice = Invoice::factory()->create([
        'team_id' => $this->currencyWorkspace->getKey(), 'customer_id' => $this->currencyCustomer->getKey(),
        'total_amount' => '47.25', 'payment_status' => 'failed',
    ]);
    $before = $invoice->fresh()->getRawOriginal();

    Livewire::test(ListInvoices::class)->assertCanSeeTableRecords([$invoice])->assertSee($label)->assertDontSee('USD 47.25');
    expect($invoice->fresh()->getRawOriginal())->toBe($before);
    Http::assertNothingSent();
})->with([['PKR', 'PKR 47.25'], [null, '47.25 (currency unknown)']]);

it('uses posted synthetic journal currency evidence instead of a later workspace default', function (bool $consistent, string $label): void {
    $team = $this->currencyWorkspace;
    app(TenantProvisioningService::class)->provisionChartOfAccounts($team);
    $eur = Currency::firstOrCreate(['code' => 'EUR'], ['name' => 'Euro synthetic reference', 'symbol' => '€']);
    $pkr = Currency::firstOrCreate(['code' => 'PKR'], ['name' => 'Pakistani Rupee synthetic reference', 'symbol' => 'Rs']);
    Account::where('team_id', $team->getKey())->where('account_number', 1100)->sole()->update(['currency_id' => $eur->getKey()]);
    Account::where('team_id', $team->getKey())->where('account_number', 4000)->sole()->update(['currency_id' => $consistent ? $eur->getKey() : $pkr->getKey()]);
    $invoice = Invoice::factory()->create([
        'team_id' => $team->getKey(), 'customer_id' => $this->currencyCustomer->getKey(),
        'total_amount' => '47.25', 'payment_status' => 'paid', 'invoice_date' => '2026-11-15',
    ]);
    $journal = app(InvoicePostingService::class)->post($invoice);
    $team->forceFill(['accounting_setup' => ['currency' => 'USD']])->save();
    $before = [$invoice->fresh()->getRawOriginal(), $journal->fresh()->getRawOriginal()];

    Livewire::test(ListInvoices::class)->assertCanSeeTableRecords([$invoice])->assertSee($label)->assertDontSee('USD 47.25');
    expect([$invoice->fresh()->getRawOriginal(), $journal->fresh()->getRawOriginal()])->toBe($before);
    Http::assertNothingSent();
})->with([[true, 'EUR 47.25'], [false, '47.25 (currency unknown)']]);

it('does not guess a currency for historical display data when a journal has no corroborating account or source description', function (string $missing): void {
    $team = $this->currencyWorkspace;
    $team->forceFill(['accounting_setup' => ['currency' => 'PKR']])->save();
    $invoice = Invoice::factory()->create([
        'team_id' => $team->getKey(), 'customer_id' => $this->currencyCustomer->getKey(),
        'total_amount' => '47.25',
    ])->refresh();
    $before = $invoice->getRawOriginal();

    // Only the presentation fixture is incomplete; an incomplete legacy
    // snapshot must not generate a new posted journal or change the stored invoice.
    $representation = $invoice->replicate()->forceFill(['id' => $invoice->getKey(), 'journal_entry_id' => 123]);
    $journal = new JournalEntry([
        'team_id' => $team->getKey(), 'memo' => $missing === 'description' ? 'Unrelated legacy memo' : 'Invoice '.$invoice->invoice_number,
        'reference_number' => (string) $invoice->getKey(),
    ]);
    $journal->forceFill(['is_posted' => true, 'team_id' => $team->getKey()]);
    $line = new JournalEntryLine(['debit_amount' => '47.25', 'credit_amount' => '0.00']);
    $line->setRelation('account', null);
    $journal->setRelation('lines', new Collection([$line]));
    $representation->setRelation('journalEntry', $journal);

    $currency = BillDisplayCurrency::forInvoice($representation);
    expect($currency)->toBeNull()
        ->and(BillDisplayCurrency::label('47.25', $currency))->toBe('47.25 (currency unknown)')
        ->and($invoice->fresh()->getRawOriginal())->toBe($before)
        ->and(JournalEntry::query()->count())->toBe(0);
    Http::assertNothingSent();
})->with(['description', 'account']);
