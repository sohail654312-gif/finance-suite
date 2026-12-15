<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\XeroConnection;
use App\Services\XeroService;
use App\Support\PersistedTeamAccess;
use App\Support\ProviderOAuthGrant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class XeroController extends Controller
{
    public function __construct(private readonly XeroService $xero) {}

    public function connect(Request $request): JsonResponse
    {
        $state = ProviderOAuthGrant::issue($request, 'xero');

        return response()->json([
            'authorization_url' => $this->xero->getAuthorizationUrl($state),
        ]);
    }

    public function callback(Request $request): JsonResponse
    {
        $validated = $request->validate(['code' => ['required', 'string'], 'state' => ['required', 'string']]);

        $teamId = ProviderOAuthGrant::consume($request, 'xero', $validated['state']);
        $connection = $this->xero->handleCallback((int) $request->user()->id, $validated['code'], $teamId);

        return response()->json(['success' => true, 'tenant_id' => $connection->tenant_id]);
    }

    public function sync(Request $request, XeroConnection $connection): JsonResponse
    {
        abort_unless($connection->team_id === PersistedTeamAccess::requireWritableTeamId(), 403);

        $counts = $this->xero->sync($connection);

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
            'connections' => XeroConnection::where('team_id', PersistedTeamAccess::selectedTeamId() ?? -1)
                ->get(['id', 'tenant_id', 'status', 'last_synced_at']),
        ]);
    }

    public function removeConnection(Request $request, XeroConnection $connection): JsonResponse
    {
        abort_unless($connection->team_id === PersistedTeamAccess::requireWritableTeamId(), 403);

        $connection->delete();

        return response()->json(['success' => true]);
    }
}
