# sunmingyang/laravel-message-pusher

SSRF-safe Laravel 12/13 通知通道与异步推送客户端，适配自建 `message-pusher`（`POST https://push.example.com/push/<username>`）。

## 安装

```bash
composer require sunmingyang/laravel-message-pusher
```

## 绑定数据库配置解析器

端点与 `token` 必须存数据库，禁止写入 `.env` 或业务配置。在 `AppServiceProvider::register()` 中绑定 `PushEndpointResolver`：

```php
use Sunmingyang\MessagePusher\Contracts\PushEndpointResolver;

$this->app->singleton(PushEndpointResolver::class, fn () => new class implements PushEndpointResolver
{
    public function resolveWebhookUrl(?string $channel = null): ?string
    {
        $endpoint = AppSetting::get('push_endpoint'); // 例：https://push.example.com/push/<username>
        $token = AppSetting::get('push_token');       // 从加密配置表读取，勿硬编码
        if (! $endpoint || ! $token) {
            return null;
        }

        $sep = str_contains($endpoint, '?') ? '&' : '?';

        return rtrim($endpoint, '/').$sep.http_build_query(['token' => $token]);
    }
});
```

## 通道约定（仅允许 3 个）

调用方只允许使用以下 3 个通道名，传入其它值会在构造 `PushMessage` 时抛出 `InvalidArgumentException`：

| 通道 | 常量 | 用途与选择规则 |
| --- | --- | --- |
| `alert` | `PushMessage::CHANNEL_ALERT` | 生产故障、发版失败、资损风险（会响铃叫醒，谨慎使用） |
| `notice` | `PushMessage::CHANNEL_NOTICE` | 日常通知、运维事件、非紧急状态变更 |
| `digest` | `PushMessage::CHANNEL_DIGEST` | 低优先级汇总、日报（走邮件，不打扰） |

## 标题约定与发送示例

全舰队统一标题格式为 `[<env>][<app>] <摘要>`，推荐使用 `PushMessage::forApp()` 构造，并按需接入 Laravel Notification（`via()` 返回 `MessagePusherChannel::class` 并实现 `toMessagePusher()`）：

```php
use Sunmingyang\MessagePusher\MessagePusherClient;
use Sunmingyang\MessagePusher\PushMessage;

$message = PushMessage::forApp('prod', 'orders', '支付回调超时', '连续失败 5 次', $markdownBody)
    ->withChannel(PushMessage::CHANNEL_ALERT)
    ->withUrl('https://status.example.com/incidents/42');

app(MessagePusherClient::class)->dispatch($message);
```

## 冷却去重（防告警风暴）

通过 `dispatchWithCooldown()` 基于缓存原子锁（`Cache::add`）在冷却窗口内按指纹抑制重复推送：

```php
app(MessagePusherClient::class)->dispatchWithCooldown(
    dedupKey: 'orders:payment-callback-timeout',
    cooldownSeconds: 600,
    message: $message,
);
```

## SSRF 防护

`SendPushMessageJob` 异步投递前强制经过 `PublicUrlGuard` 与 `HostGuard` 校验：仅允许公网 `http`/`https` 地址，拦截 `localhost`、回环、私网、链路本地、保留段、Tailscale CGNAT（`100.64.0.0/10`）、畸形数字/十六进制 IP 与云元数据地址；同时禁用重定向（`allow_redirects => false`）并通过 `CURLOPT_RESOLVE` 锁定解析后的公网 IP，防止 DNS Rebinding。
