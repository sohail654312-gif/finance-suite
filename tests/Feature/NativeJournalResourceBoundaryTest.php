<?php

declare(strict_types=1);

use App\Filament\App\Resources\JournalEntries\JournalEntryResource;
use App\Filament\App\Resources\JournalEntries\Pages\CreateJournalEntry;
use App\Filament\App\Resources\JournalEntries\Pages\EditJournalEntry;
use App\Filament\App\Resources\JournalEntries\Pages\ListJournalEntries;
use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\User;
use App\Services\TeamManagementService;
use Filament\Facades\Filament;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function (): void {
    $owner = User::factory()->create();
    $this->journalUiTeam = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->journalUiOwner = $owner->fresh();
    $this->actingAs($this->journalUiOwner);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant(null);
    $this->journalUiDebit = Account::factory()->create(['team_id' => $this->journalUiTeam->getKey(), 'normal_balance' => 'debit']);
    $this->journalUiCredit = Account::factory()->create(['team_id' => $this->journalUiTeam->getKey(), 'normal_balance' => 'credit']);
    $this->journalUiPayload = ['entry_date' => '2026-06-01', 'entry_type' => 'general', 'cash_flow_activity' => 'operating', 'lines' => [
        ['account_id' => $this->journalUiDebit->getKey(), 'debit_amount' => '0.10', 'credit_amount' => '0.00'],
        ['account_id' => $this->journalUiDebit->getKey(), 'debit_amount' => '0.20', 'credit_amount' => '0.00'],
        ['account_id' => $this->journalUiCredit->getKey(), 'debit_amount' => '0.00', 'credit_amount' => '0.30'],
    ]];
});

it('creates an exact balanced draft through the real journal form with server selected ownership', function (): void {
    Livewire::test(CreateJournalEntry::class)->fillForm($this->journalUiPayload)
        ->set('data.team_id', 999999)->set('data.user_id', 999999)->call('create')->assertHasNoFormErrors();
    $entry = JournalEntry::with('lines')->sole();
    expect($entry->team_id)->toBe($this->journalUiTeam->getKey())->and($entry->user_id)->toBe($this->journalUiOwner->getKey())
        ->and($entry->cash_flow_activity)->toBe('operating')->and($entry->is_posted)->toBeFalse()
        ->and($entry->lines->pluck('debit_amount')->all())->toBe(['0.10', '0.20', '0.00'])
        ->and($entry->lines->pluck('credit_amount')->all())->toBe(['0.00', '0.00', '0.30']);
});

it('rejects foreign account injection and hides foreign journal records', function (): void {
    $foreignTeam = app(TeamManagementService::class)->createPersonalTeamForUser(User::factory()->create());
    $foreign = Account::factory()->create(['team_id' => $foreignTeam->getKey()]);
    $payload = $this->journalUiPayload;
    $payload['lines'][0]['account_id'] = $foreign->getKey();
    Livewire::test(CreateJournalEntry::class)->fillForm($payload)->call('create')->assertHasFormErrors();
    expect(JournalEntry::count())->toBe(0)->and(JournalEntryLine::count())->toBe(0);
    $mine = JournalEntry::factory()->create(['team_id' => $this->journalUiTeam->getKey()]);
    $other = JournalEntry::factory()->create(['team_id' => $foreignTeam->getKey()]);
    Livewire::test(ListJournalEntries::class)->assertCanSeeTableRecords([$mine])->assertCanNotSeeTableRecords([$other]);
    Livewire::test(EditJournalEntry::class, ['record' => $other->getRouteKey()])->assertNotFound();
});

it('rejects fractional cents before persisting a parent or any child rows', function (): void {
    $payload = $this->journalUiPayload;
    $payload['lines'][0]['debit_amount'] = '0.101';
    Livewire::test(CreateJournalEntry::class)->fillForm($payload)->call('create')->assertHasFormErrors(['lines']);
    expect(JournalEntry::count())->toBe(0)->and(JournalEntryLine::count())->toBe(0);
});

