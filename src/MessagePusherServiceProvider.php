<?php

namespace Sunmingyang\MessagePusher;

use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\ServiceProvider;
use Sunmingyang\MessagePusher\Contracts\PushEndpointResolver;

class MessagePusherServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // 使用 bind 而非 singleton，避免 Octane 长驻进程下固化有状态或请求级的 PushEndpointResolver。
        $this->app->bind(MessagePusherClient::class, function ($app): MessagePusherClient {
            $resolver = $app->bound(PushEndpointResolver::class)
                ? $app->make(PushEndpointResolver::class)
                : null;
            $cache = $app->bound('cache.store') ? $app->make(CacheRepository::class) : null;

            return new MessagePusherClient($resolver, $cache);
        });
    }
}
