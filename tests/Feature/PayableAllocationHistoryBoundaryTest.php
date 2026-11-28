<?php

declare(strict_types=1);

use App\Models\Bill;
use App\Models\Team;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorCredit;
use App\Models\VendorCreditApplication;
use App\Services\TeamManagementService;

beforeEach(function (): void {
    $this->payableOwner = User::factory()->create();
    app(TeamManagementService::class)->createPersonalTeamForUser($this->payableOwner);
    $this->payableOwner->refresh();
    $this->actingAs($this->payableOwner);
    $this->payableVendor = Vendor::factory()->create(['team_id' => $this->payableOwner->current_team_id]);
    $this->payableBill = Bill::factory()->create([
        'team_id' => $this->payableOwner->current_team_id, 'vendor_id' => $this->payableVendor->getKey(),
        'total_amount' => '100.00', 'amount_paid' => '0.00', 'status' => 'open',
        'payment_status' => 'unpaid', 'bill_date' => '2026-11-01', 'due_date' => '2027-01-01',
    ]);
    $this->payableCredit = VendorCredit::create([
        'vendor_id' => $this->payableVendor->getKey(), 'credit_date' => '2026-11-01', 'total_amount' => '100.00',
    ]);
    $this->payableCredit->applyToBill($this->payableBill->getKey(), '60.00');
});

it('rejects owned bill API edits that invalidate persisted credit applications', function (array $changes): void {
    $snapshot = $this->payableBill->fresh()->getRawOriginal();
    $this->putJson('/api/bills/'.$this->payableBill->getKey(), $changes)
        ->assertUnprocessable()->assertJsonValidationErrors('bill');
    expect($this->payableBill->fresh()->getRawOriginal())->toBe($snapshot)
        ->and($this->payableCredit->fresh()->amount_applied)->toBe('60.00')
        ->and(VendorCreditApplication::count())->toBe(1);
})->with([
    'total below credits' => [['total_amount' => '59.99']],
    'void' => [['status' => 'void']],
    'draft' => [['status' => 'draft']],
    'false paid bill' => [['status' => 'paid']],
    'false paid settlement' => [['payment_status' => 'paid']],
]);

it('rejects API vendor reassignment and deletion after allocation', function (): void {
    $otherVendor = Vendor::factory()->create(['team_id' => $this->payableOwner->current_team_id]);
    $this->putJson('/api/bills/'.$this->payableBill->getKey(), ['vendor_id' => $otherVendor->getKey()])
        ->assertUnprocessable()->assertJsonValidationErrors('bill');
    $this->deleteJson('/api/bills/'.$this->payableBill->getKey())
        ->assertUnprocessable()->assertJsonValidationErrors('bill');
    expect($this->payableBill->fresh()->vendor_id)->toBe($this->payableVendor->getKey())
        ->and($this->payableBill->fresh()->deleted_at)->toBeNull()
        ->and(VendorCreditApplication::count())->toBe(1);
});

it('guards allocated bill model writes including quiet saves and insert ignore', function (string $method, string $change): void {
    $this->payableBill->refresh();
    $snapshot = $this->payableBill->getRawOriginal();
    $value = match ($change) {
        'total_amount' => '59.99',
        'amount_paid' => '40.00',
        'status' => 'void',
        'payment_status' => 'paid',
        'deleted_at' => now(),
        'vendor_id' => Vendor::factory()->create(['team_id' => $this->payableOwner->current_team_id])->getKey(),
        'team_id', 'bill_id' => 999999,
    };
    $this->payableBill->setAttribute($change, $value);
    expect(fn () => $this->payableBill->{$method}())->toThrow(DomainException::class);
    expect(Bill::findOrFail($snapshot['bill_id'])->getRawOriginal())->toBe($snapshot)
        ->and(VendorCreditApplication::count())->toBe(1);
})->with(['save', 'saveQuietly', 'saveOrIgnore'])
    ->with(['total_amount', 'amount_paid', 'status', 'payment_status', 'deleted_at', 'vendor_id', 'team_id', 'bill_id']);

it('guards allocated bill deletion through soft force and quiet variants', function (string $method): void {
    expect(fn () => $this->payableBill->{$method}())->toThrow(DomainException::class);
    expect($this->payableBill->fresh()->deleted_at)->toBeNull()
        ->and(VendorCreditApplication::count())->toBe(1)
        ->and($this->payableCredit->fresh()->amount_applied)->toBe('60.00');
})->with(['delete', 'deleteQuietly', 'forceDelete', 'forceDeleteQuietly']);