it('rolls back the complete journal form when a later line fails during persistence', function (): void {
    $created = 0;
    JournalEntryLine::creating(function () use (&$created): void {
        if (++$created === 2) {
            throw new DomainException('Line persistence refused.');
        }
    });
    Livewire::test(CreateJournalEntry::class)->fillForm($this->journalUiPayload)->call('create')->assertHasFormErrors(['lines']);
    expect($created)->toBe(2)->and(JournalEntry::count())->toBe(0)->and(JournalEntryLine::count())->toBe(0);
});

it('does not let an open journal edit screen save after accounting permission is revoked', function (): void {
    $member = User::factory()->create(['current_team_id' => $this->journalUiTeam->getKey()]);
    $this->journalUiTeam->users()->attach($member, ['role' => 'accountant']);
    $this->actingAs($member);
    $entry = JournalEntry::factory()->create(['team_id' => $this->journalUiTeam->getKey(), 'memo' => 'Original']);
    foreach ($this->journalUiPayload['lines'] as $line) {
        $entry->lines()->create($line);
    }
    $screen = Livewire::test(EditJournalEntry::class, ['record' => $entry->getRouteKey()])->assertSuccessful()->set('data.memo', 'Unauthorized edit');
    $this->journalUiTeam->users()->updateExistingPivot($member, ['role' => 'viewer']);
    $screen->call('save')->assertForbidden();
    expect($entry->fresh()->memo)->toBe('Original')->and(JournalEntryResource::canCreate())->toBeFalse();
    $this->journalUiTeam->users()->detach($member);
    Livewire::test(EditJournalEntry::class, ['record' => $entry->getRouteKey()])->assertNotFound();
});

it('keeps posted journal edit and delete actions unavailable', function (): void {
    $entry = JournalEntry::factory()->create(['team_id' => $this->journalUiTeam->getKey()]);
    foreach ($this->journalUiPayload['lines'] as $line) {
        $entry->lines()->create($line);
    }
    $entry->post();
    expect(JournalEntryResource::canEdit($entry->fresh()))->toBeFalse()->and(JournalEntryResource::canDelete($entry->fresh()))->toBeFalse();
    Livewire::test(EditJournalEntry::class, ['record' => $entry->getRouteKey()])->assertForbidden();
    expect($entry->fresh()->is_posted)->toBeTrue()->and($entry->lines()->count())->toBe(3);
});

it('rejects an account instance whose team moved since it was loaded', function (): void {
    $stale = $this->journalUiDebit->fresh();
    $otherTeam = app(TeamManagementService::class)->createPersonalTeamForUser(User::factory()->create());
    $this->journalUiDebit->update(['team_id' => $otherTeam->getKey()]);
    $stale->description = 'Stale owner edit';
    expect(fn () => $stale->save())->toThrow(DomainException::class, 'team changed');
    expect($this->journalUiDebit->fresh()->description)->not->toBe('Stale owner edit');
});

it('rolls back an accounting line edit if a later line cannot be persisted', function (): void {
    $entry = JournalEntry::factory()->create(['team_id' => $this->journalUiTeam->getKey(), 'memo' => 'Original draft memo']);
    foreach ($this->journalUiPayload['lines'] as $line) {
        $entry->lines()->create($line);
    }
    $linesBefore = $entry->lines()->orderBy('id')->get()->map->getRawOriginal()->all();
    $events = JournalEntryLine::getEventDispatcher();
    JournalEntryLine::setEventDispatcher(clone $events);
    try {
        JournalEntryLine::updating(static function (JournalEntryLine $line): void {
            if ($line->isDirty('description') && $line->description === 'Synthetic refused label') {
                throw new DomainException('Synthetic line write refused.');
            }
        });
        $page = Livewire::test(EditJournalEntry::class, ['record' => $entry->getRouteKey()])->assertSuccessful();
        $keys = array_keys($page->get('data.lines'));
        $page->set('data.memo', 'Revised draft memo')
            ->set('data.lines.'.$keys[0].'.description', 'Synthetic revised label')
            ->set('data.lines.'.$keys[1].'.description', 'Synthetic refused label')
            ->call('save')->assertHasFormErrors(['lines']);
    } finally {
        JournalEntryLine::setEventDispatcher($events);
    }
    expect($entry->fresh()->memo)->toBe('Original draft memo')
        ->and($entry->fresh()->is_posted)->toBeFalse()
        ->and($entry->lines()->orderBy('id')->get()->map->getRawOriginal()->all())->toBe($linesBefore);
});

