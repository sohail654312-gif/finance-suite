<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BankAccountBalance;
use App\Models\BankConnection;
use App\Models\BankFeedTransaction;
use App\Models\Transaction;
use App\Services\WiseService;
use App\Support\PersistedTeamAccess;
use App\Support\ProviderOAuthGrant;
use DateTimeImmutable;
use Exception;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Throwable;

class WiseController extends Controller
{
    public function __construct(protected WiseService $wiseService) {}

    /**
     * Redirect the user to Wise's OAuth authorization page
     */
    public function redirectToWise(Request $request): JsonResponse
    {
        $state = ProviderOAuthGrant::issue($request, 'wise');

        try {
            $authorizationUrl = $this->wiseService->getAuthorizationUrl($state);

            return response()->json([
                'success' => true,
                'authorization_url' => $authorizationUrl,
            ]);
        } catch (Exception $e) {
            Log::error('Failed to generate Wise authorization URL', [
                'user_id' => $request->user()->id,
                'exception_class' => $e::class,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to generate authorization URL',
            ], 500);
        }
    }

    /**
     * Handle the OAuth callback from Wise and store the connection
     */
    public function handleCallback(Request $request): JsonResponse
    {
        $request->validate(['code' => ['nullable', 'string'], 'state' => ['nullable', 'string']]);
        $code = $request->input('code');
        $state = $request->input('state');

        if (! $code) {
            return response()->json([
                'success' => false,
                'message' => 'Authorization code missing',
            ], 400);
        }

        $teamId = ProviderOAuthGrant::consume($request, 'wise', $state ?? '', invalidStatus: 422);

        DB::beginTransaction();
        try {
            $user = $request->user();
            $tokenData = $this->wiseService->exchangeAuthorizationCode($code);
            if (! is_string($tokenData['access_token'] ?? null) || trim($tokenData['access_token']) === ''
                || (isset($tokenData['refresh_token']) && ! is_string($tokenData['refresh_token']))
                || (isset($tokenData['expires_in']) && (filter_var($tokenData['expires_in'], FILTER_VALIDATE_INT) === false || (int) $tokenData['expires_in'] < 1))) {
                throw new InvalidArgumentException('The provider did not return valid connection credentials.');
            }

            // An omitted provider lifetime remains unknown, not a guessed expiry.
            $expiresAt = null;
            if (isset($tokenData['expires_in'])) {
                $expiresAt = now()->addSeconds((int) $tokenData['expires_in']);
            }

            $connection = BankConnection::create([
                'user_id' => $user->id,
                'team_id' => $teamId,
                'bank_id' => 'wise',
                'institution_name' => 'Wise',
                'wise_access_token' => $tokenData['access_token'],
                'wise_refresh_token' => $tokenData['refresh_token'] ?? null,
                'wise_token_expires_at' => $expiresAt,
                'status' => 'active',
            ]);

            if (! $connection->exists) {
                throw new RuntimeException('The local bank connection could not be saved.');
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Wise account connected successfully',
                'connection' => [
                    'id' => $connection->id,
                    'institution_name' => $connection->institution_name,
                    'status' => $connection->status,
                    'created_at' => $connection->created_at,
                ],
            ], 201);
        } catch (Exception $e) {
            DB::rollBack();
            Log::error('Failed to store Wise connection', [
                'user_id' => $request->user()?->id,
                'exception_class' => $e::class,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to connect Wise account',
            ], 500);
        }
    }

    /**
     * List all Wise connections for the authenticated user
     */
    public function listConnections(Request $request): JsonResponse
    {
        $teamId = PersistedTeamAccess::selectedTeamId();
        abort_if($teamId === null, 403);

        try {
            $connections = BankConnection::where('team_id', $teamId)
                ->where('bank_id', 'wise')
                ->select([
                    'id',
                    'institution_name',
                    'status',
                    'last_synced_at',
                    'created_at',
                    'updated_at',
                ])
                ->orderBy('created_at', 'desc')
                ->get();

            return response()->json([
                'success' => true,
                'connections' => $connections,
            ]);
        } catch (Exception $e) {
            Log::error('Failed to list Wise connections', [
                'user_id' => $request->user()->id,
                'exception_class' => $e::class,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to retrieve connections',
            ], 500);
        }
    }

    /**
     * Get profiles and balances for a Wise connection
     */
    public function getAccounts(Request $request, BankConnection $connection): JsonResponse
    {
        try {
            if ($connection->bank_id !== 'wise' || ! PersistedTeamAccess::canWriteRecord($connection)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized',
                ], 403);
            }

            if ($connection->status !== 'active') {
                return response()->json([
                    'success' => false,
                    'message' => 'Connection is not active',
                ], 400);
            }

            $syncedAccounts = DB::transaction(function () use ($connection): array {
                $profiles = $this->wiseService->getProfiles($connection);
                if (! array_is_list($profiles)) {
                    throw new InvalidArgumentException('Wise profile snapshots must be a list.');
                }
                $accounts = [];
                $seenProfiles = [];

                foreach ($profiles as $profile) {
                    if (! is_array($profile)) {
                        throw new InvalidArgumentException('Wise profiles require a valid identity.');
                    }
                    $profileId = self::snapshotId($profile['id'] ?? null);
                    $type = $profile['type'] ?? 'personal';
                    if ($profileId === null || isset($seenProfiles[$profileId]) || ! in_array($type, ['personal', 'business'], true)) {
                        throw new InvalidArgumentException('Wise profiles require a unique identity and supported type.');
                    }
                    $seenProfiles[$profileId] = true;
                    $balances = $this->wiseService->getBalances($connection, $profileId);
                    if (! array_is_list($balances)) {
                        throw new InvalidArgumentException('Wise account snapshots must be a list.');
                    }
                    foreach ($balances as $balance) {
                        $account = $this->snapshotBalance($balance, $connection, $profileId, $type, $accounts);
                        $accounts[$account['id']] = $account;
                    }
                }

                return array_values($accounts);
            });

            return response()->json([
                'success' => true,
                'message' => 'Accounts synced successfully',
                'accounts' => $syncedAccounts,
            ]);
        } catch (Throwable $e) {
            Log::error('Failed to get Wise accounts', [
                'connection_id' => $connection->id,
                'exception_class' => $e::class,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to get accounts',
            ], 500);
        }
    }

    private static function snapshotId(mixed $value): ?int
    {
        if (! is_int($value) && (! is_string($value) || ! ctype_digit($value))) {
            return null;
        }
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $id === false ? null : $id;
    }

    private function snapshotBalance(mixed $balance, BankConnection $connection, int $profileId, string $type, array $accounts): array
    {
        if (! is_array($balance)) {
            throw new InvalidArgumentException('Wise balance data must be a record.');
        }
        $currency = $balance['currency'] ?? null;
        $amount = is_array($balance['amount'] ?? null) ? ($balance['amount']['value'] ?? null) : null;
        $amountCurrency = $balance['amount']['currency'] ?? $currency;
        $id = self::snapshotId($balance['id'] ?? null);
        if ((isset($balance['id']) && $id === null)
            || ! is_string($currency) || preg_match('/^[A-Z]{3}$/D', $currency) !== 1 || $amountCurrency !== $currency
            || (! is_int($amount) && ! is_float($amount) && ! is_string($amount))
            || preg_match('/^-?\d{1,13}(?:\.\d{1,2})?$/D', (string) $amount) !== 1) {
            throw new InvalidArgumentException('Wise balances require a valid identity, currency and amount to exact cents.');
        }
        $amount = bcadd((string) $amount, '0', 2);
        $stored = BankAccountBalance::updateOrCreate(
            ['bank_connection_id' => $connection->id, 'plaid_account_id' => 'wise_'.$profileId.'_'.($id ?? $currency)],
            ['account_name' => $type.' - '.$currency, 'account_type' => $type, 'account_subtype' => null,
                'current_balance' => $amount, 'available_balance' => $amount, 'iso_currency_code' => $currency, 'last_updated_at' => now()],
        );
        if (isset($accounts[$stored->id])) {
            throw new InvalidArgumentException('Wise snapshots cannot contain a repeated balance identity.');
        }

        return ['id' => $stored->id, 'wise_profile_id' => $profileId, 'wise_balance_id' => $id,
            'account_name' => $stored->account_name, 'account_type' => $stored->account_type,
            'current_balance' => $stored->current_balance, 'currency' => $stored->iso_currency_code];
    }

    /**
     * Sync transfers for a Wise connection
     */
    public function syncTransactions(Request $request, BankConnection $connection): JsonResponse
    {
        try {
            if ($connection->bank_id !== 'wise' || ! PersistedTeamAccess::canWriteRecord($connection)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized',
                ], 403);
            }

            if ($connection->status !== 'active') {
                return response()->json([
                    'success' => false,
                    'message' => 'Connection is not active',
                ], 400);
            }

            $processedCount = DB::transaction(function () use ($connection): int {
                $stored = BankConnection::query()->whereKey($connection->getKey())->lockForUpdate()->firstOrFail();
                if ($stored->bank_id !== 'wise' || ! PersistedTeamAccess::canWriteRecord($stored)) {
                    throw new AuthorizationException('The selected workspace cannot synchronize this connection.');
                }
                if ($stored->status !== 'active') {
                    throw new LogicException('The Wise connection must remain active during synchronization.');
                }

                $syncStarted = now();
                $createdDateStart = $stored->last_synced_at?->toIso8601String()
                    ?? $syncStarted->copy()->subDays(90)->toIso8601String();
                $profiles = $this->wiseService->getProfiles($stored);
                if ($profiles === [] || ! array_is_list($profiles)) {
                    throw new InvalidArgumentException('Wise synchronization requires a list of verified profiles.');
                }

                $seenProfiles = [];
                $processed = 0;
                foreach ($profiles as $profile) {
                    $profileId = is_array($profile) ? self::snapshotId($profile['id'] ?? null) : null;
                    if ($profileId === null || isset($seenProfiles[$profileId])) {
                        throw new InvalidArgumentException('Wise transfer profiles require distinct identities.');
                    }
                    $seenProfiles[$profileId] = true;
                    $transfers = $this->wiseService->getTransfers($stored, $profileId, $createdDateStart);
                    if (! array_is_list($transfers) || count($transfers) >= WiseService::DEFAULT_TRANSFER_LIMIT) {
                        throw new InvalidArgumentException('Wise transfer evidence may be incomplete; the last verified sync was kept.');
                    }
                    foreach ($transfers as $wiseTransfer) {
                        if (! is_array($wiseTransfer)) {
                            throw new InvalidArgumentException('Wise transfer data must be a record.');
                        }
                        $this->processWiseTransfer($wiseTransfer, $stored);
                        $processed++;
                    }
                }
                if (! $stored->update(['last_synced_at' => $syncStarted])) {
                    throw new RuntimeException('The Wise synchronization checkpoint could not be saved.');
                }

                return $processed;
            });

            return response()->json([
                'success' => true,
                'message' => 'Transactions synced successfully',
                'summary' => ['total_processed' => $processedCount],
                'last_synced_at' => $connection->fresh()->last_synced_at,
            ]);
        } catch (AuthorizationException) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        } catch (Throwable $e) {
            Log::error('Failed to sync Wise transactions', [
                'connection_id' => $connection->id,
                'exception_class' => $e::class,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to sync transactions',
            ], 500);
        }
    }

    /**
     * Remove a Wise connection
     */
    public function removeConnection(Request $request, BankConnection $connection): JsonResponse
    {
        try {
            $allowed = DB::transaction(function () use ($connection): bool {
                $stored = BankConnection::query()->whereKey($connection->getKey())->lockForUpdate()->first();
                if ($stored === null || $stored->bank_id !== 'wise' || ! PersistedTeamAccess::canWriteRecord($stored)) {
                    return false;
                }
                if ($stored->status !== 'disconnected' && ! $stored->update(['status' => 'disconnected'])) {
                    throw new RuntimeException('The Wise connection status could not be saved.');
                }

                return true;
            });
            if (! $allowed) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized',
                ], 403);
            }

            return response()->json([
                'success' => true,
                'message' => 'Wise connection removed successfully',
            ]);
        } catch (Exception $e) {
            Log::error('Failed to remove Wise connection', [
                'connection_id' => $connection->id,
                'exception_class' => $e::class,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to remove connection',
            ], 500);
        }
    }

    /**
     * Process a Wise transfer and store in the database
     */
    protected function processWiseTransfer(array $wiseTransfer, BankConnection $connection): void
    {
        $transferId = (string) ($wiseTransfer['id'] ?? '');
        $amount = (string) ($wiseTransfer['sourceValue'] ?? '');
        $createdAt = (string) ($wiseTransfer['created'] ?? '');
        $date = substr($createdAt, 0, 10);
        $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($transferId === '' || strlen($transferId) > 255
            || ! preg_match('/^\d{1,10}(?:\.\d{1,2})?$/D', $amount)
            || ! preg_match('/^\d{4}-\d{2}-\d{2}(?:[ T](?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})?)?$/D', $createdAt)
            || $parsedDate === false || $parsedDate->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException('Wise transfers require a valid identity, date and decimal amount.');
        }
        new DateTimeImmutable($createdAt);

        $transaction = Transaction::where('external_id', $transferId)->lockForUpdate()->first();
        if ($transaction !== null && ((int) $transaction->team_id !== (int) $connection->team_id
            || (int) $transaction->bank_connection_id !== (int) $connection->id)) {
            throw new LogicException('Wise transfer identity belongs to another company or connection.');
        }
        $values = [
            'team_id' => $connection->team_id,
            'bank_connection_id' => $connection->id,
            'transaction_date' => $date,
            'amount' => bcadd($amount, '0', 2),
            'type' => 'debit',
            'description' => $wiseTransfer['details']['reference'] ?? $wiseTransfer['reference'] ?? 'Wise transfer',
            'category' => 'transfer',
            'status' => $this->mapWiseStatus($wiseTransfer['status'] ?? ''),
        ];
        if ($transaction === null) {
            $transaction = Transaction::create($values + ['external_id' => $transferId, 'reconciled' => false]);
        } else {
            $transaction->fill($values);
            if ($transaction->reconciled && $transaction->isDirty()) {
                throw new LogicException('Reconciled Wise transfers require review before correction.');
            }
            if (! $transaction->save()) {
                throw new RuntimeException('The Wise transfer could not be updated.');
            }
        }

        if (! $transaction->exists) {
            throw new RuntimeException('The Wise transfer could not be saved.');
        }
        $feed = BankFeedTransaction::firstOrNew([
            'transaction_id' => $transaction->getKey(),
            'bank_connection_id' => $connection->id,
        ]);
        if (! $feed->fill(['raw_data' => $wiseTransfer])->save()) {
            throw new RuntimeException('The Wise bank feed evidence could not be saved.');
        }
    }

    /**
     * Map Wise transfer status to internal status
     */
    protected function mapWiseStatus(string $status): string
    {
        return match ($status) {
            'incoming_payment_waiting', 'incoming_payment_initiated', 'processing', 'funds_converted' => 'pending',
            'outgoing_payment_sent' => 'posted',
            'cancelled' => 'cancelled',
            'bounced_back', 'funds_refunded', 'charged_back' => 'failed',
            default => 'pending',
        };
    }
}
