<?php

declare(strict_types=1);

use App\Models\Account;
use App\Models\Budget;
use App\Models\InventoryItem;
use App\Models\JournalEntry;
use App\Models\Transaction;
use App\Models\User;
use App\Services\BudgetService;
use App\Services\TeamManagementService;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Http::preventStrayRequests();
    $owner = User::factory()->create();
    $this->recordTeam = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->actingAs($owner->fresh());
});

it('uses the signed quantities of two distinct local legacy inventory movements without recalculating dates or posting a journal', function (): void {
    $scope = ['team_id' => $this->recordTeam->getKey()];
    $item = InventoryItem::factory()->create($scope + ['current_quantity' => 12]);
    foreach (['purchase' => 17, 'sale' => 12] as $type => $expected) {
        $transaction = Transaction::factory()->create($scope + [
            'transaction_type' => $type, 'transaction_date' => '2026-12-16', 'amount' => '10.05',
        ])->refresh();
        $link = $transaction->inventoryTransactions()->forceCreate($scope + [
            'inventory_item_id' => $item->getKey(), 'quantity' => 5, 'unit_price' => '2.01', 'transaction_type' => $type,
        ])->refresh();
        $before = [$transaction->getRawOriginal(), $link->getRawOriginal()];
        $transaction->updateInventory();

        expect($item->fresh()->current_quantity)->toBe($expected)
            ->and([$transaction->fresh()->getRawOriginal(), $link->fresh()->getRawOriginal()])->toBe($before);
    }
    expect(JournalEntry::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('keeps a readable budget at zero actuals when its associated chart metadata is unavailable in a projection', function (): void {
    $scope = ['team_id' => $this->recordTeam->getKey()];
    $account = Account::factory()->create($scope + ['account_type' => 'expense', 'normal_balance' => 'debit']);
    $budget = Budget::forceCreate($scope + [
        'account_id' => $account->getKey(), 'start_date' => '2026-11-01', 'end_date' => '2026-12-31',
        'planned_amount' => '90.00', 'description' => 'Synthetic planned cost',
    ])->refresh();
    $before = $budget->getRawOriginal();
    $events = Budget::getEventDispatcher();
    Budget::setEventDispatcher(clone $events);
    try {
        Budget::retrieved(static function (Budget $model): void {
            // The source row remains; only this projection lacks its related chart account.
            $model->setRelation('account', null);
        });
        $summary = app(BudgetService::class)->getBudgetComparison('2026-11-01', '2026-12-31')->sole();
    } finally {
        Budget::setEventDispatcher($events);
    }

    expect($summary['account_name'])->toBe('Unknown')
        ->and($summary['actual_amount'])->toBe(0)
        ->and($summary['planned_amount'])->toBe('90.00')
        ->and($budget->fresh()->getRawOriginal())->toBe($before);
    Http::assertNothingSent();
});
