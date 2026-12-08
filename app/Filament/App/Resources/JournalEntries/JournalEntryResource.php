<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\JournalEntries;

use App\Exceptions\ApprovalDeniedException;
use App\Filament\App\Resources\JournalEntries\Pages\CreateJournalEntry;
use App\Filament\App\Resources\JournalEntries\Pages\EditJournalEntry;
use App\Filament\App\Resources\JournalEntries\Pages\ListJournalEntries;
use App\Models\Account;
use App\Models\JournalEntry;
use App\Rules\DoubleEntryValidator;
use App\Support\PersistedTeamAccess;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\Rule;

class JournalEntryResource extends Resource
{
    protected static bool $isScopedToTenant = false;

    /** @return Builder<JournalEntry> */
    public static function getEloquentQuery(): Builder
    {
        return JournalEntry::query()->with('lines')->where('team_id', PersistedTeamAccess::selectedTeamId() ?? -1);
    }

    public static function canCreate(): bool
    {
        return PersistedTeamAccess::selectedTeamId(write: true) !== null && parent::canCreate();
    }

    public static function canEdit(Model $record): bool
    {
        return $record instanceof JournalEntry && $record->generated_source === null && ! $record->is_posted && PersistedTeamAccess::canWriteRecord($record) && parent::canEdit($record);
    }

    public static function canDelete(Model $record): bool
    {
        return $record instanceof JournalEntry && $record->generated_source === null && ! $record->is_posted && PersistedTeamAccess::canWriteRecord($record) && parent::canDelete($record);
    }

    private static function displayAmount(string $amount): string
    {
        return preg_replace('/(?<=\d)(?=(?:\d{3})+\.)/', ',', $amount) ?? $amount;
    }

    #[\Override]
    protected static ?string $model = JournalEntry::class;

    #[\Override]
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-document-text';

    #[\Override]
    protected static ?string $navigationLabel = 'Journal Entries';

    #[\Override]
    protected static string|\UnitEnum|null $navigationGroup = 'Accounting';

    #[\Override]
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Entry Details')
                    ->schema([
                        Grid::make(3)
                            ->schema([
                                TextInput::make('entry_number')
                                    ->label('Entry Number')
                                    ->disabled()
                                    ->dehydrated(false)
                                    ->default(fn (): string => 'Auto-generated'),
                                DatePicker::make('entry_date')
                                    ->label('Entry Date')
                                    ->required()
                                    ->default(now()),
                                Select::make('entry_type')
                                    ->label('Entry Type')
                                    ->options([
                                        'general' => 'General Journal',
                                        'adjusting' => 'Adjusting Entry',
                                        'closing' => 'Closing Entry',
                                        'reversing' => 'Reversing Entry',
                                    ])
                                    ->default('general')
                                    ->required(),
                            ]),
                        Grid::make(2)
                            ->schema([
                                Select::make('cash_flow_activity')
                                    ->label('Cash-flow activity')
                                    ->options(['operating' => 'Operating', 'investing' => 'Investing', 'financing' => 'Financing'])
                                    ->rules(['nullable', 'in:operating,investing,financing'])
                                    ->disabled(fn (?JournalEntry $record): bool => $record !== null && $record->is_posted)
                                    ->helperText('Classify cash postings. Split cash transactions involving different activities into separate journals; unclassified cash is reported for review.'),
                                TextInput::make('reference_number')
                                    ->label('Reference Number')
                                    ->maxLength(255),
                                Textarea::make('memo')
                                    ->label('Memo')
                                    ->rows(2)
                                    ->columnSpanFull(),
                            ]),
                    ]),

