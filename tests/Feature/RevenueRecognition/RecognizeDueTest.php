<?php

declare(strict_types=1);

namespace Tests\Feature\RevenueRecognition;

use App\Models\Account;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\RevenueSchedule;
use App\Models\RevenueScheduleEntry;
use App\Models\Team;
use App\Models\User;
use App\Services\InvoicePostingService;
use App\Services\RevenueRecognitionService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RecognizeDueTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-03-20'); // periods 01-15, 02-15, 03-15 are due; 04-15+ not yet
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array{0:RevenueSchedule,1:Account,2:Account,3:Team} */
    private function schedule(): array
    {
        $user = User::factory()->create();
        $team = Team::forceCreate(['user_id' => $user->id, 'name' => 'Acme', 'personal_team' => false]);
        $invoice = Invoice::factory()->create(['team_id' => $team->id, 'total_amount' => 1200, 'invoice_date' => '2026-01-15']);
        Account::create(['account_number' => 1100, 'account_name' => 'AR', 'account_type' => 'asset', 'normal_balance' => 'debit', 'balance' => 0, 'opening_balance' => 0, 'is_active' => true, 'allow_manual_entry' => true, 'user_id' => $user->id, 'team_id' => $team->id]);
        $deferred = Account::create(['account_number' => 2400, 'account_name' => 'Deferred', 'account_type' => 'liability', 'normal_balance' => 'credit', 'balance' => 0, 'opening_balance' => 0, 'is_active' => true, 'allow_manual_entry' => true, 'user_id' => $user->id, 'team_id' => $team->id]);
        $revenue = Account::create(['account_number' => 4000, 'account_name' => 'Revenue', 'account_type' => 'revenue', 'normal_balance' => 'credit', 'balance' => 0, 'opening_balance' => 0, 'is_active' => true, 'allow_manual_entry' => true, 'user_id' => $user->id, 'team_id' => $team->id]);
        $schedule = app(RevenueRecognitionService::class)->createFromInvoice($invoice, 12, $deferred, $revenue);

        app(InvoicePostingService::class)->post($invoice->fresh());

        return [$schedule, $deferred, $revenue, $team];
    }

    public function test_recognizes_only_due_periods_posts_balanced_entries_and_is_idempotent(): void
    {
        [$schedule, $deferred, $revenue, $team] = $this->schedule();

        $count = app(RevenueRecognitionService::class)->recognizeDue($schedule);

        $this->assertSame(3, $count); // 01-15, 02-15, 03-15 <= 2026-03-20
        // 1 posting entry + 3 recognition entries, each posted/balanced, each stamped with the team's owner
        $entries = JournalEntry::where('team_id', $team->id)->get();
        $this->assertCount(4, $entries);
        foreach ($entries as $je) {
            $this->assertTrue($je->is_posted);
            $this->assertTrue($je->isBalanced());
            $this->assertSame($team->user_id, (int) $je->user_id);
        }
        // posting credited Deferred by the full 1200 total; recognising 3 periods (3*100.00)
        // debits it back down: 1200.00 - 300.00 = 900.00. Revenue recognised = 300.00.
        $this->assertSame('300.00', number_format((float) $revenue->fresh()->balance, 2, '.', ''));
        $this->assertSame('900.00', number_format((float) $deferred->fresh()->balance, 2, '.', ''));
        // each recognised entry links its journal entry
        $this->assertSame(3, $schedule->entries()->whereNotNull('journal_entry_id')->where('recognized', true)->count());

        // Idempotent: re-run today generates nothing new.
        $this->assertSame(0, app(RevenueRecognitionService::class)->recognizeDue($schedule->fresh()));
    }

    public function test_full_recognition_marks_schedule_completed(): void
    {
        [$schedule] = $this->schedule();
        Carbon::setTestNow('2027-06-01'); // all 12 periods now due

        app(RevenueRecognitionService::class)->recognizeDue($schedule);

        $this->assertSame('completed', $schedule->fresh()->status);
        $this->assertSame(12, $schedule->entries()->where('recognized', true)->count());
    }

    public function test_paused_persisted_schedule_never_recognizes_from_an_earlier_active_snapshot(): void
    {
        [$schedule] = $this->schedule();
        $stale = $schedule->fresh(['invoice']);
        $schedule->update(['status' => 'paused']);
        $this->assertSame(0, app(RevenueRecognitionService::class)->recognizeDue($stale));
        $this->assertSame(0, $schedule->entries()->where('recognized', true)->count());
        $this->assertDatabaseCount('journal_entries', 1);
    }

    #[DataProvider('changedReadbackStates')]
    public function test_later_recorded_schedule_changes_take_precedence_over_pending_revenue_work(string $state): void
    {
        Carbon::setTestNow('2026-02-01');
        [$schedule, $deferred, $revenue] = $this->schedule();
        $period = $schedule->entries()->orderBy('period_number')->firstOrFail();
        $reads = 0;
        $events = RevenueSchedule::getEventDispatcher();
        RevenueSchedule::setEventDispatcher(clone $events);
        try {
            RevenueSchedule::retrieved(static function (RevenueSchedule $row) use (&$reads, $state, $period): void {
                $reads++;
                if ($state === 'paused schedule' && $reads === 1) {
                    // Simulate a saved operator edit immediately after the first snapshot.
                    DB::table($row->getTable())->where('id', $row->getKey())->update(['status' => 'paused']);
                } elseif ($state === 'postponed period' && $reads === 2) {
                    // Once selected as due, a period is still read back before posting.
                    DB::table($period->getTable())->where('id', $period->getKey())->update(['recognition_date' => '2026-04-30']);
                }
            });

            $this->assertSame(0, app(RevenueRecognitionService::class)->recognizeDue($schedule));
        } finally {
            RevenueSchedule::setEventDispatcher($events);
        }

        $this->assertGreaterThanOrEqual(2, $reads);
        $this->assertSame($state === 'paused schedule' ? 'paused' : 'active', $schedule->fresh()->status);
        if ($state === 'postponed period') {
            $this->assertSame('2026-04-30', $period->fresh()->recognition_date->toDateString());
        }
        $this->assertDatabaseCount('journal_entries', 1);
        $this->assertSame(0, $schedule->entries()->where('recognized', true)->count());
        $this->assertSame('1200.00', (string) $deferred->fresh()->balance);
        $this->assertSame('0.00', (string) $revenue->fresh()->balance);
    }

    public static function changedReadbackStates(): array
    {
        return [['paused schedule'], ['postponed period']];
    }

    public function test_a_refused_recognition_link_rolls_back_the_synthetic_journal_and_balances(): void
    {
        [$schedule, $deferred, $revenue] = $this->schedule();
        $before = $schedule->entries()->orderBy('period_number')->get()->map->getRawOriginal()->all();
        RevenueScheduleEntry::updating(static fn (RevenueScheduleEntry $row): ?bool => $row->isDirty('recognized') ? false : null);

        try {
            app(RevenueRecognitionService::class)->recognizeDue($schedule);
            $this->fail('A refused period link must not recognize revenue.');
        } catch (\RuntimeException $error) {
            $this->assertSame('The recognized revenue period could not be recorded.', $error->getMessage());
        }

        $this->assertDatabaseCount('journal_entries', 1);
        $this->assertSame($before, $schedule->entries()->orderBy('period_number')->get()->map->getRawOriginal()->all());
        $this->assertSame('1200.00', (string) $deferred->fresh()->balance);
        $this->assertSame('0.00', (string) $revenue->fresh()->balance);
    }

    #[DataProvider('declinedRecognitionWrites')]
    public function test_a_refused_synthetic_journal_header_or_credit_line_keeps_every_balance(string $stage, string $notice): void
    {
        [$schedule, $deferred, $revenue] = $this->schedule();
        $prior = $schedule->entries()->orderBy('period_number')->get()->map->getRawOriginal()->all();
        if ($stage === 'header') {
            JournalEntry::creating(static fn (JournalEntry $entry): ?bool => str_starts_with((string) $entry->memo, 'Revenue recognition') ? false : null);
        } else {
            JournalEntryLine::creating(static fn (JournalEntryLine $line): ?bool => $line->description === 'Revenue recognised' ? false : null);
        }
        try {
            app(RevenueRecognitionService::class)->recognizeDue($schedule);
            $this->fail('An uncommitted synthetic journal cannot be acknowledged.');
        } catch (\RuntimeException $error) {
            $this->assertSame($notice, $error->getMessage());
        }

        $this->assertSame($prior, $schedule->entries()->orderBy('period_number')->get()->map->getRawOriginal()->all());
        $this->assertSame('1200.00', (string) $deferred->fresh()->balance);
        $this->assertSame('0.00', (string) $revenue->fresh()->balance);
        $this->assertDatabaseCount('journal_entries', 1);
        $this->assertDatabaseCount('journal_entry_lines', 2);
    }

    public static function declinedRecognitionWrites(): array
    {
        return [
            ['header', 'The recognition journal could not be recorded.'],
            ['line', 'The recognition journal lines could not be recorded.'],
        ];
    }

    public function test_failed_completion_status_is_retried_without_reposting_any_synthetic_period(): void
    {
        [$schedule, $deferred, $revenue] = $this->schedule();
        Carbon::setTestNow('2027-06-01');
        $refuse = true;
        RevenueSchedule::updating(static function (RevenueSchedule $row) use (&$refuse): ?bool {
            return $refuse && $row->isDirty('status') ? false : null;
        });
        $service = app(RevenueRecognitionService::class);
        try {
            $service->recognizeDue($schedule);
            $this->fail('Refusal to mark completion cannot be acknowledged as a complete schedule.');
        } catch (\RuntimeException $error) {
            $this->assertSame('The completed schedule could not be recorded.', $error->getMessage());
        }

        $this->assertSame('active', $schedule->fresh()->status);
        $this->assertSame(12, $schedule->entries()->where('recognized', true)->count());
        $this->assertDatabaseCount('journal_entries', 13);
        $refuse = false;
        $this->assertSame(0, $service->recognizeDue($schedule));
        $this->assertSame('completed', $schedule->fresh()->status);
        $this->assertSame('0.00', (string) $deferred->fresh()->balance);
        $this->assertSame('1200.00', (string) $revenue->fresh()->balance);
        $this->assertDatabaseCount('journal_entries', 13);
    }
}
