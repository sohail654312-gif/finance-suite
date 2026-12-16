<?php

declare(strict_types=1);

use App\Filament\App\Resources\VendorCredits\Pages\ListVendorCredits;
use App\Models\Bill;
use App\Models\JournalEntry;
use App\Models\Team;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorCredit;
use App\Models\VendorCreditApplication;
use App\Services\TeamManagementService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

function creditBoundaryOwner(): User
{
    $user = User::factory()->create();
    app(TeamManagementService::class)->createPersonalTeamForUser($user);

    return $user->refresh();
}

function creditBoundaryCredit(Vendor $vendor, string $total = '100.00'): VendorCredit
{
    return VendorCredit::create([
        'team_id' => $vendor->team_id, 'vendor_id' => $vendor->vendor_id,
        'credit_date' => '2026-11-01', 'total_amount' => $total,
    ]);
}

beforeEach(function (): void {
    $this->creditActor = creditBoundaryOwner();
    $this->actingAs($this->creditActor);
    $this->creditVendor = Vendor::factory()->create(['team_id' => $this->creditActor->current_team_id]);
    $this->credit = creditBoundaryCredit($this->creditVendor);
    $this->creditBill = Bill::factory()->create([
        'team_id' => $this->creditActor->current_team_id, 'vendor_id' => $this->creditVendor->vendor_id,
        'total_amount' => '100.00', 'amount_paid' => '0.00', 'status' => 'open',
        'payment_status' => 'unpaid', 'due_date' => '2026-12-01',
    ]);
});

it('allocates exact partial and final cents and derives balances from rows', function (): void {
    $this->credit->applyToBill($this->creditBill->bill_id, '40.01');
    expect($this->credit->amount_applied)->toBe('40.01')
        ->and($this->credit->amount_remaining)->toBe('59.99')
        ->and($this->credit->status)->toBe('partial');
    $this->credit->applyToBill($this->creditBill->bill_id, '59.99');
    expect($this->credit->amount_applied)->toBe('100.00')
        ->and($this->credit->amount_remaining)->toBe('0.00')
        ->and($this->credit->status)->toBe('applied')
        ->and($this->credit->applications()->count())->toBe(2);
});

it('rejects raw invalid application amounts before decimal casts can round them', function (mixed $amount): void {
    $application = new VendorCreditApplication([
        'vendor_credit_id' => $this->credit->getKey(), 'bill_id' => $this->creditBill->getKey(),
        'amount_applied' => $amount, 'application_date' => '2026-11-01',
    ]);
    expect(fn () => $application->save())->toThrow(DomainException::class);
    expect(VendorCreditApplication::count())->toBe(0)
        ->and($this->credit->fresh()->amount_remaining)->toBe('100.00');
})->with([
    'negative' => ['-10.00'], 'zero' => ['0.00'], 'rounded to zero' => ['0.001'],
    'extra precision' => ['10.009'], 'exponent' => ['1e1'], 'plus' => ['+10'],
    'whitespace' => [' 10'], 'leading zeros' => ['010.00'], 'comma' => ['1,000.00'],
    'overflow' => ['10000000000000.00'], 'boolean' => [true], 'null' => [null],
    'nonfinite' => [INF], 'float extra precision' => [1.234],
]);

it('validates direct quiet and insert-or-ignore creation as strictly as the action', function (string $method): void {
    $application = new VendorCreditApplication([
        'vendor_credit_id' => $this->credit->getKey(), 'bill_id' => $this->creditBill->getKey(),
        'amount_applied' => '-1.00', 'application_date' => '2026-11-01',
    ]);
    expect(fn () => $application->{$method}())->toThrow(DomainException::class);
    expect(VendorCreditApplication::count())->toBe(0);
})->with(['saveQuietly', 'saveOrIgnore']);

it('derives headers even when direct applications are inserted quietly', function (string $method): void {
    $application = new VendorCreditApplication([
        'vendor_credit_id' => $this->credit->getKey(), 'bill_id' => $this->creditBill->getKey(),
        'amount_applied' => '12.34', 'application_date' => '2026-11-01',
    ]);
    expect($application->{$method}())->toBeTrue();
    expect($this->credit->fresh()->amount_applied)->toBe('12.34')
        ->and($this->credit->fresh()->amount_remaining)->toBe('87.66')
        ->and($this->credit->fresh()->status)->toBe('partial');
})->with(['save', 'saveQuietly', 'saveOrIgnore']);

