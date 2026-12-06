<?php

namespace Sunmingyang\MessagePusher\Channels;

use Illuminate\Notifications\Notification;
use Sunmingyang\MessagePusher\MessagePusherClient;
use Sunmingyang\MessagePusher\PushMessage;

/**
 * 标准 Laravel Notification Channel：Notification 实现 toMessagePusher($notifiable): PushMessage 即可接入。
 */
class MessagePusherChannel
{
    public function __construct(private readonly MessagePusherClient $client) {}

    public function send(object $notifiable, Notification $notification): void
    {
        if (! method_exists($notification, 'toMessagePusher')) {
            return;
        }

        $message = $notification->toMessagePusher($notifiable);
        if (! $message instanceof PushMessage) {
            return;
        }

        $url = method_exists($notifiable, 'routeNotificationForMessagePusher')
            ? $notifiable->routeNotificationForMessagePusher($notification)
            : null;

        $this->client->dispatch($message, is_string($url) ? $url : null);
    }
}
