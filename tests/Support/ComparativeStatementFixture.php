<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\User;
use App\Services\TeamManagementService;
use Liberu\Accounting\ChartOfAccounts\Models\Account;
use Liberu\Accounting\Core\Models\Book;
use Liberu\Accounting\Core\Models\LegalEntity;
use Liberu\Accounting\GeneralLedger\Actions\CreateJournal;
use Liberu\Accounting\GeneralLedger\Actions\PostJournal;
use Liberu\Accounting\Periods\Actions\CreatePeriod;

final class ComparativeStatementFixture
{
    public const PriorStart = '2025-01-01';

    public const PriorEnd = '2025-01-31';

    public const CurrentStart = '2026-01-01';

    public const CurrentEnd = '2026-01-31';

    public readonly User $reader;

    public readonly Book $book;

    public readonly Account $revenue;

    public readonly Account $expense;

    public function __construct(User $owner)
    {
        $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
        $team->forceFill(['accounting_setup_completed_at' => now(), 'accounting_setup' => ['currency' => 'USD']])->save();
        $owner->refresh();
        $this->reader = User::factory()->create(['current_team_id' => $team->getKey()]);
        $team->users()->attach($this->reader, ['role' => 'viewer']);

        $entity = LegalEntity::create(['team_id' => $team->getKey(), 'name' => 'Synthetic Comparative Entity', 'currency_code' => 'USD']);
        $this->book = Book::create(['legal_entity_id' => $entity->getKey(), 'name' => 'Comparative USD', 'code' => 'CMP', 'accounting_basis' => 'accrual']);
        $other = Book::create(['legal_entity_id' => $entity->getKey(), 'name' => 'Sibling USD', 'code' => 'CMP-SIBLING', 'accounting_basis' => 'accrual']);
        foreach ([$this->book, $other] as $book) {
            foreach (['2025', '2026'] as $year) {
                $book->fiscalCalendars()->create(['starts_on' => $year.'-01-01', 'ends_on' => $year.'-12-31']);
            }
            foreach ([[self::PriorStart, self::PriorEnd], [self::CurrentStart, self::CurrentEnd], ['2026-02-01', '2026-02-28']] as [$start, $end]) {
                app(CreatePeriod::class)->handle(['book_id' => $book->getKey(), 'starts_on' => $start, 'ends_on' => $end]);
            }
        }

        $cash = Account::create(['legal_entity_id' => $entity->getKey(), 'code' => '1000', 'name' => 'Cash', 'type' => 'asset',
            'normal_balance' => 'debit', 'metadata' => ['is_cash_equivalent' => true]]);
        $this->revenue = Account::create(['legal_entity_id' => $entity->getKey(), 'code' => '4000', 'name' => 'Sales', 'type' => 'revenue', 'normal_balance' => 'credit']);
        $this->expense = Account::create(['legal_entity_id' => $entity->getKey(), 'code' => '5000', 'name' => 'Operating expense', 'type' => 'expense', 'normal_balance' => 'debit']);
        $northLaunch = ['department' => 'north', 'project' => 'launch'];
        $northSupport = ['department' => 'north', 'project' => 'support'];
        $southLaunch = ['department' => 'south', 'project' => 'launch'];

        $entries = [
            ['PRIOR-NORTH-LAUNCH', '2025-01-01', '189.73', '65.48', $northLaunch],
            ['PRIOR-NORTH-SUPPORT', '2025-01-11', '43.19', '17.06', $northSupport],
            ['PRIOR-SOUTH-LAUNCH', '2025-01-19', '91.26', '39.35', $southLaunch],
            ['PRIOR-UNASSIGNED', '2025-01-31', '17.57', '5.39', null],
            ['CURRENT-NORTH-LAUNCH', '2026-01-01', '237.19', '79.07', $northLaunch],
            ['CURRENT-NORTH-SUPPORT', '2026-01-12', '32.45', '15.18', $northSupport],
            ['CURRENT-SOUTH-LAUNCH', '2026-01-22', '106.13', '45.42', $southLaunch],
            ['CURRENT-UNASSIGNED', '2026-01-31', '28.29', '8.14', null],
        ];
        foreach ($entries as [$number, $date, $revenue, $expense, $dimensions]) {
            $this->journal($this->book, $owner, $number.'-SALE', $date, $cash, $this->revenue, $revenue, $dimensions);
            $this->journal($this->book, $owner, $number.'-EXPENSE', $date, $this->expense, $cash, $expense, $dimensions);
        }
        $this->journal($this->book, $owner, 'CURRENT-DRAFT', '2026-01-17', $cash, $this->revenue, '831.07', $northLaunch, posted: false);
        $this->journal($this->book, $owner, 'FUTURE-POSTED', '2026-02-01', $cash, $this->revenue, '99.11', $northLaunch);
        $this->journal($other, $owner, 'SIBLING-POSTED', '2026-01-19', $cash, $this->revenue, '411.13', $northLaunch);
    }

    /**
     * @param  array<string, string>|null  $dimensions
     */
    private function journal(Book $book, User $owner, string $number, string $date, Account $debit, Account $credit, string $amount, ?array $dimensions, bool $posted = true): void
    {
        $entry = app(CreateJournal::class)->handle([
            'book_id' => $book->getKey(), 'entry_number' => $number, 'entry_date' => $date, 'description' => $number,
        ], [
            ['account_id' => $debit->getKey(), 'debit' => $amount, 'credit' => '0.00', 'description' => $number.' debit', 'dimensions' => $dimensions],
            ['account_id' => $credit->getKey(), 'debit' => '0.00', 'credit' => $amount, 'description' => $number.' credit', 'dimensions' => $dimensions],
        ]);
        if ($posted) {
            app(PostJournal::class)->handle($entry, (string) $owner->getKey());
        }
    }
}