it('rejects stale instance overapplication and retains the first committed allocation', function (): void {
    $this->creditBill->update(['total_amount' => '300.00']);
    $stale = VendorCredit::findOrFail($this->credit->getKey());
    $this->credit->applyToBill($this->creditBill->bill_id, '80.00');
    expect(fn () => $stale->applyToBill($this->creditBill->bill_id, '80.00'))->toThrow(DomainException::class);
    expect(VendorCreditApplication::count())->toBe(1)
        ->and($this->credit->fresh()->amount_applied)->toBe('80.00')
        ->and($this->credit->fresh()->amount_remaining)->toBe('20.00');
});

it('bounds all credits against the bill unpaid amount including existing allocations', function (): void {
    $this->creditBill->update(['amount_paid' => '40.00', 'payment_status' => 'partial']);
    $otherCredit = creditBoundaryCredit($this->creditVendor);
    $this->credit->applyToBill($this->creditBill->bill_id, '40.01');
    expect(fn () => $otherCredit->applyToBill($this->creditBill->bill_id, '20.00'))->toThrow(DomainException::class);
    $otherCredit->applyToBill($this->creditBill->bill_id, '19.99');
    expect(VendorCreditApplication::count())->toBe(2)
        ->and($otherCredit->amount_applied)->toBe('19.99');
});

it('rejects foreign vendor team and missing bill linkage before any application is saved', function (string $scenario): void {
    $otherOwner = creditBoundaryOwner();
    if ($scenario === 'vendor') {
        $this->creditBill->update(['vendor_id' => Vendor::factory()->create(['team_id' => $this->creditActor->current_team_id])->vendor_id]);
    } elseif ($scenario === 'bill team') {
        $this->creditBill->update(['team_id' => $otherOwner->current_team_id]);
    } elseif ($scenario === 'vendor team') {
        $this->creditVendor->update(['team_id' => $otherOwner->current_team_id]);
    }
    $billId = $scenario === 'missing bill' ? 999999 : $this->creditBill->bill_id;
    expect(fn () => $this->credit->applyToBill($billId, '10.00'))->toThrow(DomainException::class);
    expect(VendorCreditApplication::count())->toBe(0)
        ->and($this->credit->fresh()->amount_remaining)->toBe('100.00');
})->with(['vendor', 'bill team', 'vendor team', 'missing bill']);

it('rejects void credits and draft void or paid bills', function (string $scenario): void {
    if ($scenario === 'void credit') {
        $this->credit->void();
    } elseif ($scenario === 'paid bill') {
        $this->creditBill->update(['payment_status' => 'paid', 'amount_paid' => '100.00']);
    } else {
        $this->creditBill->update(['status' => $scenario]);
    }
    expect(fn () => $this->credit->applyToBill($this->creditBill->bill_id, '10.00'))->toThrow(DomainException::class);
    expect(VendorCreditApplication::count())->toBe(0);
})->with(['void credit', 'draft', 'void', 'paid bill']);

it('makes persisted application mutations and deletion immutable including quiet paths', function (string $method): void {
    $this->credit->applyToBill($this->creditBill->bill_id, '20.00');
    $application = $this->credit->applications()->sole();
    $application->amount_applied = '1.00';
    expect(fn () => $application->{$method}())->toThrow(DomainException::class);
    expect($application->fresh()->amount_applied)->toBe('20.00')
        ->and($this->credit->fresh()->amount_applied)->toBe('20.00')
        ->and(VendorCreditApplication::count())->toBe(1);
})->with(['save', 'saveQuietly', 'saveOrIgnore', 'delete', 'deleteQuietly']);

it('prevents reparenting an application while preserving both headers', function (): void {
    $otherCredit = creditBoundaryCredit($this->creditVendor);
    $this->credit->applyToBill($this->creditBill->bill_id, '20.00');
    $application = $this->credit->applications()->sole();
    $application->vendor_credit_id = $otherCredit->getKey();
    expect(fn () => $application->saveQuietly())->toThrow(DomainException::class);
    expect($application->fresh()->vendor_credit_id)->toBe($this->credit->getKey())
        ->and($otherCredit->fresh()->amount_applied)->toBe('0.00');
});

