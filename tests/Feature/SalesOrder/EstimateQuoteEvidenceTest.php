<?php

declare(strict_types=1);

use App\Models\Customer;
use App\Models\Estimate;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\SalesOrder;
use App\Models\TaxRate;
use App\Models\User;
use App\Services\SalesOrderService;
use App\Services\TeamManagementService;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Http::preventStrayRequests();
    $owner = User::factory()->create();
    $this->quoteTeam = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->actingAs($owner->fresh());
    $this->quoteCustomer = Customer::factory()->create(['team_id' => $this->quoteTeam->id]);
});

function quoteEvidenceEstimate(object $test, string $status): Estimate
{
    $estimate = Estimate::factory()->create(['team_id' => $test->quoteTeam->id,
        'customer_id' => $test->quoteCustomer->id, 'status' => $status, 'tax_rate_id' => null]);
    $estimate->items()->create(['description' => 'Synthetic quote item',
        'quantity' => 1, 'unit_price' => '100.00', 'amount' => '100.00', 'tax_amount' => '0.00']);

    return $estimate->refresh();
}

it('keeps a synthetic draft quote calculation restricted to its company active recorded components', function (): void {
    $local = $this->quoteTeam->id;
    $other = app(TeamManagementService::class)->createPersonalTeamForUser(User::factory()->create())->id;
    TaxRate::factory()->create(['team_id' => $local, 'rate' => 10, 'is_compound' => false, 'is_active' => true]);
    TaxRate::factory()->create(['team_id' => $local, 'rate' => 90, 'is_compound' => false, 'is_active' => false]);
    TaxRate::factory()->create(['team_id' => $other, 'rate' => 70, 'is_compound' => false, 'is_active' => true]);
    $compound = TaxRate::factory()->create(['team_id' => $local, 'rate' => 5, 'is_compound' => true, 'is_active' => true]);
    $estimate = quoteEvidenceEstimate($this, 'draft');
    $estimate->forceFill(['tax_rate_id' => $compound->getKey(), 'subtotal_amount' => '100.00'])->save();
    $estimate->refresh();
    $before = $estimate->getRawOriginal();

    expect($estimate->calculateTax())->toEqualWithDelta(5.50, 0.00001)
        ->and($estimate->total_amount)->toBe('105.50')
        ->and($estimate->fresh()->getRawOriginal())->toBe($before)
        ->and(Invoice::count())->toBe(0)
        ->and(JournalEntry::count())->toBe(0);
    Http::assertNothingSent();
});

it('keeps the estimate pathway draft-only and declines a second document through either conversion path', function (string $path): void {
    $quote = quoteEvidenceEstimate($this, 'draft');
    expect(fn () => $quote->convertToInvoice())->toThrow(DomainException::class, 'Only accepted estimates')
        ->and(Invoice::count())->toBe(0);
    $quote->update(['status' => 'accepted']);

    if ($path === 'sales order') {
        app(SalesOrderService::class)->createFromEstimate($quote);
        expect(fn () => $quote->convertToInvoice())->toThrow(DomainException::class, 'already has a sales order')
            ->and(SalesOrder::count())->toBe(1)->and(Invoice::count())->toBe(0);
    } else {
        $invoice = $quote->convertToInvoice();
        expect($invoice->total_amount)->toBe('100.00')->and($invoice->journal_entry_id)->toBeNull()
            ->and(fn () => $quote->fresh()->convertToInvoice())->toThrow(DomainException::class, 'already been converted to an invoice')
            ->and(SalesOrder::count())->toBe(0)->and(Invoice::count())->toBe(1);
    }
    expect(JournalEntry::count())->toBe(0);
    Http::assertNothingSent();
})->with(['sales order', 'direct invoice']);
