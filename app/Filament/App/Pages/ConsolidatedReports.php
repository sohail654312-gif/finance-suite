<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

use App\Models\ConsolidationGroup;
use App\Services\ConsolidationService;
use App\Services\FinancialReportSnapshot;
use App\Support\PersistedTeamAccess;
use Carbon\Carbon;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Group-level consolidated financial statements. Pick a consolidation group +
 * period and see combined / eliminations / consolidated P&L, balance sheet, and
 * cash flow. Readers require independent current access to every included team.
 */
/**
 * @property-read Schema $form
 */
class ConsolidatedReports extends Page
{
    #[\Override]
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-building-office-2';

    #[\Override]
    protected static ?string $title = 'Consolidated Reports';

    protected static string|\UnitEnum|null $navigationGroup = 'Reports';

    #[\Override]
    protected string $view = 'filament.app.pages.consolidated-reports';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** @var array<string, mixed>|null */
    public ?array $profitAndLoss = null;

    /** @var array<string, mixed>|null */
    public ?array $balanceSheet = null;

    /** @var array<string, mixed>|null */
    public ?array $cashFlow = null;

    public function mount(): void
    {
        $this->form->fill([
            'start_date' => now()->startOfYear()->toDateString(),
            'end_date' => now()->endOfYear()->toDateString(),
        ]);
    }

    /**
     * Group membership never grants access to another team's books.
     *
     * @return array<int, string>
     */
    public function visibleGroups(): array
    {
        $teamIds = PersistedTeamAccess::authorizedTeamIds();

        return ConsolidationGroup::whereIn('owner_team_id', $teamIds)->whereHas('members')
            ->whereDoesntHave('members', fn ($q) => $q->whereNotIn('teams.id', $teamIds))
            ->pluck('name', 'id')
            ->all();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('consolidation_group_id')
                    ->label('Consolidation group')
                    ->options(fn (): array => $this->visibleGroups())
                    ->required(),
                DatePicker::make('start_date')->required(),
                DatePicker::make('end_date')->required()->afterOrEqual('start_date'),
            ])
            ->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Group::make([
                EmbeddedSchema::make('form'),
                Actions::make([
                    Action::make('generate')
                        ->label('Generate')
                        ->action(fn () => $this->generate()),
                ]),
            ]),
        ]);
    }

    public function generate(): void
    {
        // Discard errors from the previous attempt; this submission is revalidated below.
        $this->resetValidation();
        $this->profitAndLoss = $this->balanceSheet = $this->cashFlow = null;
        $data = $this->data ?? [];
        $groupId = (int) ($data['consolidation_group_id'] ?? 0);

        // Only produce a report for a group the user may actually see.
        if (! array_key_exists($groupId, $this->visibleGroups())) {
            return;
        }

        $data = Validator::make(['data' => $data], [
            'data.start_date' => ['required', 'date_format:Y-m-d'],
            'data.end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:data.start_date'],
        ])->validate()['data'];
        $start = Carbon::parse($data['start_date']);
        $end = Carbon::parse($data['end_date']);

        try {
            DB::transaction(function () use ($groupId, $start, $end): void {
                $group = ConsolidationGroup::query()->whereKey($groupId)->sharedLock()->firstOrFail();
                if (! array_key_exists($groupId, $this->visibleGroups())) {
                    return;
                }
                $memberIds = $group->members()->pluck('teams.id')->map(fn ($id): int => (int) $id)->all();
                app(FinancialReportSnapshot::class)->read($memberIds, function () use ($group, $start, $end): void {
                    $service = app(ConsolidationService::class);
                    // Assign only after all three reports succeed.
                    $profitAndLoss = $service->consolidatedProfitAndLoss($group, $start, $end);
                    $balanceSheet = $service->consolidatedBalanceSheet($group, $end);
                    $cashFlow = $service->consolidatedCashFlow($group, $start, $end);
                    $this->profitAndLoss = $profitAndLoss;
                    $this->balanceSheet = $balanceSheet;
                    $this->cashFlow = $cashFlow;
                });
            });
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['data.consolidation_group_id' => $exception->getMessage()]);
        }
    }
}