it('derives applied remaining and status instead of trusting caller aggregate fields', function (): void {
    $this->credit->applyToBill($this->creditBill->bill_id, '20.00');
    $this->credit->fill(['amount_applied' => '0.00', 'amount_remaining' => '999.99', 'status' => 'applied'])->saveQuietly();
    expect($this->credit->fresh()->amount_applied)->toBe('20.00')
        ->and($this->credit->fresh()->amount_remaining)->toBe('80.00')
        ->and($this->credit->fresh()->status)->toBe('partial');
});

it('validates raw credit totals before cast equivalence can conceal extra precision', function (string $total): void {
    $this->credit->total_amount = $total;
    expect(fn () => $this->credit->saveQuietly())->toThrow(DomainException::class);
    expect($this->credit->fresh()->total_amount)->toBe('100.00');
})->with(['100.001', '-1.00', '1e2']);

it('derives stale header saves from the persisted total and current allocations', function (string $allocated, string $remaining): void {
    $stale = VendorCredit::findOrFail($this->credit->getKey());
    $this->credit->update(['total_amount' => '120.00']);
    if ($allocated !== '0.00') {
        $this->credit->applyToBill($this->creditBill->bill_id, $allocated);
    }
    $stale->notes = 'A note from an older screen';
    $stale->saveQuietly();
    expect($stale->fresh()->total_amount)->toBe('120.00')
        ->and($stale->fresh()->amount_applied)->toBe($allocated)
        ->and($stale->fresh()->amount_remaining)->toBe($remaining);
})->with([['0.00', '120.00'], ['40.00', '80.00']]);

it('preserves persisted vendor and draft status during a stale note save', function (): void {
    $stale = VendorCredit::findOrFail($this->credit->getKey());
    $newVendor = Vendor::factory()->create(['team_id' => $this->creditActor->current_team_id]);
    $this->credit->update(['vendor_id' => $newVendor->vendor_id, 'status' => 'draft']);
    $stale->notes = 'A note from an older screen';
    $stale->saveQuietly();
    expect($stale->fresh()->vendor_id)->toBe($newVendor->vendor_id)
        ->and($stale->fresh()->status)->toBe('draft');
});

it('rejects unallocated header moves and foreign vendor linkage', function (string $scenario): void {
    $otherOwner = creditBoundaryOwner();
    $otherVendor = Vendor::factory()->create(['team_id' => $otherOwner->current_team_id]);
    $this->credit->fill(match ($scenario) {
        'team' => ['team_id' => $otherOwner->current_team_id],
        'vendor' => ['vendor_id' => $otherVendor->vendor_id],
        'both' => ['team_id' => $otherOwner->current_team_id, 'vendor_id' => $otherVendor->vendor_id],
    });
    expect(fn () => $this->credit->saveQuietly())->toThrow(DomainException::class);
    expect($this->credit->fresh()->team_id)->toBe($this->creditActor->current_team_id)
        ->and($this->credit->fresh()->vendor_id)->toBe($this->creditVendor->vendor_id)
        ->and($this->credit->fresh()->amount_remaining)->toBe('100.00');
})->with(['team', 'vendor', 'both']);

it('rejects creation linked to a foreign team vendor even with a forged owned team', function (bool $forgeTeam): void {
    $otherOwner = creditBoundaryOwner();
    $otherVendor = Vendor::factory()->create(['team_id' => $otherOwner->current_team_id]);
    $attributes = [
        'vendor_id' => $otherVendor->vendor_id, 'credit_date' => '2026-11-01', 'total_amount' => '50.00',
    ];
    if ($forgeTeam) {
        $attributes['team_id'] = $this->creditActor->current_team_id;
    }
    expect(fn () => VendorCredit::create($attributes))->toThrow(DomainException::class);
    expect(VendorCredit::count())->toBe(1);
})->with([true, false]);

