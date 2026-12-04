<?php

declare(strict_types=1);

use App\Models\BankConnection;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\Team;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorCredit;
use App\Services\TeamManagementService;
use Illuminate\Database\QueryException;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;

function settlementBoundaryDraft(Bill $bill, mixed $amount = '10.00', ?BankConnection $bank = null): BillPayment
{
    return new BillPayment(['bill_id' => $bill->getKey(), 'payment_date' => '2026-11-01',
        'amount' => $amount, 'bank_account_id' => $bank?->getKey(), 'payment_method' => 'bank_transfer']);
}

beforeEach(function (): void {
    $this->settlementOwner = User::factory()->create();
    app(TeamManagementService::class)->createPersonalTeamForUser($this->settlementOwner);
    $this->settlementOwner->refresh();
    $this->actingAs($this->settlementOwner);
    $this->settlementVendor = Vendor::factory()->create(['team_id' => $this->settlementOwner->current_team_id]);
    $this->settlementBill = Bill::factory()->create(['team_id' => $this->settlementOwner->current_team_id,
        'vendor_id' => $this->settlementVendor->getKey(), 'total_amount' => '100.00', 'amount_paid' => '0.00',
        'bill_date' => '2026-11-01', 'due_date' => '2027-01-01', 'status' => 'open', 'payment_status' => 'unpaid']);
});

it('records exact cents across normal quiet and insert ignore creation', function (string $method): void {
    $bank = BankConnection::factory()->active()->create(['team_id' => $this->settlementOwner->current_team_id]);
    $payment = settlementBoundaryDraft($this->settlementBill, '40.01', $bank);
    expect($payment->{$method}())->toBeTrue()
        ->and($payment->fresh()->amount)->toBe('40.01')
        ->and($payment->fresh()->bankAccount->getKey())->toBe($bank->getKey())
        ->and($this->settlementBill->fresh()->amount_paid)->toBe('40.01')
        ->and($this->settlementBill->fresh()->payment_status)->toBe('partial')
        ->and($this->settlementBill->fresh()->amount_due)->toBe('59.99');
})->with(['save', 'saveQuietly', 'saveOrIgnore']);

it('rejects invalid raw payment amounts before decimal casts can alter them', function (mixed $amount): void {
    $payment = settlementBoundaryDraft($this->settlementBill, $amount);
    expect(fn () => $payment->save())->toThrow(DomainException::class)
        ->and(BillPayment::count())->toBe(0)
        ->and($this->settlementBill->fresh()->amount_paid)->toBe('0.00');
})->with([
    'negative' => ['-10.00'], 'zero' => ['0.00'], 'fractional cent' => ['0.001'],
    'extra precision' => ['10.009'], 'exponent' => ['1e1'], 'plus' => ['+10'],
    'spaces' => [' 10.00'], 'leading zeros' => ['010.00'], 'comma' => ['1,000.00'],
    'overflow' => ['10000000000000.00'], 'boolean' => [true], 'missing' => [null],
    'infinite' => [INF], 'float precision' => [1.234],
]);

it('enforces remaining balances through every creation path without leaving payment rows', function (string $method): void {
    $this->settlementBill->recordPayment(['payment_date' => '2026-11-01', 'amount' => '60.00']);
    $payment = settlementBoundaryDraft($this->settlementBill, '40.01');
    expect(fn () => $payment->{$method}())->toThrow(DomainException::class, 'Bill payment exceeds the remaining unpaid balance.')
        ->and(BillPayment::count())->toBe(1)
        ->and($this->settlementBill->fresh()->amount_paid)->toBe('60.00');
})->with(['save', 'saveQuietly', 'saveOrIgnore']);

