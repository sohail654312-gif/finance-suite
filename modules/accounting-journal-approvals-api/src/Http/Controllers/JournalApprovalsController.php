<?php

declare(strict_types=1);

namespace Liberu\Accounting\JournalApprovalsApi\Http\Controllers;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Routing\Controller;
use Illuminate\Validation\ValidationException;
use Liberu\Accounting\Core\Support\TenantOwnership;
use Liberu\Accounting\GeneralLedger\Models\JournalEntry;
use Liberu\Accounting\JournalApprovals\Actions\AddEvidence;
use Liberu\Accounting\JournalApprovals\Actions\ConfigureThreshold;
use Liberu\Accounting\JournalApprovals\Actions\DecideJournal;
use Liberu\Accounting\JournalApprovals\Actions\PostJournal;
use Liberu\Accounting\JournalApprovals\Actions\SubmitJournal;
use Liberu\Accounting\JournalApprovals\Enums\ApprovalStatus;
use Liberu\Accounting\JournalApprovals\Exceptions\InvalidApproval;
use Liberu\Accounting\JournalApprovals\Models\ApprovalThreshold;
use Liberu\Accounting\JournalApprovals\Models\JournalApproval;
use Liberu\Accounting\JournalApprovals\Queries\JournalApprovalQuery;
use Liberu\Accounting\JournalApprovalsApi\Http\Resources\JournalApprovalResource;

