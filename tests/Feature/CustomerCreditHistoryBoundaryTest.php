<?php

declare(strict_types=1);

use App\Models\CreditMemo;
use App\Models\CreditMemoApplication;
use App\Models\CreditMemoItem;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\TaxRate;
use App\Models\Team;
use App\Models\User;
use App\Services\TeamManagementService;
use Illuminate\Support\Facades\Event;

beforeEach(function (): void {
    $this->creditHistoryOwner = User::factory()->create();
    app(TeamManagementService::class)->createPersonalTeamForUser($this->creditHistoryOwner);
    $this->creditHistoryOwner->refresh();
    $this->actingAs($this->creditHistoryOwner);
    $this->creditHistoryCustomer = Customer::factory()->create(['team_id' => $this->creditHistoryOwner->current_team_id]);
    $this->creditHistoryInvoice = Invoice::factory()->create(['team_id' => $this->creditHistoryOwner->current_team_id,
        'customer_id' => $this->creditHistoryCustomer->getKey(), 'total_amount' => '100.00']);
    $this->creditHistoryMemo = CreditMemo::create(['team_id' => $this->creditHistoryOwner->current_team_id,
        'customer_id' => $this->creditHistoryCustomer->getKey(), 'invoice_id' => $this->creditHistoryInvoice->getKey(),
        'credit_memo_date' => '2026-11-01', 'total_amount' => '100.00', 'status' => 'open']);
    $this->creditHistoryItem = $this->creditHistoryMemo->items()->create(['description' => 'Original owned credit',
        'quantity' => 1, 'unit_price' => '100.00']);
    $this->creditHistoryItem->refresh();
    $this->creditHistoryMemo->refresh();
    $this->creditHistoryApplication = $this->creditHistoryMemo->applyToInvoice($this->creditHistoryInvoice->getKey(), '40.00');
});

it('protects allocated header identity totals and state across all model persistence entry points', function (string $method, string $field): void {
    $memo = $this->creditHistoryMemo;
    $key = $memo->getKey();
    $snapshot = $memo->getRawOriginal();
    $memo->setAttribute($field, match ($field) {
        'total_amount' => '39.99', 'status' => 'void', 'deleted_at' => now(),
        'credit_memo_id', 'customer_id', 'team_id', 'invoice_id' => 999999,
    });
    expect(fn () => $memo->{$method}())->toThrow(DomainException::class)
        ->and(CreditMemo::findOrFail($key)->getRawOriginal())->toBe($snapshot)
        ->and(CreditMemoApplication::count())->toBe(1);
})->with(['save', 'saveQuietly', 'saveOrIgnore'])
    ->with(['total_amount', 'status', 'deleted_at', 'credit_memo_id', 'customer_id', 'team_id', 'invoice_id']);

it('rejects false applied and draft flags without changing the partial credit history', function (string $status): void {
    expect(fn () => $this->creditHistoryMemo->update(['status' => $status]))->toThrow(DomainException::class)
        ->and($this->creditHistoryMemo->fresh()->status)->toBe('open')
        ->and($this->creditHistoryMemo->fresh()->amount_applied)->toBe('40.00');
})->with(['applied', 'draft']);

it('rejects allocated memo deletion including quiet and force variants', function (string $method): void {
    expect($this->creditHistoryMemo->hasApplicationHistory())->toBeTrue();
    expect(fn () => $this->creditHistoryMemo->{$method}())->toThrow(DomainException::class)
        ->and($this->creditHistoryMemo->fresh()->deleted_at)->toBeNull()
        ->and(CreditMemoApplication::count())->toBe(1);
})->with(['delete', 'deleteQuietly', 'forceDelete', 'forceDeleteQuietly']);