it('uses the original bill identity when a caller changes its in memory key before deletion', function (string $method): void {
    $key = $this->payableBill->getKey();
    $other = Bill::factory()->create(['vendor_id' => $this->payableVendor->getKey(), 'team_id' => $this->payableOwner->current_team_id]);
    $this->payableBill->setAttribute('bill_id', $other->getKey());
    expect(fn () => $this->payableBill->{$method}())->toThrow(DomainException::class);
    expect(Bill::findOrFail($key)->deleted_at)->toBeNull()->and($other->fresh())->not->toBeNull();
})->with(['delete', 'deleteQuietly', 'forceDeleteQuietly']);

it('retains persisted totals on a stale note save and enforces the current allocation cap', function (string $method): void {
    $stale = $this->payableBill->fresh();
    $this->payableBill->update(['total_amount' => '120.00']);
    $stale->notes = 'Earlier screen, current financial state';
    expect($stale->{$method}())->toBeTrue()
        ->and($stale->fresh()->total_amount)->toBe('120.00')
        ->and($stale->fresh()->notes)->toBe('Earlier screen, current financial state');
    $stale = $stale->fresh();
    $this->payableCredit->applyToBill($this->payableBill->getKey(), '40.00');
    $stale->total_amount = '99.99';
    expect(fn () => $stale->{$method}())->toThrow(DomainException::class)
        ->and($stale->fresh()->total_amount)->toBe('120.00');
})->with(['save', 'saveQuietly']);

it('rejects stale persisted bill ownership after an external writer changes the parent', function (string $attribute, string $method): void {
    $stale = $this->payableBill->fresh();
    $owner = User::factory()->create();
    $team = Team::forceCreate(['user_id' => $owner->id, 'name' => 'Other persisted team', 'personal_team' => false]);
    $vendor = Vendor::factory()->create(['team_id' => $team->id]);
    Bill::query()->whereKey($this->payableBill->getKey())->update([$attribute => $attribute === 'team_id' ? $team->id : $vendor->getKey()]);
    $snapshot = $this->payableBill->fresh()->getRawOriginal();
    $stale->notes = 'Stale owner screen';
    expect(fn () => $stale->{$method}())->toThrow(DomainException::class)
        ->and($stale->fresh()->getRawOriginal())->toBe($snapshot);
})->with(['team_id', 'vendor_id'])->with(['save', 'saveQuietly']);

it('retains insert ignore creation for an unallocated owned draft', function (): void {
    $draft = Bill::factory()->make(['vendor_id' => $this->payableVendor->getKey(),
        'team_id' => $this->payableOwner->current_team_id, 'total_amount' => '25.00',
        'status' => 'draft', 'due_date' => '2027-01-01']);
    expect($draft->saveOrIgnore())->toBeTrue()
        ->and($draft->fresh()->total_amount)->toBe('25.00')
        ->and($draft->fresh()->status)->toBe('draft');
});

it('bounds total edits by both persisted cash and credit settlement and rolls back rejected recordPayment', function (): void {
    $this->payableBill->recordPayment(['payment_date' => '2026-11-02', 'amount' => '20.00']);
    $this->putJson('/api/bills/'.$this->payableBill->getKey(), ['total_amount' => '79.99'])
        ->assertUnprocessable()->assertJsonValidationErrors('bill');
    expect(fn () => $this->payableBill->recordPayment(['payment_date' => '2026-11-03', 'amount' => '20.01']))
        ->toThrow(DomainException::class);
    expect($this->payableBill->payments()->count())->toBe(1)
        ->and($this->payableBill->fresh()->amount_paid)->toBe('20.00')
        ->and($this->payableBill->fresh()->total_amount)->toBe('100.00');
});

it('allows ordinary allocated bill notes and a valid larger total without losing history', function (): void {
    $this->putJson('/api/bills/'.$this->payableBill->getKey(), ['notes' => 'Reviewed supporting evidence', 'total_amount' => '120.00'])
        ->assertOk();
    expect($this->payableBill->fresh()->notes)->toBe('Reviewed supporting evidence')
        ->and($this->payableBill->fresh()->total_amount)->toBe('120.00')
        ->and(VendorCreditApplication::sole()->amount_applied)->toBe('60.00');
});

