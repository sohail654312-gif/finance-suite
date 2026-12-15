<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\QboConnection;
use App\Services\QuickBooksService;
use App\Support\PersistedTeamAccess;
use App\Support\ProviderOAuthGrant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class QboController extends Controller
{
    public function __construct(private readonly QuickBooksService $qbo) {}

    /**
     * Begin the OAuth 2.0 flow — return the Intuit authorization URL for the client to open.
     */
    public function connect(Request $request): JsonResponse
    {
        $state = ProviderOAuthGrant::issue($request, 'qbo');

        return response()->json([
            'authorization_url' => $this->qbo->getAuthorizationUrl($state),
        ]);
    }

    /**
     * OAuth callback — exchange the code for tokens and store the connection.
     */
    public function callback(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string'],
            'realmId' => ['required', 'string'],
            'state' => ['required', 'string'],
        ]);

        $teamId = ProviderOAuthGrant::consume($request, 'qbo', $validated['state']);
        $connection = $this->qbo->handleCallback((int) $request->user()->id, $validated['code'], $validated['realmId'], $teamId);

        return response()->json([
            'success' => true,
            'realm_id' => $connection->realm_id,
        ]);
    }

    /**
     * @return JsonResponse list of the authenticated user's QBO connections
     */
    public function listConnections(Request $request): JsonResponse
    {
        return response()->json([
            'connections' => QboConnection::where('team_id', PersistedTeamAccess::selectedTeamId() ?? -1)
                ->get(['id', 'realm_id', 'status', 'last_synced_at']),
        ]);
    }

    /**
     * Pull invoices from QBO into the local ledger.
     */
    public function sync(Request $request, QboConnection $connection): JsonResponse
    {
        abort_unless($connection->team_id === PersistedTeamAccess::requireWritableTeamId(), 403);

        $counts = $this->qbo->sync($connection);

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

    public function removeConnection(Request $request, QboConnection $connection): JsonResponse
    {
        abort_unless($connection->team_id === PersistedTeamAccess::requireWritableTeamId(), 403);

        abort_unless($connection->delete(), 409, 'QuickBooks connection could not be disconnected.');

        return response()->json(['success' => true]);
    }
}