it('derives applied summaries and keeps valid notes and stale total edits financially consistent', function (): void {
    $stale = $this->creditHistoryMemo->fresh();
    $this->creditHistoryItem->update(['unit_price' => '120.00']);
    $stale->fill(['notes' => 'Earlier screen, current credit', 'amount_applied' => '0.00'])->saveQuietly();
    expect($stale->fresh()->total_amount)->toBe('120.00')
        ->and($stale->fresh()->amount_applied)->toBe('40.00')
        ->and($stale->fresh()->notes)->toBe('Earlier screen, current credit')
        ->and($stale->amount_remaining)->toBe('80.00');
});

it('rolls line item changes back atomically when they reduce the credit below applied history', function (string $operation, bool $quiet): void {
    $key = $this->creditHistoryItem->getKey();
    $line = $this->creditHistoryItem->getRawOriginal();
    $memo = $this->creditHistoryMemo->getRawOriginal();
    $mutate = function () use ($operation, $quiet): void {
        if ($operation === 'delete') {
            $this->creditHistoryItem->{$quiet ? 'deleteQuietly' : 'delete'}();

            return;
        }
        $this->creditHistoryItem->setAttribute($operation === 'price' ? 'unit_price' : 'quantity', $operation === 'price' ? '39.99' : -1);
        $this->creditHistoryItem->{$quiet ? 'saveQuietly' : 'save'}();
    };
    expect($mutate)->toThrow(DomainException::class)
        ->and(CreditMemoItem::findOrFail($key)->getRawOriginal())->toBe($line)
        ->and($this->creditHistoryMemo->fresh()->getRawOriginal())->toBe($memo)
        ->and(CreditMemoApplication::sole()->amount_applied)->toBe('40.00');
})->with(['price', 'quantity', 'delete'])->with([false, true]);

it('bounds item insertions through normal quiet and insert ignore saves without leaving partial rows', function (string $method): void {
    $item = new CreditMemoItem(['credit_memo_id' => $this->creditHistoryMemo->getKey(), 'description' => 'Invalidating offset',
        'quantity' => -1, 'unit_price' => '200.00']);
    expect(fn () => $item->{$method}())->toThrow(DomainException::class)
        ->and(CreditMemoItem::count())->toBe(1)
        ->and($this->creditHistoryMemo->fresh()->total_amount)->toBe('100.00');
})->with(['save', 'saveQuietly', 'saveOrIgnore']);

it('supports zero price draft lines and valid item increases without changing the tax formula', function (): void {
    $zero = $this->creditHistoryMemo->items()->create(['description' => 'Supporting zero price line', 'quantity' => 1, 'unit_price' => '0.00']);
    expect($zero->amount)->toBe('0.00')->and($this->creditHistoryMemo->fresh()->total_amount)->toBe('100.00');
    $this->creditHistoryMemo->applyToInvoice($this->creditHistoryInvoice->getKey(), '60.00');
    expect($this->creditHistoryMemo->fresh()->status)->toBe('applied');
    $this->creditHistoryItem->update(['unit_price' => '120.00']);
    expect($this->creditHistoryMemo->fresh()->status)->toBe('open')
        ->and($this->creditHistoryMemo->fresh()->amount_applied)->toBe('100.00')
        ->and($this->creditHistoryMemo->fresh()->amount_remaining)->toBe('20.00');
});

it('does not let a cached item parent bypass the actual memo history cap', function (): void {
    $other = CreditMemo::create(['team_id' => $this->creditHistoryOwner->current_team_id,
        'customer_id' => $this->creditHistoryCustomer->getKey(), 'credit_memo_date' => '2026-11-01', 'total_amount' => '77.00']);
    $this->creditHistoryItem->setRelation('creditMemo', $other);
    $this->creditHistoryItem->unit_price = '39.99';
    expect(fn () => $this->creditHistoryItem->saveQuietly())->toThrow(DomainException::class)
        ->and($this->creditHistoryItem->fresh()->unit_price)->toBe('100.00')
        ->and($other->fresh()->total_amount)->toBe('77.00');
});