it('rejects allocated credit identity total void and deletion changes', function (string $scenario): void {
    $this->credit->applyToBill($this->creditBill->bill_id, '20.00');
    if ($scenario === 'delete') {
        expect(fn () => $this->credit->delete())->toThrow(DomainException::class);
    } elseif ($scenario === 'forceDelete') {
        expect(fn () => $this->credit->forceDelete())->toThrow(DomainException::class);
    } else {
        $this->credit->setAttribute($scenario, match ($scenario) {
            'total_amount' => '19.99', 'status' => 'void',
            'team_id' => creditBoundaryOwner()->current_team_id,
            'vendor_id' => Vendor::factory()->create(['team_id' => $this->creditActor->current_team_id])->vendor_id,
        });
        expect(fn () => $this->credit->saveQuietly())->toThrow(DomainException::class);
    }
    expect($this->credit->fresh()->amount_applied)->toBe('20.00')
        ->and($this->credit->fresh()->status)->toBe('partial')
        ->and(VendorCreditApplication::count())->toBe(1);
})->with(['total_amount', 'status', 'team_id', 'vendor_id', 'delete', 'forceDelete']);

it('rejects a persisted role downgrade or membership revocation despite cached identity', function (string $change): void {
    $member = User::factory()->create();
    $team = Team::findOrFail($this->creditActor->current_team_id);
    $team->users()->attach($member, ['role' => 'accountant']);
    $member->forceFill(['current_team_id' => $team->id])->save();
    $member->load(['currentTeam', 'teams']);
    $this->actingAs($member);
    if ($change === 'revoked') {
        $team->users()->detach($member);
    } else {
        $team->users()->updateExistingPivot($member->id, ['role' => 'viewer']);
    }
    expect(fn () => $this->credit->applyToBill($this->creditBill->bill_id, '10.00'))->toThrow(DomainException::class);
    expect(VendorCreditApplication::count())->toBe(0);
})->with(['revoked', 'downgraded']);

it('allows persisted authorized accounting roles without requiring team ownership', function (string $role): void {
    $member = User::factory()->create();
    Team::findOrFail($this->creditActor->current_team_id)->users()->attach($member, ['role' => $role]);
    $member->forceFill(['current_team_id' => $this->creditActor->current_team_id])->save();
    $this->actingAs($member);
    $this->credit->applyToBill($this->creditBill->bill_id, '10.00');
    expect($this->credit->amount_applied)->toBe('10.00');
})->with(['admin', 'accountant']);

it('rejects an owner whose persisted selected team changed after authentication', function (): void {
    $other = creditBoundaryOwner();
    User::query()->whereKey($this->creditActor->id)->update(['current_team_id' => $other->current_team_id]);
    expect(fn () => $this->credit->applyToBill($this->creditBill->bill_id, '10.00'))->toThrow(DomainException::class);
    expect(VendorCreditApplication::count())->toBe(0);
});

it('retains cents for a large credit without floating point allocation arithmetic', function (): void {
    $this->credit->update(['total_amount' => '999999999.99']);
    $this->creditBill->update(['total_amount' => '999999999.99']);
    $this->credit->applyToBill($this->creditBill->bill_id, '999999999.98');
    expect($this->credit->amount_remaining)->toBe('0.01');
    $this->credit->applyToBill($this->creditBill->bill_id, '0.01');
    expect($this->credit->amount_applied)->toBe('999999999.99')
        ->and($this->credit->status)->toBe('applied');
});

it('uses persisted line amounts instead of a cached items collection when recalculating totals', function (): void {
    $this->credit->load('items');
    $this->credit->items()->create(['description' => 'Fixture', 'quantity' => 1, 'unit_price' => '12.34', 'amount' => '12.34']);
    $this->credit->calculateTotals();
    expect($this->credit->subtotal_amount)->toBe('12.34')
        ->and($this->credit->total_amount)->toBe('12.34')
        ->and($this->credit->amount_remaining)->toBe('12.34');
});

it('cannot hide persisted cash behind an underreported legacy bill summary', function (): void {
    $this->creditBill->recordPayment(['payment_date' => '2026-11-01', 'amount' => '60.00']);
    // Reproduce a divergent legacy/imported summary without altering cash evidence.
    Bill::query()->whereKey($this->creditBill->getKey())->update(['amount_paid' => '0.00']);

    expect(fn () => $this->credit->applyToBill($this->creditBill->getKey(), '40.01'))
        ->toThrow(DomainException::class, 'Credit application exceeds the remaining credit or unpaid bill balance.')
        ->and(VendorCreditApplication::count())->toBe(0)
        ->and($this->credit->fresh()->amount_remaining)->toBe('100.00')
        ->and($this->creditBill->payments()->sole()->amount)->toBe('60.00');

    $this->credit->applyToBill($this->creditBill->getKey(), '40.00');
    expect($this->credit->amount_applied)->toBe('40.00')
        ->and($this->creditBill->fresh()->amount_due)->toBe('0.00')
        ->and($this->creditBill->fresh()->amount_paid)->toBe('0.00');
});