it('requires a signed-in accounting identity when a normal browser journal session has ended', function (): void {
    $entry = JournalEntry::factory()->create(['team_id' => $this->journalUiTeam->getKey()]);
    foreach ($this->journalUiPayload['lines'] as $line) {
        $entry->lines()->create($line);
    }
    $before = $entry->fresh()->getRawOriginal();
    Auth::guard('web')->logout();
    $request = request();
    $savedResolver = $request->getRouteResolver();
    $request->setRouteResolver(static fn () => new Route('POST', '/synthetic/journal', static fn () => null));
    try {
        expect(fn () => $entry->post())->toThrow(DomainException::class, 'Journal posting requires an authenticated team member.');
    } finally {
        $request->setRouteResolver($savedResolver);
    }

    expect($entry->fresh()->getRawOriginal())->toBe($before)
        ->and(JournalEntry::query()->where('is_posted', true)->count())->toBe(0);
});

it('keeps a journal unposted if an older account projection cannot supply a valid normal balance', function (): void {
    $entry = JournalEntry::factory()->create(['team_id' => $this->journalUiTeam->getKey()]);
    foreach ($this->journalUiPayload['lines'] as $line) {
        $entry->lines()->create($line);
    }
    $accountId = $this->journalUiDebit->getKey();
    $before = [$entry->fresh()->getRawOriginal(), $this->journalUiDebit->fresh()->getRawOriginal()];
    $events = Account::getEventDispatcher();
    Account::setEventDispatcher(clone $events);
    try {
        Account::retrieved(static function (Account $account) use ($accountId): void {
            if ($account->getKey() === $accountId) {
                $account->normal_balance = 'unknown legacy direction';
            }
        });
        expect(fn () => $entry->post())->toThrow(DomainException::class, 'Journal accounts must have a valid normal balance.');
    } finally {
        Account::setEventDispatcher($events);
    }
    expect([$entry->fresh()->getRawOriginal(), $this->journalUiDebit->fresh()->getRawOriginal()])->toBe($before)
        ->and(JournalEntry::query()->where('is_posted', true)->count())->toBe(0);
});

it('refuses validation of a previously open draft editor once its journal is posted', function (): void {
    $entry = JournalEntry::factory()->create(['team_id' => $this->journalUiTeam->getKey()]);
    foreach ($this->journalUiPayload['lines'] as $line) {
        $entry->lines()->create($line);
    }
    $editor = new class() extends EditJournalEntry
    {
        public function verifyDraft(): void
        {
            $this->beforeValidate();
        }
    };
    $editor->record = $entry->fresh();
    $editor->data = ['lines' => $this->journalUiPayload['lines']];
    $editor->verifyDraft();

    $entry->post();
    $editor->record = $entry->fresh();
    $before = $editor->record->getRawOriginal();
    try {
        $editor->verifyDraft();
        $this->fail('Posted journals must not pass draft form validation.');
    } catch (ValidationException $error) {
        expect($error->errors())->toBe(['data.lines' => ['Posted journal entries must be reversed instead of edited.']]);
    }

    expect($entry->fresh()->getRawOriginal())->toBe($before)
        ->and($entry->lines()->count())->toBe(3);
});

it('shows a deterministic badge for every supported journal type', function (): void {
    $expected = ['general' => 'gray', 'adjusting' => 'warning', 'closing' => 'danger', 'reversing' => 'info'];
    $records = collect(array_keys($expected))->mapWithKeys(fn (string $type): array => [
        $type => JournalEntry::factory()->create([
            'team_id' => $this->journalUiTeam->getKey(),
            'entry_type' => $type,
        ]),
    ]);

    $list = Livewire::test(ListJournalEntries::class)
        ->assertCanSeeTableRecords($records->values())
        ->assertCanRenderTableColumn('entry_type');
    foreach ($expected as $type => $color) {
        $list->assertTableColumnExists(
            'entry_type',
            fn (TextColumn $column): bool => $column->getState() === $type
                && $column->getColor($type) === $color,
            $records[$type],
        );
    }
    $list->assertTableColumnExists(
        'entry_type',
        fn (TextColumn $column): bool => $column->getColor('legacy') === 'gray',
    );
});