it('rejects line item reparenting and changed keys before any source history is rewritten', function (string $operation): void {
    $other = CreditMemo::create(['team_id' => $this->creditHistoryOwner->current_team_id,
        'customer_id' => $this->creditHistoryCustomer->getKey(), 'credit_memo_date' => '2026-11-01', 'total_amount' => '77.00']);
    $key = $this->creditHistoryItem->getKey();
    $operation === 'reparent'
        ? $this->creditHistoryItem->credit_memo_id = $other->getKey()
        : $this->creditHistoryItem->setAttribute('item_id', 999999);
    expect(fn () => $operation === 'delete' ? $this->creditHistoryItem->deleteQuietly() : $this->creditHistoryItem->saveQuietly())
        ->toThrow(DomainException::class)
        ->and(CreditMemoItem::findOrFail($key)->credit_memo_id)->toBe($this->creditHistoryMemo->getKey())
        ->and($this->creditHistoryMemo->fresh()->total_amount)->toBe('100.00')
        ->and($other->fresh()->total_amount)->toBe('77.00');
})->with(['reparent', 'key save', 'delete']);

it('preserves partial final application and deletion semantics for unposted customer credits', function (): void {
    $last = $this->creditHistoryMemo->applyToInvoice($this->creditHistoryInvoice->getKey(), '60.00');
    expect($this->creditHistoryMemo->amount_remaining)->toBe('0.00')
        ->and($this->creditHistoryMemo->is_fully_applied)->toBeTrue();
    $last->deleteQuietly();
    expect($this->creditHistoryMemo->fresh()->status)->toBe('open')
        ->and($this->creditHistoryMemo->fresh()->amount_remaining)->toBe('60.00');
    $this->creditHistoryApplication->delete();
    expect($this->creditHistoryMemo->fresh()->amount_applied)->toBe('0.00')
        ->and($this->creditHistoryMemo->fresh()->amount_remaining)->toBe('100.00');
});

it('recalculates direct application updates and deletes using current stored values', function (bool $quiet): void {
    $stale = $this->creditHistoryApplication->fresh();
    $this->creditHistoryApplication->amount_applied = '50.00';
    expect($this->creditHistoryApplication->{$quiet ? 'saveQuietly' : 'save'}())->toBeTrue()
        ->and($this->creditHistoryMemo->fresh()->amount_applied)->toBe('50.00')
        ->and($this->creditHistoryMemo->fresh()->amount_remaining)->toBe('50.00');
    expect($stale->{$quiet ? 'deleteQuietly' : 'delete'}())->toBeTrue()
        ->and($this->creditHistoryMemo->fresh()->amount_applied)->toBe('0.00')
        ->and($this->creditHistoryMemo->fresh()->status)->toBe('open');
})->with([false, true]);

it('rejects invalid applications through direct quiet and insert ignore writes atomically', function (string $method, string $amount): void {
    $application = new CreditMemoApplication(['credit_memo_id' => $this->creditHistoryMemo->getKey(),
        'invoice_id' => $this->creditHistoryInvoice->getKey(), 'application_date' => '2026-11-01', 'amount_applied' => $amount]);
    expect(fn () => $application->{$method}())->toThrow(DomainException::class)
        ->and(CreditMemoApplication::count())->toBe(1)
        ->and($this->creditHistoryMemo->fresh()->amount_applied)->toBe('40.00');
})->with(['save', 'saveQuietly', 'saveOrIgnore'])->with(['-1.00', '60.01', '1.001']);

it('rejects foreign application ownership and fixed parent reassignments', function (string $operation): void {
    $customer = Customer::factory()->create(['team_id' => $this->creditHistoryOwner->current_team_id]);
    $invoice = Invoice::factory()->create(['team_id' => $this->creditHistoryOwner->current_team_id, 'customer_id' => $customer->getKey()]);
    if ($operation === 'create') {
        $mutate = fn () => CreditMemoApplication::create(['credit_memo_id' => $this->creditHistoryMemo->getKey(),
            'invoice_id' => $invoice->getKey(), 'application_date' => '2026-11-01', 'amount_applied' => '10.00']);
    } else {
        $this->creditHistoryApplication->invoice_id = $invoice->getKey();
        $mutate = fn () => $this->creditHistoryApplication->saveQuietly();
    }
    expect($mutate)->toThrow(DomainException::class)
        ->and(CreditMemoApplication::count())->toBe(1)
        ->and($this->creditHistoryMemo->fresh()->amount_applied)->toBe('40.00');
})->with(['create', 'reparent']);