it('rolls back credit allocation when the authoritative summary save is cancelled', function (): void {
    $dispatcher = VendorCredit::getEventDispatcher();
    $isolated = clone $dispatcher;
    $key = $this->credit->getKey();
    $isolated->listen('eloquent.saving: '.VendorCredit::class, static function (VendorCredit $credit) use ($key): ?bool {
        return $credit->getKey() === $key && $credit->isDirty('amount_applied') ? false : null;
    });
    VendorCredit::setEventDispatcher($isolated);
    try {
        expect(fn () => $this->credit->applyToBill($this->creditBill->getKey(), '10.00'))
            ->toThrow(DomainException::class, 'Credit application summary could not be persisted.')
            ->and(VendorCreditApplication::count())->toBe(0)
            ->and($this->credit->fresh()->amount_applied)->toBe('0.00')
            ->and($this->credit->fresh()->amount_remaining)->toBe('100.00');
    } finally {
        VendorCredit::setEventDispatcher($dispatcher);
    }
});

it('permits only a currently active accountant to apply vendor credit and preserves balances after expiry', function (string $window): void {
    $team = Team::findOrFail($this->creditActor->current_team_id);
    $member = User::factory()->create(['current_team_id' => $team->getKey()]);
    $team->users()->attach($member, [
        'role' => 'accountant',
        'status' => $window === 'inactive' ? 'inactive' : 'active',
        'effective_from' => $window === 'future' ? now()->addDay() : now()->subDay(),
        'effective_until' => $window === 'expired' ? now() : now()->addDay(),
    ]);
    $this->actingAs($member->fresh());

    if ($window === 'active') {
        $this->credit->applyToBill($this->creditBill->getKey(), '10.00');
        expect($this->credit->fresh()->amount_remaining)->toBe('90.00');
        $this->travel(2)->days();
    }
    expect(fn () => $this->credit->applyToBill($this->creditBill->getKey(), '10.00'))
        ->toThrow(DomainException::class, 'current accounting team role')
        ->and($this->credit->fresh()->amount_remaining)->toBe($window === 'active' ? '90.00' : '100.00')
        ->and($this->credit->applications()->count())->toBe($window === 'active' ? 1 : 0);
})->with(['active', 'inactive', 'future', 'expired']);

it('preserves vendor credit when its workspace is inactive even for the owner', function (): void {
    $this->credit->applyToBill($this->creditBill->getKey(), '10.00');
    Team::findOrFail($this->creditActor->current_team_id)->forceFill(['status' => 'inactive'])->save();
    expect(fn () => $this->credit->applyToBill($this->creditBill->getKey(), '5.00'))
        ->toThrow(DomainException::class, 'persisted selected team')
        ->and($this->credit->fresh()->amount_applied)->toBe('10.00')
        ->and($this->credit->applications()->count())->toBe(1);
});

it('treats a duplicate vendor credit import as a no-op and permits deleting a separate unused draft', function (): void {
    $this->credit->applyToBill($this->creditBill->getKey(), '12.34');
    $saved = $this->credit->fresh()->getRawOriginal();
    $duplicate = new VendorCredit([
        'team_id' => $this->creditActor->current_team_id, 'vendor_id' => $this->creditVendor->getKey(),
        'vendor_credit_number' => $this->credit->vendor_credit_number,
        'credit_date' => '2026-11-01', 'total_amount' => '70.00',
    ]);
    expect($duplicate->saveOrIgnore(uniqueBy: 'vendor_credit_number'))->toBeFalse()
        ->and($duplicate->exists)->toBeFalse()
        ->and($this->credit->fresh()->getRawOriginal())->toBe($saved)
        ->and($this->credit->applications()->count())->toBe(1);

    $unused = new VendorCredit([
        'team_id' => $this->creditActor->current_team_id, 'vendor_id' => $this->creditVendor->getKey(),
        'vendor_credit_number' => 'SYNTHETIC-UNALLOCATED', 'credit_date' => '2026-11-01',
        'total_amount' => '7.20', 'status' => 'draft',
    ]);
    expect($unused->saveOrIgnore(uniqueBy: 'vendor_credit_number'))->toBeTrue()
        ->and($unused->delete())->toBeTrue()
        ->and(VendorCredit::find($unused->getKey()))->toBeNull()
        ->and($unused->fresh()->trashed())->toBeTrue()
        ->and($this->credit->fresh()->getRawOriginal())->toBe($saved);
});

