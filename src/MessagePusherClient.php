<?php

namespace Sunmingyang\MessagePusher;

use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Sunmingyang\MessagePusher\Contracts\PushEndpointResolver;
use Sunmingyang\MessagePusher\Jobs\SendPushMessageJob;

/**
 * 统一推送客户端：支持从 DB 解析推送地址、异步入队、以及按指纹冷却去重防风暴。
 */
class MessagePusherClient
{
    public function __construct(
        private readonly ?PushEndpointResolver $resolver = null,
        private readonly ?CacheRepository $cache = null,
    ) {}

    public function dispatch(PushMessage $message, ?string $webhookUrl = null): bool
    {
        $url = trim((string) ($webhookUrl ?? $this->resolver?->resolveWebhookUrl($message->channel) ?? ''));
        if ($url === '') {
            Log::warning('message_pusher.endpoint_missing', [
                'channel' => $message->channel,
            ]);

            return false;
        }

        Bus::dispatch(new SendPushMessageJob($url, $message->toPayload()));

        return true;
    }

    public function dispatchWithCooldown(
        string $dedupKey,
        int $cooldownSeconds,
        PushMessage $message,
        ?string $webhookUrl = null,
    ): bool {
        if ($cooldownSeconds > 0 && $this->cache !== null) {
            $cacheKey = 'message_pusher:cooldown:'.sha1($dedupKey);
            if (! $this->cache->add($cacheKey, 1, $cooldownSeconds)) {
                return false;
            }
        }

        return $this->dispatch($message, $webhookUrl);
    }
}
