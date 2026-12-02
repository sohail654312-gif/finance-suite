<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\GeneralLedgerService;
use App\Services\NativeControlReconciliationService;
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
        $date = $request->date('date') ?? now();

        return response()->json($this->ledger->getTrialBalance($date)->values());
    }

    public function balances(Request $request): JsonResponse
    {
        $start = $request->date('start_date') ?? now()->startOfYear();
        $end = $request->date('end_date') ?? now();

        return response()->json($this->ledger->getAccountBalances($start, $end)->values());
    }

    public function controls(Request $request, NativeControlReconciliationService $controls): JsonResponse
    {
        $data = $request->validate(['as_of' => 'sometimes|date_format:Y-m-d', 'team_id' => 'prohibited', 'control_balance' => 'prohibited']);

        return response()->json($controls->snapshot($data['as_of'] ?? today()->toDateString()));
    }
}
