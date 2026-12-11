<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class SendTicketWebhook implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;
    public array $backoff = [10, 30, 60, 300, 900]; // widening retry gaps

    public function __construct(
        private readonly string $eventType,
        private readonly string $ticketId,
        private readonly string $projectSlug,
        private readonly ?string $eventId = null,
    ) {}

    public function handle(): void
    {
        $url    = config('services.ticket_automation.url');
        $secret = config('services.ticket_automation.secret');

        if (!$url || !$secret) {
            Log::warning('Ticket webhook skipped — AUTOMATION_WEBHOOK_URL/SECRET not configured.');
            return;
        }

        $payload = [
            'event_id'   => $this->eventId ?? (string) Str::uuid(),
            'event_type' => $this->eventType,
            'ticket'     => [
                'id'      => $this->ticketId,
                'project' => $this->projectSlug,
            ],
        ];

        // Build the EXACT byte string once — this is what gets signed
        // AND what gets sent as the body. Never re-encode separately for
        // the signature vs. the request, or the signature won't match.
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES);

        $signature = hash_hmac('sha256', $body, $secret);

        $response = Http::withHeaders([
                'Content-Type'        => 'application/json',
                'X-Webhook-Signature' => $signature,
            ])
            ->withBody($body, 'application/json')
            ->timeout(10)
            ->post($url);

        if ($response->status() === 401) {
            // Bad secret — retrying won't help, fail immediately.
            Log::error('Ticket webhook rejected — bad signature. Check AUTOMATION_WEBHOOK_SECRET.');
            $this->fail('Webhook signature rejected (401).');
            return;
        }

        if ($response->status() === 400) {
            Log::error('Ticket webhook rejected as malformed: ' . $response->body());
            $this->fail('Webhook payload rejected (400): ' . $response->body());
            return;
        }

        if (!$response->successful()) {
            // 5xx / network hiccup — let the queue retry per $backoff.
            throw new \RuntimeException('Ticket webhook failed with status ' . $response->status() . ': ' . $response->body());
        }

        Log::info('Ticket webhook delivered', [
            'ticket'  => $this->ticketId,
            'status'  => $response->status(),
            'run_id'  => $response->json('run_id'),
        ]);
    }
}