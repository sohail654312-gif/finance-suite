<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Team;
use App\Services\SaasPremiumBillingService;
use App\Support\PersistedTeamAccess;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class SaasPremiumBillingController extends Controller
{
    public function show(Request $request): View
    {
        $team = $this->team($request);

        return view('billing.premium', [
            'team' => $team,
            'canManageBilling' => (int) $team->user_id === (int) $request->user()?->getKey(),
        ]);
    }

    public function checkout(Request $request, SaasPremiumBillingService $billing): RedirectResponse
    {
        $team = $this->team($request, ownerOnly: true);
        $interval = (string) $request->validate(['interval' => ['required', 'in:month,year,monthly,yearly']])['interval'];
        $session = $billing->createCheckoutSession($team, $interval, route('billing.premium.success'), route('billing.premium'));

        return redirect()->away((string) $session['url']);
    }

    public function portal(Request $request, SaasPremiumBillingService $billing): RedirectResponse
    {
        $team = $this->team($request, ownerOnly: true);
        $session = $billing->createPortalSession($team, route('billing.premium'));

        return redirect()->away((string) $session['url']);
    }

    public function success(Request $request): RedirectResponse
    {
        $this->team($request, ownerOnly: true);

        return redirect()->route('billing.premium')->with('status', 'Your Premium workspace is being activated.');
    }

    public function webhook(Request $request, SaasPremiumBillingService $billing): Response
    {
        $billing->handleWebhook($request->getContent(), $request->header('Stripe-Signature'));

        return response()->noContent();
    }

    private function team(Request $request, bool $ownerOnly = false): Team
    {
        abort_unless(config('premium.enabled', false), 404);
        $teamId = PersistedTeamAccess::selectedTeamId();
        $team = $teamId === null ? null : Team::query()->find($teamId);
        abort_unless($team instanceof Team, 403);
        abort_if($ownerOnly && (int) $team->user_id !== (int) $request->user()?->getKey(), 403);

        return $team;
    }
}