it('serializes exact updates and deletion through a paid bill and reopens its balance', function (bool $quiet): void {
    $first = $this->settlementBill->recordPayment(['payment_date' => '2026-11-01', 'amount' => '40.01']);
    $last = $this->settlementBill->recordPayment(['payment_date' => '2026-11-02', 'amount' => '59.99']);
    expect($this->settlementBill->fresh()->payment_status)->toBe('paid')->and($this->settlementBill->fresh()->status)->toBe('paid');
    $first->amount = '20.01';
    expect($first->{$quiet ? 'saveQuietly' : 'save'}())->toBeTrue()
        ->and($this->settlementBill->fresh()->amount_paid)->toBe('80.00')
        ->and($this->settlementBill->fresh()->payment_status)->toBe('partial')
        ->and($this->settlementBill->fresh()->status)->toBe('open');
    expect($last->{$quiet ? 'deleteQuietly' : 'delete'}())->toBeTrue()
        ->and($this->settlementBill->fresh()->amount_paid)->toBe('20.01');
    expect($first->{$quiet ? 'deleteQuietly' : 'delete'}())->toBeTrue()
        ->and($this->settlementBill->fresh()->amount_paid)->toBe('0.00')
        ->and($this->settlementBill->fresh()->payment_status)->toBe('unpaid')
        ->and($this->settlementBill->fresh()->status)->toBe('open')
        ->and($this->settlementBill->fresh()->amount_due)->toBe('100.00');
})->with([false, true]);

it('counts credit applications alongside cash for caps status changes and exact amount due', function (): void {
    $credit = VendorCredit::create(['vendor_id' => $this->settlementVendor->getKey(), 'credit_date' => '2026-11-01', 'total_amount' => '60.00']);
    $credit->applyToBill($this->settlementBill->getKey(), '60.00');
    expect($this->settlementBill->amount_due)->toBe('40.00');
    expect(fn () => $this->settlementBill->recordPayment(['payment_date' => '2026-11-01', 'amount' => '40.01']))
        ->toThrow(DomainException::class, 'Bill payment exceeds the remaining unpaid balance.');
    $payment = $this->settlementBill->recordPayment(['payment_date' => '2026-11-01', 'amount' => '40.00']);
    expect($this->settlementBill->amount_paid)->toBe('40.00')
        ->and($this->settlementBill->payment_status)->toBe('paid')
        ->and($this->settlementBill->amount_due)->toBe('0.00');
    $payment->deleteQuietly();
    expect($this->settlementBill->fresh()->amount_paid)->toBe('0.00')
        ->and($this->settlementBill->fresh()->payment_status)->toBe('partial')
        ->and($this->settlementBill->fresh()->status)->toBe('open')
        ->and($this->settlementBill->fresh()->amount_due)->toBe('40.00');
});

it('rejects payment increases beyond the current cap and preserves every persisted value', function (bool $quiet): void {
    $payment = $this->settlementBill->recordPayment(['payment_date' => '2026-11-01', 'amount' => '60.00']);
    $other = $this->settlementBill->recordPayment(['payment_date' => '2026-11-02', 'amount' => '20.00']);
    $snapshot = $payment->refresh()->getRawOriginal();
    $payment->amount = '80.01';
    expect(fn () => $payment->{$quiet ? 'saveQuietly' : 'save'}())->toThrow(DomainException::class)
        ->and($payment->fresh()->getRawOriginal())->toBe($snapshot)
        ->and($other->fresh()->amount)->toBe('20.00')
        ->and($this->settlementBill->fresh()->amount_paid)->toBe('80.00');
})->with([false, true]);

it('rejects source reparenting and changed primary keys including quiet deletion', function (string $operation): void {
    $payment = $this->settlementBill->recordPayment(['payment_date' => '2026-11-01', 'amount' => '10.00']);
    $key = $payment->getKey();
    $otherBill = Bill::factory()->create(['team_id' => $this->settlementOwner->current_team_id, 'vendor_id' => $this->settlementVendor->getKey()]);
    $snapshot = $payment->refresh()->getRawOriginal();
    $operation === 'reparent' ? $payment->bill_id = $otherBill->getKey() : $payment->setAttribute('payment_id', 999999);
    expect(fn () => $operation === 'delete' ? $payment->deleteQuietly() : $payment->saveQuietly())
        ->toThrow(DomainException::class)
        ->and(BillPayment::findOrFail($key)->getRawOriginal())->toBe($snapshot)
        ->and($this->settlementBill->fresh()->amount_paid)->toBe('10.00');
})->with(['reparent', 'key save', 'delete']);

