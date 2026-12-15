<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SageConnection;
use App\Services\SageService;
use App\Support\PersistedTeamAccess;
use App\Support\ProviderOAuthGrant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SageController extends Controller
{
    public function __construct(private readonly SageService $sage) {}

    public function connect(Request $request): JsonResponse
    {
        $state = ProviderOAuthGrant::issue($request, 'sage');

        return response()->json([
            'authorization_url' => $this->sage->getAuthorizationUrl($state),
        ]);
    }

    public function callback(Request $request): JsonResponse
    {
        $validated = $request->validate(['code' => ['required', 'string'], 'state' => ['required', 'string']]);

        $teamId = ProviderOAuthGrant::consume($request, 'sage', $validated['state']);
        $connection = $this->sage->handleCallback((int) $request->user()->id, $validated['code'], $teamId);

        return response()->json(['success' => true, 'business_id' => $connection->business_id]);
    }

    public function sync(Request $request, SageConnection $connection): JsonResponse
    {
        abort_unless($connection->team_id === PersistedTeamAccess::requireWritableTeamId(), 403);

        $counts = $this->sage->sync($connection);

        return response()->json([
            'success' => true,
            'customers_synced' => $counts['customers'],
            'vendors_synced' => $counts['vendors'],
            'invoices_synced' => $counts['invoices'],
            'accounts_synced' => $counts['accounts'],
            'bills_synced' => $counts['bills'],
            'payments_synced' => $counts['payments'],
            'estimates_synced' => $counts['estimates'],
            'credit_memos_synced' => $counts['credit_memos'],
            'transactions_synced' => $counts['transactions'],
        ]);
    }

    public function listConnections(Request $request): JsonResponse
    {
        return response()->json([
            'connections' => SageConnection::where('team_id', PersistedTeamAccess::selectedTeamId() ?? -1)
                ->get(['id', 'business_id', 'status', 'last_synced_at']),
        ]);
    }

    public function removeConnection(Request $request, SageConnection $connection): JsonResponse
    {
        abort_unless($connection->team_id === PersistedTeamAccess::requireWritableTeamId(), 403);

        $connection->delete();

        return response()->json(['success' => true]);
    }
}
