<?php

declare(strict_types=1);

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\TeamManagementService;
use Illuminate\Support\Facades\Http;

it('generates a due invoice draft from the scheduled command and preserves history on a repeat run', function (): void {
    Http::preventStrayRequests();
    $this->travelTo(new DateTimeImmutable('2026-12-08T00:00:00Z'));
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $customer = Customer::factory()->create(['team_id' => $team->getKey()]);
    $template = Invoice::factory()->create(['team_id' => $team->getKey(), 'customer_id' => $customer->getKey(),
        'invoice_date' => '2026-12-01', 'is_recurring' => true, 'recurrence_frequency' => 'monthly',
        'recurrence_start' => '2026-12-01', 'recurrence_end' => '2026-12-31', 'total_amount' => '52.15']);

    $this->artisan('recurring:process')->expectsOutput('Generated 1 recurring document(s).')->assertExitCode(0);
    $occurrence = Invoice::query()->where('is_recurring', false)->sole();
    $before = $occurrence->getRawOriginal();
    expect($occurrence->team_id)->toBe($team->getKey())->and($occurrence->customer_id)->toBe($customer->getKey())
        ->and($occurrence->invoice_date->toDateString())->toBe('2026-12-01')
        ->and($occurrence->payment_status)->toBe('pending')->and($occurrence->journal_entry_id)->toBeNull();
    $this->artisan('recurring:process')->expectsOutput('Generated 0 recurring document(s).')->assertExitCode(0);
    expect($occurrence->fresh()->getRawOriginal())->toBe($before)
        ->and($template->fresh()->last_generated->toDateString())->toBe('2026-12-01')
        ->and(Invoice::count())->toBe(2)->and(JournalEntry::count())->toBe(0);
});