it('rejects recordPayment with a forged or unpersisted bill identity', function (bool $new): void {
    $source = $new ? Bill::factory()->make() : $this->settlementBill;
    if (! $new) {
        $source->setAttribute('bill_id', 999999);
    }
    expect(fn () => $source->recordPayment(['payment_date' => '2026-11-01', 'amount' => '10.00']))
        ->toThrow(DomainException::class)->and(BillPayment::count())->toBe(0);
})->with([false, true]);

it('uses persisted payment values and parent links despite stale cached relations', function (): void {
    $payment = $this->settlementBill->recordPayment(['payment_date' => '2026-11-01', 'amount' => '10.00']);
    $stale = $payment->fresh();
    $payment->update(['amount' => '20.00']);
    $foreign = Bill::factory()->create();
    $stale->setRelation('bill', $foreign);
    $stale->notes = 'No stale cash rewrite';
    $stale->saveQuietly();
    expect($stale->fresh()->amount)->toBe('20.00')
        ->and($this->settlementBill->fresh()->amount_paid)->toBe('20.00')
        ->and($foreign->fresh()->amount_paid)->toBe('0.00');
    $stale->deleteQuietly();
    expect($this->settlementBill->fresh()->amount_paid)->toBe('0.00');
});

it('fails closed when stored cash summaries diverge before creating updating or deleting', function (string $operation): void {
    $payment = $operation === 'create' ? null : $this->settlementBill->recordPayment(['payment_date' => '2026-11-01', 'amount' => '10.00']);
    Bill::query()->whereKey($this->settlementBill->getKey())->update(['amount_paid' => '40.00']);
    $before = BillPayment::all()->map->getRawOriginal()->all();
    $mutate = match ($operation) {
        'create' => fn () => $this->settlementBill->recordPayment(['payment_date' => '2026-11-02', 'amount' => '10.00']),
        'update' => fn () => $payment->fill(['amount' => '20.00'])->saveQuietly(),
        'delete' => fn () => $payment->deleteQuietly(),
    };
    expect($mutate)->toThrow(DomainException::class, 'does not match the persisted cash summary')
        ->and(BillPayment::all()->map->getRawOriginal()->all())->toBe($before)
        ->and($this->settlementBill->fresh()->amount_paid)->toBe('40.00')
        ->and($this->settlementBill->amount_due)->toBe('60.00');
})->with(['create', 'update', 'delete']);

it('deletes the current stored amount instead of a stale original payment value', function (bool $quiet): void {
    $payment = $this->settlementBill->recordPayment(['payment_date' => '2026-11-01', 'amount' => '10.00']);
    $stale = $payment->fresh();
    $payment->update(['amount' => '20.00']);
    expect($stale->amount)->toBe('10.00')->and($this->settlementBill->fresh()->amount_paid)->toBe('20.00');
    expect($stale->{$quiet ? 'deleteQuietly' : 'delete'}())->toBeTrue()
        ->and(BillPayment::count())->toBe(0)
        ->and($this->settlementBill->fresh()->amount_paid)->toBe('0.00')
        ->and($this->settlementBill->fresh()->payment_status)->toBe('unpaid');
})->with([false, true]);

it('rejects stale source linkage after an external writer moves a payment', function (string $operation): void {
    $payment = $this->settlementBill->recordPayment(['payment_date' => '2026-11-01', 'amount' => '10.00']);
    $other = Bill::factory()->create(['team_id' => $this->settlementOwner->current_team_id,
        'vendor_id' => $this->settlementVendor->getKey(), 'total_amount' => '100.00', 'amount_paid' => '0.00',
        'status' => 'open', 'due_date' => '2027-01-01']);
    // Represent a divergent legacy/imported row without mutating the loaded instance.
    DB::table('bill_payments')->where('payment_id', $payment->getKey())->update(['bill_id' => $other->getKey()]);
    DB::table('bills')->where('bill_id', $this->settlementBill->getKey())->update(['amount_paid' => '0.00']);
    DB::table('bills')->where('bill_id', $other->getKey())->update(['amount_paid' => '10.00']);
    $snapshot = BillPayment::findOrFail($payment->getKey())->getRawOriginal();
    $payment->notes = 'An old source relation';
    expect(fn () => $operation === 'delete' ? $payment->deleteQuietly() : $payment->saveQuietly())
        ->toThrow(DomainException::class, 'reload stale linkage')
        ->and(BillPayment::findOrFail($payment->getKey())->getRawOriginal())->toBe($snapshot)
        ->and($this->settlementBill->fresh()->amount_paid)->toBe('0.00')
        ->and($other->fresh()->amount_paid)->toBe('10.00');
})->with(['update', 'delete']);