it('fails closed on divergent stored applied summaries instead of silently discarding history', function (string $operation): void {
    CreditMemo::query()->whereKey($this->creditHistoryMemo->getKey())->update(['amount_applied' => '60.00']);
    $this->creditHistoryMemo->notes = 'A stale screen';
    $mutate = $operation === 'header'
        ? fn () => $this->creditHistoryMemo->saveQuietly()
        : fn () => $this->creditHistoryMemo->applyToInvoice($this->creditHistoryInvoice->getKey(), '10.00');
    expect($mutate)->toThrow(DomainException::class, 'history does not match')
        ->and($this->creditHistoryMemo->fresh()->amount_applied)->toBe('60.00')
        ->and(CreditMemoApplication::count())->toBe(1);
})->with(['header', 'application']);

it('uses current persisted ownership when related customer or invoice state changed', function (string $related): void {
    $owner = User::factory()->create();
    $team = Team::forceCreate(['user_id' => $owner->id, 'name' => 'Other credit history team', 'personal_team' => false]);
    $this->creditHistoryMemo->load(['customer', 'invoice']);
    $related === 'customer'
        ? Customer::query()->whereKey($this->creditHistoryCustomer->getKey())->update(['team_id' => $team->id])
        : Invoice::query()->whereKey($this->creditHistoryInvoice->getKey())->update(['team_id' => $team->id]);
    $this->creditHistoryMemo->notes = 'Cached related ownership';
    expect(fn () => $this->creditHistoryMemo->saveQuietly())->toThrow(DomainException::class)
        ->and($this->creditHistoryMemo->fresh()->notes)->toBeNull();
})->with(['customer', 'invoice']);

it('rejects stale header parent links after another writer changes the persisted record', function (string $field): void {
    $replacement = $field === 'customer_id'
        ? Customer::factory()->create(['team_id' => $this->creditHistoryOwner->current_team_id])->getKey()
        : Invoice::factory()->create(['team_id' => $this->creditHistoryOwner->current_team_id,
            'customer_id' => $this->creditHistoryCustomer->getKey()])->getKey();
    CreditMemo::query()->whereKey($this->creditHistoryMemo->getKey())->update([$field => $replacement]);
    $snapshot = $this->creditHistoryMemo->fresh()->getRawOriginal();
    $this->creditHistoryMemo->notes = 'Old parent selection';
    expect(fn () => $this->creditHistoryMemo->saveQuietly())->toThrow(DomainException::class, 'reload stale linkage')
        ->and($this->creditHistoryMemo->fresh()->getRawOriginal())->toBe($snapshot);
})->with(['customer_id', 'invoice_id']);

it('allows persisted accounting members to maintain unposted credit history', function (string $role): void {
    $member = User::factory()->create();
    Team::findOrFail($this->creditHistoryOwner->current_team_id)->users()->attach($member, ['role' => $role]);
    $member->forceFill(['current_team_id' => $this->creditHistoryOwner->current_team_id])->save();
    $this->actingAs($member);
    $this->creditHistoryMemo->update(['notes' => 'Reviewed by accounting member']);
    $this->creditHistoryItem->update(['unit_price' => '120.00']);
    $this->creditHistoryApplication->update(['amount_applied' => '50.00']);
    expect($this->creditHistoryMemo->fresh()->amount_applied)->toBe('50.00')
        ->and($this->creditHistoryMemo->fresh()->total_amount)->toBe('120.00');
})->with(['admin', 'accountant']);

