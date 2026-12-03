<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\ApprovalRules;

use App\Filament\App\Resources\ApprovalRules\Pages\CreateApprovalRule;
use App\Filament\App\Resources\ApprovalRules\Pages\EditApprovalRule;
use App\Filament\App\Resources\ApprovalRules\Pages\ListApprovalRules;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRule;
use App\Models\Team;
use App\Support\PersistedTeamAccess;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Spatie\Permission\Models\Role;

class ApprovalRuleResource extends Resource
{
    protected static string|\UnitEnum|null $navigationGroup = 'Accounting';

    #[\Override]
    protected static ?string $model = ApprovalRule::class;

    // ApprovalRule has no `team()` relation (see App\Models\ApprovalRule), so
    // Filament's automatic tenant scope/stamp — which requires that relation —
    // can't apply here. Scope + stamp team_id manually below instead.
    protected static bool $isScopedToTenant = false;

    #[\Override]
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-shield-check';

    /** @return Builder<ApprovalRule> */
    #[\Override]
    public static function getEloquentQuery(): Builder
    {
        return ApprovalRule::query()->where('team_id', PersistedTeamAccess::selectedTeamId() ?? -1);
    }

    public static function managedTeamId(): ?int
    {
        $teamId = PersistedTeamAccess::selectedTeamId(write: true);
        if ($teamId === null) {
            return null;
        }
        $actorId = auth()->id();

        return Team::query()->whereKey($teamId)->where('user_id', $actorId)->exists()
            || DB::table('team_user')->where('team_id', $teamId)->where('user_id', $actorId)->where('role', 'admin')->exists()
                ? $teamId : null;
    }

    public static function canCreate(): bool
    {
        return self::managedTeamId() !== null && parent::canCreate();
    }

    public static function canEdit(Model $record): bool
    {
        $teamId = self::managedTeamId();

        return $teamId !== null && (int) $record->getAttribute('team_id') === $teamId && parent::canEdit($record);
    }

    public static function canDelete(Model $record): bool
    {
        return self::canEdit($record) && ! ApprovalRequest::where('rule_id', $record->getKey())->exists() && parent::canDelete($record);
    }

    public static function canDeleteAny(): bool
    {
        return self::managedTeamId() !== null && parent::canDeleteAny();
    }

    /** @return array<string, string> */
    private static function roleOptions(): array
    {
        $teamId = PersistedTeamAccess::selectedTeamId() ?? -1;

        return Role::query()->where('guard_name', 'web')->where(fn ($query) => $query->whereNull('team_id')->orWhere('team_id', $teamId))
            ->orderBy('name')->pluck('name', 'name')->all();
    }

    private static function roleExists(): Exists
    {
        $teamId = PersistedTeamAccess::selectedTeamId() ?? -1;

        return Rule::exists('roles', 'name')->where('guard_name', 'web')
            ->where(fn ($query) => $query->whereNull('team_id')->orWhere('team_id', $teamId));
    }

    /**
     * @return array<string, string>
     */
    private static function approvableTypeOptions(): array
    {
        // Values must match `class_basename($this)` in App\Concerns\Approvable::submitForApproval,
        // which is what ApprovalRule::matchFor() compares against — not the morph class.
        return [
            'Invoice' => 'Invoice',
            'Bill' => 'Bill',
            'BillPayment' => 'Supplier payment posting',
            'Expense' => 'Expense',
            'JournalEntry' => 'Journal Entry',
            'PurchaseRequest' => 'Purchase Request',
        ];
    }

    #[\Override]
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('approvable_type')
                    ->options(self::approvableTypeOptions())
                    ->rules([Rule::in(array_keys(self::approvableTypeOptions()))])
                    ->required(),
                TextInput::make('min_amount')
                    ->numeric()
                    ->rules(['regex:/^(?:0|[1-9]\d{0,12})(?:\.\d{1,2})?$/D'])
                    ->default(0)
                    ->required(),
                Select::make('steps')
                    ->label('Approval steps (in order)')
                    ->options(fn (): array => self::roleOptions())
                    ->multiple()
                    ->rules(fn (): array => ['array', 'list', self::roleExists()])
                    ->required(),
                TextInput::make('deadline_days')
                    ->integer()->minValue(1)
                    ->nullable(),
                Select::make('fallback_role')
                    ->options(fn (): array => self::roleOptions())
                    ->rules(fn (): array => [self::roleExists()])
                    ->nullable(),
                Toggle::make('is_active')
                    ->default(true),
            ]);
    }

    #[\Override]
    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('approvable_type')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('min_amount')
                    ->sortable(),
                TextColumn::make('deadline_days')
                    ->sortable(),
                TextColumn::make('fallback_role')
                    ->searchable(),
                IconColumn::make('is_active')
                    ->boolean(),
            ])
            ->filters([
                //
            ])
            ->recordActions([
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()->fetchSelectedRecords()->authorizeIndividualRecords(fn (ApprovalRule $record): bool => static::canDelete($record)),
                ]),
            ]);
    }

    #[\Override]
    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    #[\Override]
    public static function getPages(): array
    {
        return [
            'index' => ListApprovalRules::route('/'),
            'create' => CreateApprovalRule::route('/create'),
            'edit' => EditApprovalRule::route('/{record}/edit'),
        ];
    }
}
