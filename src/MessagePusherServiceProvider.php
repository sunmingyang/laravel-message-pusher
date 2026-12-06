<?php

namespace Sunmingyang\MessagePusher;

use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\ServiceProvider;
use Sunmingyang\MessagePusher\Contracts\PushEndpointResolver;

class MessagePusherServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(MessagePusherClient::class, function ($app): MessagePusherClient {
            $resolver = $app->bound(PushEndpointResolver::class)
                ? $app->make(PushEndpointResolver::class)
                : null;
            $cache = $app->bound('cache.store') ? $app->make(CacheRepository::class) : null;

            return new MessagePusherClient($resolver, $cache);
        });
    }
}
