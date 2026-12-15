<?php

declare(strict_types=1);

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\User;
use App\Notifications\Channels\SmsChannel;
use App\Notifications\PaymentReminderNotification;
use App\Services\TeamManagementService;
use GuzzleHttp\Psr7\Response;
use Illuminate\Notifications\Notification;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;

beforeEach(function (): void {
    config(['finance-suite.demo' => false]);
    $teams = app(TeamManagementService::class);
    $this->senderTeam = $teams->createPersonalTeamForUser(User::factory()->create());
    $this->otherTeam = $teams->createPersonalTeamForUser(User::factory()->create());
    $this->senderTeam->update(['vonage_key' => 'demo-fixture-key', 'vonage_secret' => 'demo-fixture-secret', 'vonage_from' => 'Sandbox']);
    $this->otherTeam->update(['vonage_key' => 'unused-fixture-key', 'vonage_secret' => 'unused-fixture-secret', 'vonage_from' => 'OtherTeam']);
    $this->customer = Customer::factory()->create(['team_id' => $this->senderTeam->id, 'customer_phone' => '+15550101111']);
    $this->invoice = Invoice::factory()->make(['due_date' => '2026-12-10']);
    $this->invoice->id = 62;
});

it('uses the recipient workspace sender and an injected transport without sending actual SMS', function (): void {
    $http = Mockery::mock(ClientInterface::class);
    $http->shouldReceive('sendRequest')->once()->andReturnUsing(function (RequestInterface $request): Response {
        $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
        expect($request->getMethod())->toBe('POST')
            ->and($request->getHeaderLine('Authorization'))->toBe('Basic '.base64_encode('demo-fixture-key:demo-fixture-secret'))
            ->and($body['from'])->toBe('Sandbox')
            ->and(ltrim((string) $body['to'], '+'))->toBe('15550101111')
            ->and($body['text'])->toContain('invoice #62', 'Due date: 2026-12-10');

        return new Response(200, ['Content-Type' => 'application/json'], '{"message-count":"1","messages":[{"status":"0","message-id":"synthetic"}]}');
    });

    (new SmsChannel($http))->send($this->customer, new PaymentReminderNotification($this->invoice));
});

it('skips delivery whenever the route, settings, capability or live mode is absent', function (string $condition): void {
    $http = Mockery::mock(ClientInterface::class);
    $http->shouldNotReceive('sendRequest');
    $notification = new PaymentReminderNotification($this->invoice);
    if ($condition === 'missing tenant') {
        $this->customer->team_id = null;
    } elseif ($condition === 'missing sender') {
        $this->senderTeam->update(['vonage_from' => null]);
    } elseif ($condition === 'missing phone') {
        $this->customer->customer_phone = '';
    } elseif ($condition === 'not supported') {
        $notification = new Notification();
    } else {
        config(['finance-suite.demo' => true]);
    }
    (new SmsChannel($http))->send($this->customer, $notification);
    expect($this->invoice->id)->toBe(62);
})->with(['missing tenant', 'missing sender', 'missing phone', 'not supported', 'demo mode']);