it('rechecks revoked accounting authority before header item or application mutations', function (): void {
    $member = User::factory()->create();
    $team = Team::findOrFail($this->creditHistoryOwner->current_team_id);
    $team->users()->attach($member, ['role' => 'accountant']);
    $member->forceFill(['current_team_id' => $team->id])->save();
    $member->load(['currentTeam', 'teams']);
    $this->actingAs($member);
    $team->users()->updateExistingPivot($member->getKey(), ['role' => 'viewer']);
    expect(fn () => $this->creditHistoryMemo->update(['notes' => 'Revoked writer']))->toThrow(DomainException::class)
        ->and(fn () => $this->creditHistoryItem->update(['unit_price' => '120.00']))->toThrow(DomainException::class)
        ->and(fn () => $this->creditHistoryApplication->deleteQuietly())->toThrow(DomainException::class)
        ->and($this->creditHistoryMemo->fresh()->amount_applied)->toBe('40.00')
        ->and($this->creditHistoryItem->fresh()->unit_price)->toBe('100.00');
});

it('blocks customer hard cascades through owned memos and independently through owned invoices', function (string $method, string $link): void {
    $customer = $this->creditHistoryCustomer;
    if ($link === 'invoice') {
        $customer = Customer::factory()->create(['team_id' => $this->creditHistoryOwner->current_team_id]);
        // Represent divergent legacy parent ownership without rewriting application rows.
        Invoice::query()->whereKey($this->creditHistoryInvoice->getKey())->update(['customer_id' => $customer->getKey()]);
    }
    expect($customer->hasCreditApplicationHistory())->toBeTrue();
    expect(fn () => $customer->{$method}())->toThrow(DomainException::class)
        ->and($customer->fresh())->not->toBeNull()
        ->and($this->creditHistoryMemo->fresh())->not->toBeNull()
        ->and(CreditMemoApplication::count())->toBe(1);
})->with(['delete', 'deleteQuietly'])->with(['memo', 'invoice']);

it('uses the original customer key when a caller forges a different deletion identity', function (): void {
    $key = $this->creditHistoryCustomer->getKey();
    $other = Customer::factory()->create(['team_id' => $this->creditHistoryOwner->current_team_id]);
    $this->creditHistoryCustomer->setAttribute('id', $other->getKey());
    expect(fn () => $this->creditHistoryCustomer->deleteQuietly())->toThrow(DomainException::class)
        ->and(Customer::find($key))->not->toBeNull()->and($other->fresh())->not->toBeNull();
});

it('allows ordinary contact edits and deletion of an unallocated customer', function (): void {
    expect($this->creditHistoryCustomer->update(['customer_name' => 'Reviewed contact']))->toBeTrue();
    $other = Customer::factory()->create(['team_id' => $this->creditHistoryOwner->current_team_id]);
    CreditMemo::create(['team_id' => $this->creditHistoryOwner->current_team_id,
        'customer_id' => $other->getKey(), 'credit_memo_date' => '2026-11-01', 'total_amount' => '0.00']);
    expect($other->hasCreditApplicationHistory())->toBeFalse()->and($other->deleteQuietly())->toBeTrue()
        ->and($this->creditHistoryCustomer->fresh()->customer_name)->toBe('Reviewed contact');
});

it('creates an omitted-total draft before its real line items are saved', function (): void {
    $draft = CreditMemo::create(['team_id' => $this->creditHistoryOwner->current_team_id,
        'customer_id' => $this->creditHistoryCustomer->getKey(), 'credit_memo_date' => '2026-11-01']);
    $draft->refresh();
    expect($draft->status)->toBe('draft')->and($draft->subtotal_amount)->toBe('0.00')
        ->and($draft->tax_amount)->toBe('0.00')->and($draft->total_amount)->toBe('0.00')
        ->and($draft->amount_applied)->toBe('0.00');
    $draft->items()->create(['description' => 'Actual first draft line', 'quantity' => 1, 'unit_price' => '12.34']);
    expect($draft->fresh()->total_amount)->toBe('12.34')->and($draft->fresh()->status)->toBe('draft');
});

