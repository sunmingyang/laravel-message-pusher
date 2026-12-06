<?php

namespace Sunmingyang\MessagePusher\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Sunmingyang\MessagePusher\Support\PublicUrlGuard;

/**
 * 异步投递 message-pusher Webhook：不阻塞业务请求，投递前强制 SSRF 校验并锁定公网 IP。
 */
class SendPushMessageJob implements ShouldQueue
{
    use InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 10;

    /** @param  array<string, mixed>  $payload */
    public function __construct(
        public readonly string $url,
        public readonly array $payload,
    ) {}

    public function handle(): void
    {
        $target = PublicUrlGuard::resolvePublicHttpTarget($this->url);
        if ($target === null) {
            Log::warning('message_pusher.blocked_by_ssrf_guard', [
                'host' => parse_url($this->url, PHP_URL_HOST),
            ]);

            return;
        }

        $response = Http::asJson()
            ->timeout(5)
            ->withOptions(PublicUrlGuard::pinnedHttpOptions($target))
            ->post($this->url, $this->payload)
            ->throw();

        if (! $response->successful()) {
            throw new RuntimeException(sprintf('Message pusher returned HTTP %d.', $response->status()));
        }

        if ($response->json('success') === false) {
            $reason = $response->json('message');
            throw new RuntimeException(sprintf(
                'Message pusher delivery failed: %s',
                is_string($reason) && $reason !== '' ? $reason : 'success=false'
            ));
        }
    }
}
