<?php

declare(strict_types=1);

namespace Liberu\Accounting\ConsolidationApi\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\ValidationException;
use Liberu\Accounting\Consolidation\Actions\AddConsolidationEntity;
use Liberu\Accounting\Consolidation\Actions\CreateConsolidationGroup;
use Liberu\Accounting\Consolidation\Actions\PrepareConsolidatedReport;
use Liberu\Accounting\Consolidation\Actions\PublishConsolidatedReport;
use Liberu\Accounting\Consolidation\Contracts\BookReportPreparer;
use Liberu\Accounting\Consolidation\Exceptions\InvalidConsolidation;
use Liberu\Accounting\Consolidation\Models\ConsolidationGroup;
use Liberu\Accounting\Consolidation\Queries\ConsolidationQuery;

final class ConsolidationController extends Controller
{
    public function index(ConsolidationQuery $query): JsonResponse
    {
        return response()->json(['data' => $query->forTeam($this->teamId())]);
    }

    public function store(Request $request, CreateConsolidationGroup $action): JsonResponse
    {
        $data = $request->validate(['group_ref' => ['required', 'string', 'max:160'], 'name' => ['required', 'string', 'max:200'], 'reporting_currency' => ['required', 'regex:/^[A-Z]{3}$/']]);

        return response()->json(['data' => $action->handle([...$data, 'team_id' => $this->teamId()])], 201);
    }

    public function entity(Request $request, string $group, AddConsolidationEntity $action): JsonResponse
    {
        try {
            return response()->json(['data' => $action->handle($this->group($group), $request->validate(['entity_ref' => ['required', 'string', 'max:160'], 'ownership_percent' => ['required', 'numeric', 'gt:0', 'lte:100']]))]);
        } catch (InvalidConsolidation $exception) {
            throw ValidationException::withMessages(['entity_ref' => $exception->getMessage()]);
        }
    }

    public function prepare(Request $request, string $group, PrepareConsolidatedReport $action): JsonResponse
    {
        $record = $this->group($group);
        try {
            if ($request->has('book_ids')) {
                $criteria = $request->validate([
                    'period' => ['required', 'string', 'max:40'],
                    'start_date' => ['required', 'date_format:Y-m-d'],
                    'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
                    'book_ids' => ['required', 'array', 'list', 'size:2'],
                    'book_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
                    'transaction_id' => ['required', 'integer', 'min:1'],
                    'reconciliation_id' => ['required', 'integer', 'min:1'],
                ]);

                return response()->json(['data' => app(BookReportPreparer::class)->prepare($record, $criteria)]);
            }

            return response()->json(['data' => $action->handle($record, $request->validate(['period' => ['required', 'string', 'max:40']]))]);
        } catch (InvalidConsolidation $exception) {
            throw ValidationException::withMessages(['report' => $exception->getMessage()]);
        }
    }

    public function publish(Request $request, string $group, PublishConsolidatedReport $action): JsonResponse
    {
        $record = $this->group($group);
        $data = $request->validate(['translation' => ['nullable', 'array']]);
        $actor = null;
        if ($record->hasBookReport()) {
            app(BookReportPreparer::class)->authorize($record);
            $actor = (string) $request->user()->getAuthIdentifier();
            if (($data['translation'] ?? []) === []) {
                $data = [];
            }
        }

        try {
            return response()->json(['data' => $action->handle($record, $data, $actor)]);
        } catch (InvalidConsolidation $exception) {
            throw ValidationException::withMessages(['report' => $exception->getMessage()]);
        }
    }

    private function group(string $id): ConsolidationGroup
    {
        return ConsolidationGroup::query()->where('team_id', $this->teamId())->findOrFail($id);
    }

    private function teamId(): int
    {
        return (int) (auth()->user()?->current_team_id ?? auth()->user()?->currentTeam?->getKey() ?? 0);
    }
}