                Section::make('Journal Entry Lines')
                    ->schema([
                        Repeater::make('lines')
                            ->relationship('lines')
                            ->schema([
                                Grid::make(12)
                                    ->schema([
                                        Select::make('account_id')
                                            ->label('Account')
                                            ->options(fn () => Account::where('team_id', PersistedTeamAccess::selectedTeamId() ?? -1)->where('is_active', true)
                                                ->whereDoesntHave('children')
                                                ->orderBy('account_number')
                                                ->get()
                                                ->mapWithKeys(fn ($account): array => [$account->id => $account->account_number.' - '.$account->account_name]))
                                            ->required()
                                            ->rules(fn (): array => [Rule::exists('accounts', 'id')->where('team_id', PersistedTeamAccess::selectedTeamId() ?? -1)->where('is_active', true)])
                                            ->searchable()
                                            ->preload()
                                            ->columnSpan(4),
                                        TextInput::make('debit_amount')
                                            ->label('Debit')
                                            ->numeric()
                                            ->default(0)
                                            ->step('0.01')
                                            ->live()
                                            ->afterStateUpdated(fn ($state, callable $set) => $state > 0 ? $set('credit_amount', 0) : null
                                            )
                                            ->columnSpan(2),
                                        TextInput::make('credit_amount')
                                            ->label('Credit')
                                            ->numeric()
                                            ->default(0)
                                            ->step('0.01')
                                            ->live()
                                            ->afterStateUpdated(fn ($state, callable $set) => $state > 0 ? $set('debit_amount', 0) : null
                                            )
                                            ->columnSpan(2),
                                        TextInput::make('description')
                                            ->label('Description')
                                            ->maxLength(255)
                                            ->columnSpan(4),
                                    ]),
                            ])
                            ->columns(1)
                            ->defaultItems(2)
                            ->minItems(2)
                            ->addActionLabel('Add Line')
                            ->reorderable(false)
                            ->columnSpanFull(),

                        Grid::make(2)
                            ->schema([
                                Placeholder::make('total_debits')
                                    ->label('Total Debits')
                                    ->content(function ($get): HtmlString {
                                        $lines = $get('lines') ?? [];
                                        $totals = DoubleEntryValidator::totals($lines);

                                        return new HtmlString('<span class="text-lg font-bold">'.($totals === null ? 'Invalid amount' : self::displayAmount($totals['debits'])).'</span>');
                                    }),
                                Placeholder::make('total_credits')
                                    ->label('Total Credits')
                                    ->content(function ($get): HtmlString {
                                        $lines = $get('lines') ?? [];
                                        $totals = DoubleEntryValidator::totals($lines);

                                        return new HtmlString('<span class="text-lg font-bold">'.($totals === null ? 'Invalid amount' : self::displayAmount($totals['credits'])).'</span>');
                                    }),
                                Placeholder::make('balance')
                                    ->label('Difference')
                                    ->content(function ($get): HtmlString {
                                        $lines = $get('lines') ?? [];
                                        $totals = DoubleEntryValidator::totals($lines);
                                        $diff = $totals === null ? null : bcsub($totals['debits'], $totals['credits'], 2);
                                        $color = $diff !== null && bccomp($diff, '0.00', 2) === 0 ? 'text-green-600' : 'text-red-600';

                                        return new HtmlString('<span class="text-lg font-bold '.$color.'">'.($diff === null ? 'Invalid amount' : self::displayAmount($diff)).'</span>');
                                    })
                                    ->columnSpanFull(),
                            ]),
                    ]),
            ]);
    }

    #[\Override]
    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('entry_number')
                    ->label('Entry #')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('entry_date')
                    ->label('Date')
                    ->date()
                    ->sortable(),
                TextColumn::make('entry_type')
                    ->label('Type')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'general' => 'gray',
                        'adjusting' => 'warning',
                        'closing' => 'danger',
                        'reversing' => 'info',
                        default => 'gray',
                    }),
                TextColumn::make('reference_number')
                    ->label('Reference')
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('memo')
                    ->label('Memo')
                    ->limit(30)
                    ->toggleable(),
                TextColumn::make('total_debits')
                    ->label('Amount')
                    ->getStateUsing(fn (JournalEntry $record): string => self::displayAmount(
                        DoubleEntryValidator::totals($record->lines)['debits'] ?? '0.00',
                    )),
                IconColumn::make('is_posted')
                    ->boolean()
                    ->label('Posted')
                    ->trueIcon('heroicon-o-check-circle')
                    ->falseIcon('heroicon-o-x-circle'),
                TextColumn::make('posted_at')
                    ->label('Posted At')
                    ->dateTime()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('entry_type')
                    ->options([
                        'general' => 'General Journal',
                        'adjusting' => 'Adjusting Entry',
                        'closing' => 'Closing Entry',
                        'reversing' => 'Reversing Entry',
                    ]),
                SelectFilter::make('is_posted')
                    ->label('Status')
                    ->options([
                        1 => 'Posted',
                        0 => 'Unposted',
                    ]),
            ])
            ->recordActions([
                EditAction::make(),
                Action::make('submitForApproval')
                    ->label('Submit for approval')
                    ->requiresConfirmation()
                    ->visible(fn (JournalEntry $record): bool => $record->generated_source === null && ! $record->is_posted && PersistedTeamAccess::canWriteRecord($record))
                    ->action(function (JournalEntry $record): void {
                        try {
                            $record->submitForApproval();
                            Notification::make()->title('Approval submission processed')->success()->send();
                        } catch (ApprovalDeniedException|\DomainException $exception) {
                            Notification::make()->title('Cannot submit journal')->body($exception->getMessage())->danger()->send();
                        }
                    }),
                Action::make('post')
                    ->icon('heroicon-o-arrow-up-circle')
                    ->color('success')
                    ->requiresConfirmation()
                    ->visible(fn (JournalEntry $record): bool => $record->generated_source === null && ! $record->is_posted && PersistedTeamAccess::canWriteRecord($record))
                    ->action(function ($record): void {
                        try {
                            $record->post();
                            Notification::make()
                                ->title('Journal entry posted successfully')
                                ->success()
                                ->send();
                        } catch (\Exception $e) {
                            Notification::make()
                                ->title('Error posting journal entry')
                                ->body($e->getMessage())
                                ->danger()
                                ->send();
                        }
                    }),
                Action::make('submitReversalForApproval')
                    ->label('Submit reversal for review')
                    ->requiresConfirmation()
                    ->modalDescription('An independent reviewer can inspect the original reference and reversing lines in Pending Approvals. Use Reverse after approval.')
                    ->visible(fn (JournalEntry $record): bool => $record->is_posted && $record->supportsReversalReview() && PersistedTeamAccess::canWriteRecord($record))
                    ->action(function (JournalEntry $record): void {
                        try {
                            $draft = $record->submitReversalForApproval();
                            Notification::make()->title('Reversal '.$draft->entry_number.' submitted for review')->success()->send();
                        } catch (\RuntimeException|\DomainException $exception) {
                            Notification::make()->title('Cannot submit reversal')->body($exception->getMessage())->danger()->send();
                        }
                    }),
                Action::make('reverse')
                    ->icon('heroicon-o-arrow-down-circle')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->visible(fn (JournalEntry $record): bool => $record->generated_source === null && $record->is_posted && PersistedTeamAccess::canWriteRecord($record))
                    ->action(function ($record): void {
                        try {
                            $record->reverse();
                            Notification::make()
                                ->title('Journal entry reversed successfully')
                                ->success()
                                ->send();
                        } catch (\Exception $e) {
                            Notification::make()
                                ->title('Error reversing journal entry')
                                ->body($e->getMessage())
                                ->danger()
                                ->send();
                        }
                    }),
                DeleteAction::make()
                    ->visible(fn (JournalEntry $record): bool => $record->generated_source === null && ! $record->is_posted),
            ])
            ->defaultSort('entry_date', 'desc');
    }

    #[\Override]
    public static function getPages(): array
    {
        return [
            'index' => ListJournalEntries::route('/'),
            'create' => CreateJournalEntry::route('/create'),
            'edit' => EditJournalEntry::route('/{record}/edit'),
        ];
    }
}