it('requires consistent settlement flags when increasing a previously paid allocated bill', function (string $method): void {
    $this->payableBill->recordPayment(['payment_date' => '2026-11-02', 'amount' => '40.00']);
    $bill = $this->payableBill->fresh();
    $bill->update(['status' => 'paid', 'payment_status' => 'paid']);
    $snapshot = $bill->getRawOriginal();
    $bill->total_amount = '120.00';
    expect(fn () => $bill->{$method}())->toThrow(DomainException::class)
        ->and($bill->fresh()->getRawOriginal())->toBe($snapshot);

    $bill = $bill->fresh();
    $bill->fill(['total_amount' => '120.00', 'status' => 'open', 'payment_status' => 'partial']);
    expect($bill->{$method}())->toBeTrue()
        ->and($bill->fresh()->total_amount)->toBe('120.00')
        ->and($bill->fresh()->status)->toBe('open')
        ->and($bill->fresh()->payment_status)->toBe('partial');
})->with(['save', 'saveQuietly']);

it('rejects a paid bill API total increase until settlement flags are normalized together', function (): void {
    $this->payableBill->recordPayment(['payment_date' => '2026-11-02', 'amount' => '40.00']);
    $this->payableBill->fresh()->update(['status' => 'paid', 'payment_status' => 'paid']);
    $this->putJson('/api/bills/'.$this->payableBill->getKey(), ['total_amount' => '120.00'])
        ->assertUnprocessable()->assertJsonValidationErrors('bill');
    $this->putJson('/api/bills/'.$this->payableBill->getKey(), [
        'total_amount' => '120.00', 'status' => 'open', 'payment_status' => 'partial',
    ])->assertOk();
    expect($this->payableBill->fresh()->total_amount)->toBe('120.00')
        ->and($this->payableBill->fresh()->amount_paid)->toBe('40.00')
        ->and(VendorCreditApplication::sole()->amount_applied)->toBe('60.00');
});

it('blocks vendor deletion through allocated credits or bills including quiet writes', function (string $method, string $link): void {
    if ($link === 'bill') {
        $original = $this->payableVendor;
        $this->payableVendor = Vendor::factory()->create(['team_id' => $this->payableOwner->current_team_id]);
        // Simulate pre-existing divergent history to exercise the independent bill link.
        Bill::query()->whereKey($this->payableBill->getKey())->update(['vendor_id' => $this->payableVendor->getKey()]);
        expect($this->payableCredit->fresh()->vendor_id)->toBe($original->getKey());
    }
    expect(fn () => $this->payableVendor->{$method}())->toThrow(DomainException::class);
    expect($this->payableVendor->fresh())->not->toBeNull()
        ->and($this->payableBill->fresh())->not->toBeNull()
        ->and($this->payableCredit->fresh())->not->toBeNull()
        ->and(VendorCreditApplication::count())->toBe(1);
})->with(['delete', 'deleteQuietly'])->with(['credit', 'bill']);

it('uses the original vendor key for a forged in memory deletion identity', function (): void {
    $key = $this->payableVendor->getKey();
    $other = Vendor::factory()->create(['team_id' => $this->payableOwner->current_team_id]);
    $this->payableVendor->setAttribute('vendor_id', $other->getKey());
    expect(fn () => $this->payableVendor->deleteQuietly())->toThrow(DomainException::class);
    expect(Vendor::find($key))->not->toBeNull()->and($other->fresh())->not->toBeNull();
});

it('preserves unallocated draft edits vendor notes and deletion', function (): void {
    $vendor = Vendor::factory()->create(['team_id' => $this->payableOwner->current_team_id]);
    $bill = Bill::factory()->create(['vendor_id' => $vendor->getKey(), 'team_id' => $this->payableOwner->current_team_id,
        'total_amount' => '50.00', 'status' => 'draft', 'due_date' => '2027-01-01']);
    expect($bill->update(['total_amount' => '40.00', 'notes' => 'Draft remains editable']))->toBeTrue()
        ->and($vendor->update(['name' => 'Reviewed supplier']))->toBeTrue()
        ->and($bill->deleteQuietly())->toBeTrue()
        ->and($vendor->deleteQuietly())->toBeTrue()
        ->and($this->payableCredit->fresh()->amount_applied)->toBe('60.00');
});