it('rejects foreign missing disconnected and error bank references using stored state', function (string $scenario): void {
    $bank = BankConnection::factory()->active()->create(['team_id' => $scenario === 'foreign' ? null : $this->settlementOwner->current_team_id]);
    if ($scenario === 'foreign') {
        $owner = User::factory()->create();
        $team = Team::forceCreate(['user_id' => $owner->id, 'name' => 'Other banking team', 'personal_team' => false]);
        $bank->update(['team_id' => $team->id]);
    } elseif ($scenario !== 'missing') {
        $bank->update(['status' => $scenario]);
    }
    $payment = settlementBoundaryDraft($this->settlementBill, '10.00', $bank);
    if ($scenario === 'missing') {
        $payment->bank_account_id = 999999;
    }
    expect(fn () => $payment->saveQuietly())->toThrow(DomainException::class)
        ->and(BillPayment::count())->toBe(0)
        ->and($this->settlementBill->fresh()->amount_paid)->toBe('0.00');
})->with(['foreign', 'missing', 'disconnected', 'error']);

it('rechecks bank status despite a cached active relation before payment updates', function (): void {
    $bank = BankConnection::factory()->active()->create(['team_id' => $this->settlementOwner->current_team_id]);
    $payment = settlementBoundaryDraft($this->settlementBill, '10.00', $bank);
    $payment->save();
    $payment->load('bankAccount');
    $bank->update(['status' => 'disconnected']);
    $payment->notes = 'Connection no longer active';
    expect(fn () => $payment->saveQuietly())->toThrow(DomainException::class)
        ->and($payment->fresh()->notes)->toBeNull()
        ->and($this->settlementBill->fresh()->amount_paid)->toBe('10.00');
    $payment->deleteQuietly();
    expect($this->settlementBill->fresh()->amount_paid)->toBe('0.00');
});

it('requires owned team vendor linkage and an open bill for new cash records', function (string $scenario): void {
    if ($scenario === 'unowned') {
        Bill::query()->whereKey($this->settlementBill->getKey())->update(['team_id' => null]);
    } elseif ($scenario === 'vendor') {
        $this->settlementVendor->update(['team_id' => null]);
    } else {
        $this->settlementBill->update(['status' => $scenario]);
    }
    expect(fn () => $this->settlementBill->recordPayment(['payment_date' => '2026-11-01', 'amount' => '10.00']))
        ->toThrow(DomainException::class)
        ->and(BillPayment::count())->toBe(0);
})->with(['unowned', 'vendor', 'draft', 'void', 'paid']);

it('allows persisted accounting roles and rejects revocation downgrade or changed team on every write', function (string $scenario): void {
    $member = User::factory()->create();
    $team = Team::findOrFail($this->settlementOwner->current_team_id);
    $role = $scenario === 'admin' ? 'admin' : 'accountant';
    $team->users()->attach($member, ['role' => $role]);
    $member->forceFill(['current_team_id' => $team->id])->save();
    $member->load(['currentTeam', 'teams']);
    $payment = $this->settlementBill->recordPayment(['payment_date' => '2026-11-01', 'amount' => '10.00']);
    $this->actingAs($member);
    if (in_array($scenario, ['admin', 'accountant'], true)) {
        $extra = settlementBoundaryDraft($this->settlementBill, '5.00');
        expect($extra->save())->toBeTrue();
        $extra->delete();
        $payment->amount = '20.00';
        expect($payment->saveQuietly())->toBeTrue();
        $payment->deleteQuietly();
        expect($this->settlementBill->fresh()->amount_paid)->toBe('0.00');

        return;
    }
    if ($scenario === 'revoked') {
        $team->users()->detach($member);
    } elseif ($scenario === 'viewer') {
        $team->users()->updateExistingPivot($member->id, ['role' => 'viewer']);
    } else {
        User::query()->whereKey($member->id)->update(['current_team_id' => null]);
    }
    expect(fn () => $payment->fill(['amount' => '20.00'])->saveQuietly())->toThrow(DomainException::class)
        ->and(fn () => $payment->deleteQuietly())->toThrow(DomainException::class)
        ->and($this->settlementBill->fresh()->amount_paid)->toBe('10.00');
})->with(['admin', 'accountant', 'revoked', 'viewer', 'selection lost']);

