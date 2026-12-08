<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\BankLedgerReconciliation;
use App\Services\FinancialStatementService;
use App\Services\GeneralLedgerService;
use App\Services\NativeControlReconciliationService;
use App\Support\PersistedTeamAccess;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Read-only general-ledger reporting endpoints.
 */
class GeneralLedgerController extends Controller
{
    public function __construct(private readonly GeneralLedgerService $ledger) {}

    public function trialBalance(Request $request): JsonResponse
    {
        $request->validate(['date' => 'sometimes|date_format:Y-m-d', 'team_id' => 'prohibited']);
        $date = $request->date('date') ?? now();

        return response()->json($this->ledger->getTrialBalance($date)->values());
    }

    public function balances(Request $request): JsonResponse
    {
        $request->validate(['start_date' => 'sometimes|date_format:Y-m-d', 'end_date' => 'sometimes|date_format:Y-m-d', 'team_id' => 'prohibited']);
        $start = $request->date('start_date') ?? now()->startOfYear();
        $end = $request->date('end_date') ?? now();
        $request->validate(['end_date' => 'sometimes|after_or_equal:'.$start->toDateString()]);

        return response()->json($this->ledger->getAccountBalances($start, $end)->values());
    }

    public function controls(Request $request, NativeControlReconciliationService $controls): JsonResponse
    {
        $data = $request->validate(['as_of' => 'sometimes|date_format:Y-m-d', 'team_id' => 'prohibited', 'control_balance' => 'prohibited']);

        return response()->json($controls->snapshot($data['as_of'] ?? today()->toDateString()));
    }

    public function bankReconciliation(Request $request, int $statement, BankLedgerReconciliation $reconciliation): JsonResponse
    {
        $request->validate(['team_id' => 'prohibited', 'account_id' => 'prohibited', 'currency' => 'prohibited']);

        try {
            return response()->json($reconciliation->review($statement));
        } catch (DomainException $exception) {
            abort(422, $exception->getMessage());
        }
    }

    public function cashFlow(Request $request, FinancialStatementService $statements): JsonResponse
    {
        $request->validate(['start_date' => 'sometimes|date_format:Y-m-d', 'end_date' => 'sometimes|date_format:Y-m-d', 'team_id' => 'prohibited', 'currency' => 'prohibited']);
        $teamId = PersistedTeamAccess::selectedTeamId();
        abort_if($teamId === null, 403);

        return response()->json($statements->withTeam($teamId)->cashFlowStatement(
            $request->date('start_date') ?? now()->startOfYear(), $request->date('end_date') ?? now()));
    }
}
