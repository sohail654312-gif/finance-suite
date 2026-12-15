<?php

declare(strict_types=1);

namespace Tests\Feature\Recurring;

use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\JournalEntry;
use App\Models\Team;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class RecurringInvoiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-06-15');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeTemplate(array $overrides = []): Invoice
    {
        $tpl = Invoice::factory()->create(array_merge([
            'is_recurring' => true,
            'recurrence_frequency' => 'monthly',
            'recurrence_start' => today()->subMonthsNoOverflow(3), // 2026-03-15
            'recurrence_end' => null,
            'last_generated' => null,
        ], $overrides));

        foreach (['line one', 'line two'] as $description) {
            InvoiceItem::create([
                'invoice_id' => $tpl->id,
                'description' => $description,
                'quantity' => 1,
                'unit_price' => 100,
                'amount' => 100,
                'tax_amount' => 0,
            ]);
        }

        return $tpl->refresh();
    }

    private function children(Invoice $template): Collection
    {
        return Invoice::where('id', '!=', $template->id)
            ->orderBy('invoice_date')
            ->get();
    }

    public function test_catch_up_generates_one_draft_per_missed_occurrence(): void
    {
        $tpl = $this->makeTemplate();

        // start = 2026-03-15, monthly → occurrences 03-15, 04-15, 05-15,
        // 06-15 (== today). All <= today, so four drafts are due.
        $this->assertSame(4, $tpl->generateDue());

        $children = $this->children($tpl);
        $this->assertCount(4, $children);

        $numbers = [];
        $previousDate = null;
        foreach ($children as $child) {
            $this->assertFalse($child->is_recurring);                 // a draft, not a template
            $this->assertSame('pending', $child->payment_status);
            $this->assertCount(2, $child->items);                     // both line items cloned
            $this->assertNotSame($tpl->invoice_number, $child->invoice_number);
            $this->assertNotNull($child->invoice_number);

            $numbers[] = $child->invoice_number;

            if ($previousDate !== null) {
                $this->assertTrue($child->invoice_date->gte($previousDate)); // ascending dates
            }
            $previousDate = $child->invoice_date;
        }

        $this->assertSame($numbers, array_values(array_unique($numbers))); // all unique

        $tpl->refresh();
        $this->assertTrue($tpl->last_generated->isSameDay(today())); // advanced to last occurrence

        // Idempotent: an immediate re-run has nothing new due.
        $this->assertSame(0, $tpl->generateDue());
        $this->assertCount(4, $this->children($tpl));
    }

    public function test_recurrence_end_caps_generation(): void
    {
        // Occurrence 2 = 2026-04-15, occurrence 3 = 2026-05-15; end sits
        // between them, so only occurrences 1 and 2 are generated.
        $tpl = $this->makeTemplate(['recurrence_end' => Carbon::parse('2026-04-20')]);

        $this->assertSame(2, $tpl->generateDue());
        $this->assertCount(2, $this->children($tpl));
    }

    public function test_generated_children_inherit_the_template_team(): void
    {
        // FKs are enforced in this suite and invoices.team_id references teams,
        // so a real team row is required (teams.user_id has no FK — 1 is fine).
        $team = Team::forceCreate(['user_id' => 1, 'name' => 'Recurring Co', 'personal_team' => false]);

        $tpl = $this->makeTemplate(['team_id' => $team->id]);

        $tpl->generateDue();

        $children = $this->children($tpl);
        $this->assertNotEmpty($children);
        foreach ($children as $child) {
            $this->assertSame($team->id, (int) $child->team_id);
        }
    }

    public function test_generation_does_not_post_to_the_general_ledger_or_notify(): void
    {
        Notification::fake();

        $tpl = $this->makeTemplate();

        $tpl->generateDue();

        // Drafts: nothing posted to the GL and nobody emailed/notified.
        $this->assertSame(0, JournalEntry::count());
        Notification::assertNothingSent();
    }

    public function test_month_end_recurrence_returns_to_original_day_without_posting(): void
    {
        Carbon::setTestNow('2026-04-30');
        $template = $this->makeTemplate(['recurrence_start' => '2026-01-31']);
        $this->assertSame(4, $template->generateDue());
        $this->assertSame(['2026-01-31', '2026-02-28', '2026-03-31', '2026-04-30'],
            $this->children($template)->map(fn ($invoice): string => $invoice->invoice_date->toDateString())->all());
        $this->assertSame(0, $template->fresh()->generateDue());
        $this->assertSame(0, JournalEntry::count());
    }

    #[DataProvider('occurrenceWriteStages')]
    public function test_failed_occurrence_rolls_back_its_lines_and_template_cursor(string $stage, string $error): void
    {
        $template = $this->makeTemplate(['recurrence_start' => today()]);
        $refuse = true;
        Event::listen('eloquent.saving: '.Invoice::class, function (Invoice $invoice) use ($template, $stage, &$refuse): ?bool {
            if (! $refuse) {
                return null;
            }

            return match ($stage) {
                'draft' => ! $invoice->exists ? false : null,
                'cursor' => $invoice->getKey() === $template->getKey() && $invoice->isDirty('last_generated') ? false : null,
                default => null,
            };
        });
        Event::listen('eloquent.creating: '.InvoiceItem::class, function (InvoiceItem $item) use ($template, $stage, &$refuse): ?bool {
            return $refuse && $stage === 'line' && $item->invoice_id !== $template->getKey() ? false : null;
        });

        try {
            $template->generateDue();
            $this->fail('The test should refuse the draft write.');
        } catch (RuntimeException $failure) {
            $this->assertSame($error, $failure->getMessage());
        }

        $this->assertSame(1, Invoice::count());
        $this->assertSame(2, InvoiceItem::count());
        $this->assertNull($template->fresh()->last_generated);
        $refuse = false;
        $this->assertSame(1, $template->fresh()->generateDue());
        $this->assertSame(4, InvoiceItem::count());
        $this->assertSame(0, $template->fresh()->generateDue());
        $this->assertSame(0, JournalEntry::count());
    }

    public static function occurrenceWriteStages(): array
    {
        return [
            ['draft', 'The recurring draft could not be saved.'],
            ['line', 'A recurring draft line could not be saved.'],
            ['cursor', 'The recurring template cursor could not be saved.'],
        ];
    }
}
