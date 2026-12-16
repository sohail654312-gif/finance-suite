<?php

declare(strict_types=1);

namespace App\Notifications\Channels;

use App\Models\Team;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Request;
use Illuminate\Notifications\Notification;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use RuntimeException;

/**
 * Sends an SMS through the notifiable's TEAM Vonage account.
 *
 * Creds are resolved per team per send (not the app singleton), so each tenant
 * bills its own account. Any missing piece — no team, no creds, no phone —
 * short-circuits to a no-op: an unconfigured tenant never errors, and mail /
 * in-app channels are unaffected.
 */
class SmsChannel
{
    public function __construct(private readonly ?ClientInterface $httpClient = null) {}

    public function send(mixed $notifiable, Notification $notification): void
    {
        if (config('finance-suite.demo') || ! method_exists($notification, 'toSms')) {
            return;
        }

        $team = $this->resolveTeam($notifiable);
        if (! $team instanceof Team || ! $team->vonage_key || ! $team->vonage_secret || ! $team->vonage_from) {
            return;
        }

        $to = $notifiable->routeNotificationFor('sms', $notification);
        if (empty($to)) {
            return;
        }

        $text = (string) $notification->toSms($notifiable);
        $request = new Request('POST', 'https://rest.nexmo.com/sms/json', [
            'Authorization' => 'Basic '.base64_encode($team->vonage_key.':'.$team->vonage_secret),
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ], json_encode([
            'to' => ltrim((string) $to, '+'),
            'from' => $team->vonage_from,
            'text' => $text,
            'type' => preg_match('/[^\x00-\x7F]/', $text) === 1 ? 'unicode' : 'text',
        ], JSON_THROW_ON_ERROR));

        // Never follow redirects or automatically retry a potentially accepted SMS.
        $client = $this->httpClient ?? new Client(['allow_redirects' => false, 'connect_timeout' => 3, 'timeout' => 8]);
        try {
            $response = $client->sendRequest($request);
        } catch (ClientExceptionInterface) {
            throw new RuntimeException('Unable to reach the configured SMS provider.');
        }

        if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
            throw new RuntimeException('The SMS provider did not accept the request.');
        }

        $body = json_decode((string) $response->getBody(), true);
        $messages = is_array($body) ? ($body['messages'] ?? null) : null;
        if (! is_array($messages) || $messages === []) {
            throw new RuntimeException('The SMS provider did not confirm acceptance.');
        }

        foreach ($messages as $message) {
            if (! is_array($message) || ! in_array($message['status'] ?? null, ['0', 0], true)) {
                throw new RuntimeException('The SMS provider did not confirm acceptance.');
            }
        }
    }

    private function resolveTeam(mixed $notifiable): ?Team
    {
        $teamId = $notifiable->team_id ?? $notifiable->current_team_id ?? null;

        return $teamId ? Team::find($teamId) : null;
    }
}