final class JournalApprovalsController extends Controller
{
    public function __construct(private readonly JournalApprovalQuery $query) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $teamId = $this->ownedTeamId($request, 'accounting.journal-approvals.read');
        $data = $request->validate(['status' => ['nullable', 'in:draft,pending,approved,rejected,posted,emergency_posted'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);
        $status = isset($data['status']) ? ApprovalStatus::from($data['status']) : null;

        return JournalApprovalResource::collection($this->query->paginate($teamId, $status, $data['per_page'] ?? 25));
    }

    public function store(Request $request, SubmitJournal $action): JournalApprovalResource
    {
        $teamId = $this->ownedTeamId($request, 'accounting.journal-approvals.write', ownerRequired: true);
        $data = $request->validate([
            'approval_ref' => ['required', 'string', 'max:255'], 'journal_type' => ['required', 'string', 'max:100'],
            'journal_source' => ['required', 'string', 'max:100'], 'journal_ref' => ['required', 'string', 'max:255'],
            'preparer_ref' => ['sometimes', 'string', 'max:255'], 'currency' => ['required', 'string', 'size:3'],
            'amount' => ['required', 'regex:/^\d{1,18}(?:\.\d{1,2})?$/D'],
            'metadata' => ['nullable', 'array'], 'evidence' => ['sometimes', 'array'], 'evidence.*' => ['array'],
            'status' => ['prohibited'], 'reviewer_ref' => ['prohibited'], 'posted_at' => ['prohibited'], 'threshold_amount' => ['prohibited'],
        ]);
        $actor = (string) $request->user()->getAuthIdentifier();
        abort_if(isset($data['preparer_ref']) && $data['preparer_ref'] !== $actor, 403);
        $data['team_id'] = $teamId;
        $data['preparer_ref'] = $actor;
        if ($data['journal_source'] === 'accounting-general-ledger') {
            if (! preg_match('/^[1-9]\d*$/D', $data['journal_ref'])) {
                throw ValidationException::withMessages(['journal_ref' => 'A persisted owned journal is required.']);
            }
            $journal = JournalEntry::query()->where('team_id', $teamId)->whereKey($data['journal_ref'])->firstOrFail();
            if ($journal->journal_type->value !== $data['journal_type'] || bccomp($journal->totalDebits(), (string) $data['amount'], 2) !== 0
                || strtoupper($data['currency']) !== $journal->book->legalEntity->currency_code) {
                throw ValidationException::withMessages(['journal_ref' => 'Approval type, currency and amount must match the owned journal.']);
            }
        }
        $evidence = $data['evidence'] ?? [];
        unset($data['evidence']);

        return new JournalApprovalResource($this->execute(fn () => $action->handle($data, $evidence)));
    }

    public function show(Request $request, JournalApproval $approval): JournalApprovalResource
    {
        $this->authorizeApproval($request, $approval, 'accounting.journal-approvals.read');

        return new JournalApprovalResource($approval->load(['decisions', 'evidence']));
    }

    public function decide(Request $request, JournalApproval $approval, DecideJournal $action): JournalApprovalResource
    {
        $teamId = $this->authorizeApproval($request, $approval, 'accounting.journal-approvals.write');
        $data = $request->validate(['actor_ref' => ['sometimes', 'string', 'max:255'], 'approved' => ['required', 'boolean'], 'comment' => ['nullable', 'string', 'max:5000']]);
        $actor = (string) $request->user()->getAuthIdentifier();
        abort_if(isset($data['actor_ref']) && $data['actor_ref'] !== $actor, 403);
        $roles = $this->reviewerRoles($request, $teamId);

        return new JournalApprovalResource($this->execute(fn () => $action->handle($approval, $actor, (bool) $data['approved'], $data['comment'] ?? null, $roles)));
    }

    public function post(Request $request, JournalApproval $approval, PostJournal $action): JournalApprovalResource
    {
        $teamId = $this->authorizeApproval($request, $approval, 'accounting.journal-approvals.write', ownerRequired: true);
        abort_if($approval->journal_source === 'accounting-general-ledger', 409, 'Linked ledger journals must be posted through the ledger posting boundary.');
        $data = $request->validate(['emergency' => ['sometimes', 'boolean'], 'reason' => ['nullable', 'string', 'max:5000']]);
        if ($data['emergency'] ?? false) {
            $threshold = ApprovalThreshold::query()->where('team_id', $teamId)->where('journal_type', $approval->journal_type)->where('active', true)
                ->orderByDesc('minimum_amount')->get()->first(fn (ApprovalThreshold $row): bool => bccomp((string) $approval->amount, (string) $row->minimum_amount, 2) >= 0);
            abort_unless($threshold?->emergency_allowed, 403);
        }

        return new JournalApprovalResource($this->execute(fn () => $action->handle($approval, (bool) ($data['emergency'] ?? false), $data['reason'] ?? null)));
    }

    public function evidence(Request $request, JournalApproval $approval, AddEvidence $action): JournalApprovalResource
    {
        $this->authorizeApproval($request, $approval, 'accounting.journal-approvals.write', ownerRequired: true);
        $data = $request->validate(['kind' => ['required', 'string', 'max:100'], 'file_ref' => ['nullable', 'string', 'max:500'], 'description' => ['nullable', 'string', 'max:5000'], 'checksum' => ['nullable', 'string', 'max:255'], 'metadata' => ['nullable', 'array']]);
        $this->execute(fn () => $action->handle($approval, $data));

        return new JournalApprovalResource($approval->load(['decisions', 'evidence']));
    }

    public function threshold(Request $request, ConfigureThreshold $action): JsonResponse
    {
        $teamId = $this->ownedTeamId($request, 'accounting.journal-approvals.write', ownerRequired: true);
        $data = $request->validate([
            'team_id' => ['nullable', 'integer'], 'journal_type' => ['required', 'string', 'max:100'],
            'minimum_amount' => ['required', 'regex:/^\d{1,18}(?:\.\d{1,2})?$/D'], 'reviewer_role' => ['required', 'string', 'max:100'],
            'required_approvals' => ['sometimes', 'integer', 'min:1'], 'emergency_allowed' => ['sometimes', 'boolean'],
            'active' => ['sometimes', 'boolean'], 'metadata' => ['nullable', 'array'],
        ]);
        $data['team_id'] = $teamId;

        return response()->json(['data' => $this->execute(fn () => $action->handle($data))], 201);
    }

    private function ownedTeamId(Request $request, string $ability, bool $ownerRequired = false): int
    {
        $user = $request->user();
        abort_unless($user instanceof Model && method_exists($user, 'tokenCan') && $user->tokenCan($ability), 403);
        $teamId = TenantOwnership::currentTeamId($user);
        abort_if($teamId === null, 403);
        if ($request->filled('team_id')) {
            abort_unless(in_array($request->input('team_id'), [$teamId, (string) $teamId], true), 403);
        }
        if ($ownerRequired) {
            $team = $user->fresh()?->getRelationValue('currentTeam');
            abort_unless($team instanceof Model && (string) $team->getAttribute('user_id') === (string) $user->getAuthIdentifier(), 403);
        }

        return $teamId;
    }

    private function authorizeApproval(Request $request, JournalApproval $approval, string $ability, bool $ownerRequired = false): int
    {
        $teamId = $this->ownedTeamId($request, $ability, $ownerRequired);
        abort_unless((string) $approval->team_id === (string) $teamId, 403);

        return $teamId;
    }

    /** @return list<string> */
    private function reviewerRoles(Request $request, int $teamId): array
    {
        $user = $request->user()->fresh();
        if (! $user instanceof Model || ! method_exists($user, 'getRoleNames')) {
            return [];
        }
        $previousTeamId = function_exists('getPermissionsTeamId') ? getPermissionsTeamId() : null;
        try {
            if (function_exists('setPermissionsTeamId')) {
                setPermissionsTeamId($teamId);
            }

            return $user->getRoleNames()->values()->all();
        } finally {
            if (function_exists('setPermissionsTeamId')) {
                setPermissionsTeamId($previousTeamId);
            }
        }
    }

    private function execute(\Closure $action): mixed
    {
        try {
            return $action();
        } catch (InvalidApproval $exception) {
            throw ValidationException::withMessages(['approval' => $exception->getMessage()]);
        }
    }
}
