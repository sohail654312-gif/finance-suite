<?php

declare(strict_types=1);

use App\Filament\App\Resources\InventoryItems\Pages\ListInventoryItems;
use App\Filament\App\Resources\JournalEntries\Pages\ListJournalEntries;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Currency;
use App\Models\InventoryCostLayer;
use App\Models\InventoryItem;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\FinancialStatementService;
use App\Services\GeneralLedgerService;
use App\Services\InventoryService;
use App\Services\TeamManagementService;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

it('keeps a prepared COGS draft and stock stable on closed-period refusal and posts the same draft once in an open fixture', function (): void {
    Http::preventStrayRequests();
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->actingAs($owner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($team);
    $this->travelTo(Carbon::parse('2026-11-27 10:00:00'));

    $currency = Currency::query()->firstOrCreate(['code' => 'PKR'], ['name' => 'Pakistani rupee', 'symbol' => 'Rs']);
    $account = fn (string $type, string $normal): Account => Account::factory()->create([
        'team_id' => $team->getKey(), 'account_type' => $type, 'normal_balance' => $normal,
        'balance' => '0.00', 'currency_id' => $currency->getKey(),
    ]);
    $asset = $account('asset', 'debit');
    $expense = $account('expense', 'debit');
    $equity = $account('equity', 'credit');
    $item = InventoryItem::factory()->create([
        'team_id' => $team->getKey(), 'account_id' => $asset->getKey(), 'current_quantity' => 0, 'valuation_method' => 'fifo',
    ]);

    Livewire::test(ListInventoryItems::class)->callTableAction('recordPurchase', $item, data: [
        'quantity' => 3, 'unit_cost' => '7.23',
    ])->assertNotified('Purchase recorded');
    $opening = JournalEntry::factory()->create([
        'team_id' => $team->getKey(), 'user_id' => $owner->getKey(), 'entry_type' => 'general',
        'entry_date' => now()->toDateString(), 'memo' => 'Synthetic inventory opening',
    ]);
    $opening->lines()->createMany([
        ['account_id' => $asset->getKey(), 'debit_amount' => '21.69', 'credit_amount' => '0.00'],
        ['account_id' => $equity->getKey(), 'debit_amount' => '0.00', 'credit_amount' => '21.69'],
    ]);
    $opening->post();
    $openingEvidence = $opening->fresh()->load('lines')->toArray();

    $this->travelTo(Carbon::parse('2026-11-28 10:00:00'));
    Livewire::test(ListInventoryItems::class)->callTableAction('recordSale', $item->fresh(), data: [
        'quantity' => 2, 'cogs_account_id' => $expense->getKey(),
    ])->assertHasNoActionErrors()->assertNotified('Sale recorded');
    $draft = JournalEntry::query()->where('team_id', $team->getKey())->where('is_posted', false)->sole();
    $layer = InventoryCostLayer::query()->where('inventory_item_id', $item->getKey())->sole();
    $stock = fn (): array => [$item->fresh()->getRawOriginal(), $layer->fresh()->getRawOriginal()];
    $audit = fn (): array => AuditLog::query()->orderBy('id')->get()->map->getRawOriginal()->all();
    $balances = fn (): array => [$asset->fresh()->balance, $expense->fresh()->balance, $equity->fresh()->balance];
    $trial = fn (): array => app(GeneralLedgerService::class)->getTrialBalance('2026-11-28')->keyBy('account_id')->all();
    $profit = fn (): array => Arr::only(app(FinancialStatementService::class)
        ->profitAndLoss(Carbon::parse('2026-11-01'), Carbon::parse('2026-11-28')), ['gross_profit', 'net_income']);

    $prepared = $draft->fresh()->load('lines')->toArray();
    $stockAfterSale = $stock();
    $auditBefore = $audit();
    $trialBefore = $trial();
    $profitBefore = $profit();
    expect($draft->entry_date->toDateString())->toBe('2026-11-28')->and($draft->posted_at)->toBeNull()
        ->and($draft->isBalanced())->toBeTrue()->and($item->fresh()->current_quantity)->toBe(1)
        ->and($layer->fresh()->quantity)->toBe(1)->and($balances())->toBe(['21.69', '0.00', '21.69'])
        ->and($trialBefore[$asset->getKey()]['debit'])->toBe('21.69')
        ->and($trialBefore[$expense->getKey()]['debit'])->toBe('0.00');

    // The native cutoff has no operator transition. Seed the existing lock state in this disposable fixture.
    $team->forceFill(['books_locked_before' => '2026-11-29'])->save();
    Livewire::test(ListJournalEntries::class)->callTableAction('post', $draft)
        ->assertNotified(Notification::make()->title('Error posting journal entry')
            ->body('Cannot save journal entry dated 2026-11-28: the books are closed before 2026-11-29.')->danger());
    expect($draft->fresh()->load('lines')->toArray())->toBe($prepared)
        ->and($stock())->toBe($stockAfterSale)->and($balances())->toBe(['21.69', '0.00', '21.69'])
        ->and($trial())->toBe($trialBefore)->and($profit())->toBe($profitBefore)->and($audit())->toBe($auditBefore)
        ->and(JournalEntry::count())->toBe(2);

    // Restore the open fixture to exercise retry. This is not a native reopen action.
    $team->forceFill(['books_locked_before' => null])->save();
    Livewire::test(ListJournalEntries::class)->callTableAction('post', $draft->fresh())
        ->assertNotified('Journal entry posted successfully');
    $posted = $draft->fresh();
    $postedEvidence = $posted->load('lines')->toArray();
    expect($posted->is_posted)->toBeTrue()->and($posted->posted_at->equalTo(now()))->toBeTrue()
        ->and($posted->user_id)->toBe($owner->getKey())->and($posted->entry_date->toDateString())->toBe('2026-11-28')
        ->and($posted->lines()->where('account_id', $expense->getKey())->sole()->debit_amount)->toBe('14.46')
        ->and($posted->lines()->where('account_id', $asset->getKey())->sole()->credit_amount)->toBe('14.46');

    $stockValue = number_format((float) app(InventoryService::class)->getInventoryReport()->sole()['total_value'], 2, '.', '');
    $trialAfter = $trial();
    expect($balances())->toBe(['7.23', '14.46', '21.69'])
        ->and($trialAfter[$asset->getKey()]['debit'])->toBe('7.23')
        ->and($trialAfter[$expense->getKey()]['debit'])->toBe('14.46')
        ->and($trialAfter[$equity->getKey()]['credit'])->toBe('21.69')
        ->and(bcsub($trialAfter[$asset->getKey()]['debit'], $stockValue, 2))->toBe('0.00')
        ->and($profit()['net_income'])->toBe('-14.46');

    Livewire::test(ListJournalEntries::class)->assertTableActionHidden('post', $posted);
    expect(fn () => $draft->post())->toThrow(DomainException::class, 'Journal entry is already posted.');
    expect($draft->fresh()->load('lines')->toArray())->toBe($postedEvidence)
        ->and($opening->fresh()->load('lines')->toArray())->toBe($openingEvidence)
        ->and($stock())->toBe($stockAfterSale)->and($audit())->toBe($auditBefore)
        ->and(JournalEntry::where('is_posted', true)->count())->toBe(2);
});