it('permits an unauthenticated internal job but refuses anonymous routed requests', function (bool $http): void {
    auth()->logout();
    if ($http) {
        request()->setRouteResolver(fn (): Route => new Route('POST', '/payment-boundary', fn () => null));
        expect(fn () => settlementBoundaryDraft($this->settlementBill)->save())->toThrow(DomainException::class)
            ->and(BillPayment::count())->toBe(0);
    } else {
        expect(settlementBoundaryDraft($this->settlementBill)->save())->toBeTrue()
            ->and($this->settlementBill->fresh()->amount_paid)->toBe('10.00');
    }
})->with([false, true]);

it('preserves payment and summary rows when the database rejects an incomplete payment', function (): void {
    $payment = settlementBoundaryDraft($this->settlementBill);
    $payment->payment_date = null;
    expect(fn () => $payment->save())->toThrow(QueryException::class)
        ->and(BillPayment::count())->toBe(0)
        ->and($this->settlementBill->fresh()->amount_paid)->toBe('0.00');
});

it('rolls back an inserted payment when its authoritative bill summary save is cancelled', function (): void {
    $dispatcher = Bill::getEventDispatcher();
    $isolated = clone $dispatcher;
    $key = $this->settlementBill->getKey();
    $isolated->listen('eloquent.saving: '.Bill::class, static function (Bill $bill) use ($key): ?bool {
        return $bill->getKey() === $key && $bill->isDirty('amount_paid') ? false : null;
    });
    Bill::setEventDispatcher($isolated);
    try {
        expect(fn () => settlementBoundaryDraft($this->settlementBill)->save())
            ->toThrow(DomainException::class, 'Bill payment summary could not be persisted.')
            ->and(BillPayment::count())->toBe(0)
            ->and($this->settlementBill->fresh()->amount_paid)->toBe('0.00');
    } finally {
        Bill::setEventDispatcher($dispatcher);
    }
});

it('refuses to report a payment accepted when its model save is cancelled', function (): void {
    $dispatcher = BillPayment::getEventDispatcher();
    $isolated = clone $dispatcher;
    $isolated->listen('eloquent.saving: '.BillPayment::class, static fn (): bool => false);
    BillPayment::setEventDispatcher($isolated);
    try {
        expect(fn () => $this->settlementBill->recordPayment(['payment_date' => '2026-11-01', 'amount' => '10.00']))
            ->toThrow(DomainException::class, 'Bill payment could not be persisted.')
            ->and(BillPayment::count())->toBe(0)
            ->and($this->settlementBill->fresh()->amount_paid)->toBe('0.00');
    } finally {
        BillPayment::setEventDispatcher($dispatcher);
    }
});

it('retains the last cent of a large total without float arithmetic', function (): void {
    $this->settlementBill->update(['total_amount' => '999999999.99']);
    $this->settlementBill->recordPayment(['payment_date' => '2026-11-01', 'amount' => '999999999.98']);
    expect($this->settlementBill->amount_due)->toBe('0.01');
    $this->settlementBill->recordPayment(['payment_date' => '2026-11-02', 'amount' => '0.01']);
    expect($this->settlementBill->amount_paid)->toBe('999999999.99')
        ->and($this->settlementBill->amount_due)->toBe('0.00')
        ->and($this->settlementBill->payment_status)->toBe('paid');
});
