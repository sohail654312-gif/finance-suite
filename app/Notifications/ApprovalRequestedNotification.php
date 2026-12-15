<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\ApprovalRequest;
use App\Models\ApprovalStep;
use App\Models\Team;
use App\Models\User;
use App\Notifications\Concerns\ResolvesChannels;
use App\Support\PersistedTeamAccess;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification as NotificationFacade;

class ApprovalRequestedNotification extends Notification implements ShouldQueue
{
    use Queueable;
    use ResolvesChannels;

    public function __construct(
        protected ApprovalStep $step
    ) {}

    /**
     * Notify every user holding $step->role on team $teamId.
     */
    public static function dispatchToRole(ApprovalStep $step, int $teamId): void
    {
        $current = ApprovalStep::query()->find($step->getKey());
        $request = $current?->request;
        if ($current === null || $request === null || (int) $request->team_id !== $teamId
            || $request->status !== ApprovalRequest::STATUS_PENDING || $current->position !== $request->current_step
            || ! in_array($current->status, [ApprovalStep::STATUS_PENDING, ApprovalStep::STATUS_ESCALATED], true)
            || ! Team::query()->whereKey($teamId)->where('status', 'active')->exists()) {
            return;
        }
        $assignments = DB::table('model_has_roles as assignments')->join('roles', 'roles.id', '=', 'assignments.role_id')
            ->select('assignments.model_id')->where('assignments.model_type', (new User())->getMorphClass())
            ->where('assignments.team_id', $teamId)->where('roles.name', $current->role)->where('roles.guard_name', 'web')
            ->where(fn ($query) => $query->whereNull('roles.team_id')->orWhere('roles.team_id', $teamId));
        $members = PersistedTeamAccess::activeMemberships()->where('team_id', $teamId)->select('user_id');
        $users = User::query()->whereIn('id', $assignments)
            ->where(fn ($query) => $query->whereHas('ownedTeams', fn ($teams) => $teams->where('teams.id', $teamId))
                ->orWhereIn('id', $members))
            ->get();

        NotificationFacade::send($users, new self($current));
    }

    public function via($notifiable): array
    {
        return $this->channelsFor($notifiable);
    }

    public function toSms($notifiable): string
    {
        return "Approval required for {$this->step->request->approvable_type} #{$this->step->request->approvable_id}.";
    }

    public function toMail($notifiable): MailMessage
    {
        $subject = "Approval required for {$this->step->request->approvable_type} #{$this->step->request->approvable_id}";

        return (new MailMessage())
            ->subject($subject)
            ->greeting("Hello {$notifiable->name}")
            ->line($subject);
    }

    public function toArray($notifiable): array
    {
        return [
            'approval_step_id' => $this->step->getKey(),
            'approvable_type' => $this->step->request->approvable_type,
            'approvable_id' => $this->step->request->approvable_id,
            'role' => $this->step->role,
        ];
    }
}