it('rolls item and application writes back when their memo summary save is cancelled', function (string $operation): void {
    $dispatcher = CreditMemo::getEventDispatcher();
    $isolated = clone $dispatcher;
    $key = $this->creditHistoryMemo->getKey();
    $isolated->listen('eloquent.saving: '.CreditMemo::class, static function (CreditMemo $memo) use ($key): ?bool {
        return $memo->getKey() === $key && $memo->isDirty(['total_amount', 'amount_applied']) ? false : null;
    });
    CreditMemo::setEventDispatcher($isolated);
    try {
        $mutate = $operation === 'item'
            ? fn () => $this->creditHistoryItem->fill(['unit_price' => '120.00'])->save()
            : fn () => $this->creditHistoryMemo->applyToInvoice($this->creditHistoryInvoice->getKey(), '10.00');
        expect($mutate)->toThrow(DomainException::class)
            ->and($this->creditHistoryItem->fresh()->unit_price)->toBe('100.00')
            ->and(CreditMemoApplication::count())->toBe(1)
            ->and($this->creditHistoryMemo->fresh()->total_amount)->toBe('100.00')
            ->and($this->creditHistoryMemo->fresh()->amount_applied)->toBe('40.00');
    } finally {
        CreditMemo::setEventDispatcher($dispatcher);
    }
})->with(['item', 'application']);

it('does not allow a membership outside its effective window to change a customer credit history', function (string $window): void {
    $team = Team::findOrFail($this->creditHistoryOwner->current_team_id);
    $member = User::factory()->create(['current_team_id' => $team->getKey()]);
    $team->users()->attach($member, [
        'role' => 'accountant',
        'status' => $window === 'inactive' ? 'inactive' : 'active',
        'effective_from' => $window === 'future' ? now()->addDay() : now()->subDay(),
        'effective_until' => $window === 'expired' ? now() : now()->addDay(),
    ]);
    $this->actingAs($member->fresh());
    if ($window === 'active') {
        $this->creditHistoryMemo->applyToInvoice($this->creditHistoryInvoice->getKey(), '10.00');
        expect($this->creditHistoryMemo->fresh()->amount_applied)->toBe('50.00');
        $this->travel(2)->days();
    }
    expect(fn () => $this->creditHistoryMemo->applyToInvoice($this->creditHistoryInvoice->getKey(), '10.00'))
        ->toThrow(DomainException::class, 'current accounting team role')
        ->and($this->creditHistoryMemo->fresh()->amount_applied)->toBe($window === 'active' ? '50.00' : '40.00')
        ->and($this->creditHistoryMemo->applications()->count())->toBe($window === 'active' ? 2 : 1);
})->with(['active', 'inactive', 'future', 'expired']);

it('preserves customer credit when its workspace is inactive even for the owner', function (): void {
    Team::findOrFail($this->creditHistoryOwner->current_team_id)->forceFill(['status' => 'inactive'])->save();
    expect(fn () => $this->creditHistoryMemo->applyToInvoice($this->creditHistoryInvoice->getKey(), '5.00'))
        ->toThrow(DomainException::class, 'persisted selected team')
        ->and($this->creditHistoryMemo->fresh()->amount_applied)->toBe('40.00')
        ->and($this->creditHistoryMemo->applications()->count())->toBe(1);
});

it('does not allocate an unsaved customer credit or one without a live parent', function (): void {
    $invoiceId = $this->creditHistoryInvoice->getKey();
    $missing = $this->creditHistoryMemo->getKey() + 50000;
    $draft = new CreditMemo();
    expect(fn () => $draft->applyToInvoice($invoiceId, '8.20'))->toThrow(DomainException::class, 'unchanged persisted memo identity');
    $item = new CreditMemoItem(['credit_memo_id' => $missing, 'quantity' => 1, 'unit_price' => '4.10']);
    $application = new CreditMemoApplication([
        'credit_memo_id' => $missing, 'invoice_id' => $invoiceId, 'amount_applied' => '4.10',
        'application_date' => '2026-11-01',
    ]);
    expect($item->delete())->toBeNull()->and($application->delete())->toBeNull()
        ->and(fn () => $item->save())->toThrow(DomainException::class, 'active credit memo')
        ->and(fn () => $application->save())->toThrow(DomainException::class, 'active credit memo')
        ->and($this->creditHistoryMemo->fresh()->amount_applied)->toBe('40.00')
        ->and(CreditMemoApplication::count())->toBe(1);
});