it('confirms a native synthetic credit only after its allocation is recorded, and keeps the original cash evidence', function (bool $refused): void {
    Http::preventStrayRequests();
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($this->creditActor->currentTeam, isQuiet: true);
    $before = $this->creditBill->fresh()->amount_paid;
    if ($refused) {
        VendorCreditApplication::creating(static fn (): bool => false);
    }

    $action = TestAction::make('apply_to_bill')->table($this->credit);
    Livewire::test(ListVendorCredits::class)
        ->callAction($action, data: ['bill_id' => $this->creditBill->getKey(), 'amount' => '25.75'])
        ->assertNotified($refused ? 'Credit not applied' : 'Credit applied')
        ->assertNotNotified($refused ? 'Credit applied' : 'Credit not applied');

    expect(VendorCreditApplication::count())->toBe($refused ? 0 : 1)
        ->and($this->credit->fresh()->amount_remaining)->toBe($refused ? '100.00' : '74.25')
        ->and($this->creditBill->fresh()->amount_paid)->toBe($before)
        ->and(JournalEntry::count())->toBe(0);
    Http::assertNothingSent();
})->with([true, false]);

it('does not report that a synthetic credit was voided when its status write is declined', function (): void {
    Http::preventStrayRequests();
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($this->creditActor->currentTeam, isQuiet: true);
    VendorCredit::updating(static fn (VendorCredit $credit): ?bool => $credit->isDirty('status') ? false : null);

    Livewire::test(ListVendorCredits::class)
        ->callAction(TestAction::make('void')->table($this->credit))
        ->assertNotified('Credit not voided')->assertNotNotified('Credit voided');

    expect($this->credit->fresh()->status)->toBe('open')
        ->and(VendorCreditApplication::count())->toBe(0)
        ->and(JournalEntry::count())->toBe(0);
    Http::assertNothingSent();
});

it('reports the ordinary native void decision only after recording the unused allowance as void', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($this->creditActor->currentTeam, isQuiet: true);
    $before = $this->creditBill->fresh()->getRawOriginal();
    Http::preventStrayRequests();

    $page = Livewire::test(ListVendorCredits::class)
        ->callAction(TestAction::make('void')->table($this->credit))->assertNotified('Credit voided');
    $page->assertActionHidden(TestAction::make('void')->table($this->credit->fresh()));

    expect($this->credit->fresh()->status)->toBe('void')
        ->and($this->credit->applications()->count())->toBe(0)
        ->and($this->creditBill->fresh()->getRawOriginal())->toBe($before)
        ->and(JournalEntry::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('normalises an unused supplier credit from a blank imported status before the row is saved', function (): void {
    $credit = new VendorCredit([
        'team_id' => $this->creditActor->current_team_id,
        'vendor_id' => $this->creditVendor->getKey(),
        'credit_date' => '2026-12-16', 'reason' => 'billing_error',
        'vendor_credit_number' => 'SYNTHETIC-HISTORICAL-01', 'status' => '', 'total_amount' => '15.03',
    ]);
    expect($credit->saveQuietly())->toBeTrue()
        ->and($credit->fresh()->status)->toBe('open')
        ->and($credit->fresh()->amount_remaining)->toBe('15.03')
        ->and($credit->applications()->count())->toBe(0)
        ->and(JournalEntry::query()->count())->toBe(0);
});

it('updates local maintenance notes without changing the supplier credit history', function (): void {
    $this->credit->applyToBill($this->creditBill->getKey(), '23.01');
    auth()->forgetGuards();
    expect(auth()->check())->toBeFalse()->and(request()->route())->toBeNull();
    $this->credit->fresh()->update(['notes' => 'Synthetic local record review']);
    $memo = $this->credit->fresh();
    expect($memo->notes)->toBe('Synthetic local record review')
        ->and($memo->amount_applied)->toBe('23.01')
        ->and($memo->amount_remaining)->toBe('76.99')->and(VendorCreditApplication::count())->toBe(1);
    Http::assertNothingSent();
});