it('keeps the existing applied amount when persistence declines a subsequent allocation', function (): void {
    $memo = $this->creditHistoryMemo;
    $invoiceId = $this->creditHistoryInvoice->getKey();
    Event::listen(
        'eloquent.creating: '.CreditMemoApplication::class,
        fn (CreditMemoApplication $new): ?bool => (string) $new->credit_memo_id === (string) $memo->getKey() ? false : null,
    );
    expect(fn () => $memo->applyToInvoice($invoiceId, '10.00'))->toThrow(DomainException::class, 'could not be persisted')
        ->and($memo->fresh()->amount_applied)->toBe('40.00')
        ->and($memo->fresh()->amount_remaining)->toBe('60.00')
        ->and(CreditMemoApplication::count())->toBe(1);
});

it('does not create a new allocation against a void unused credit memo', function (): void {
    $memo = CreditMemo::create([
        'team_id' => $this->creditHistoryOwner->current_team_id,
        'customer_id' => $this->creditHistoryCustomer->getKey(),
        'credit_memo_date' => '2026-11-01', 'total_amount' => '9.00', 'status' => 'open',
    ]);
    $memo->markAsVoid();
    expect(fn () => $memo->applyToInvoice($this->creditHistoryInvoice->getKey(), '5.00'))
        ->toThrow(DomainException::class, 'open or applied credit memo')
        ->and($memo->fresh()->status)->toBe('void')
        ->and($memo->fresh()->amount_applied)->toBe('0.00')
        ->and(CreditMemoApplication::count())->toBe(1);
});

it('records a synthetic compound credit calculation using only active ordinary rates from its own workspace', function (): void {
    $teamId = $this->creditHistoryOwner->current_team_id;
    $another = app(TeamManagementService::class)->createPersonalTeamForUser(User::factory()->create());
    TaxRate::factory()->create(['team_id' => $teamId, 'rate' => '10.00', 'is_active' => true, 'is_compound' => false]);
    TaxRate::factory()->create(['team_id' => $teamId, 'rate' => '80.00', 'is_active' => false, 'is_compound' => false]);
    TaxRate::factory()->create(['team_id' => $another->getKey(), 'rate' => '90.00', 'is_active' => true, 'is_compound' => false]);
    $rate = TaxRate::factory()->create(['team_id' => $teamId, 'rate' => '5.00', 'is_active' => true, 'is_compound' => true]);
    $draft = new CreditMemo([
        'team_id' => $teamId, 'customer_id' => $this->creditHistoryCustomer->getKey(),
        'credit_memo_date' => '2026-12-12', 'tax_rate_id' => $rate->getKey(), 'total_amount' => '0.00',
    ]);
    expect($draft->saveOrIgnore())->toBeTrue();
    $draft->items()->create(['description' => 'Synthetic configured rate check', 'quantity' => 1, 'unit_price' => '100.00']);
    expect($draft->fresh()->subtotal_amount)->toBe('100.00')
        ->and($draft->fresh()->tax_amount)->toBe('5.50')
        ->and($draft->fresh()->total_amount)->toBe('105.50')
        ->and($draft->applicationTotal())->toBe('0.00');
});

it('recalculates a stored customer credit in local maintenance without a browser identity', function (): void {
    auth()->forgetGuards();
    expect(auth()->check())->toBeFalse()->and(request()->route())->toBeNull();
    $this->creditHistoryItem->update(['unit_price' => '104.01']);
    $memo = $this->creditHistoryMemo->fresh();
    expect($memo->total_amount)->toBe('104.01')
        ->and($memo->amount_applied)->toBe('40.00')
        ->and($memo->amount_remaining)->toBe('64.01')
        ->and(CreditMemoApplication::count())->toBe(1);
});
