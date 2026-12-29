<?php

namespace Sunmingyang\MessagePusher\Tests;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use Sunmingyang\MessagePusher\Contracts\PushEndpointResolver;
use Sunmingyang\MessagePusher\Jobs\SendPushMessageJob;
use Sunmingyang\MessagePusher\MessagePusherClient;
use Sunmingyang\MessagePusher\PushMessage;
use Sunmingyang\MessagePusher\Support\HostGuard;
use Sunmingyang\MessagePusher\Support\PublicUrlGuard;

class MessagePusherTest extends TestCase
{
    /** @var list<array{level: string, message: string, context: array<mixed>}> */
    private array $logs = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->logs = [];
        $logs = &$this->logs;

        Log::swap(new class($logs) extends AbstractLogger
        {
            /** @param list<array{level: string, message: string, context: array<mixed>}> $logs */
            public function __construct(private array &$logs) {}

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->logs[] = [
                    'level' => (string) $level,
                    'message' => (string) $message,
                    'context' => $context,
                ];
            }
        });

        Http::swap(new HttpFactory);
    }

    protected function tearDown(): void
    {
        HostGuard::resolveUsing(null);
        Facade::clearResolvedInstances();
        parent::tearDown();
    }

    public function test_host_guard_blocks_private_loopback_and_tailscale_ips(): void
    {
        $this->assertFalse(HostGuard::isPublicHostLiteral('localhost'));
        $this->assertFalse(HostGuard::isPublicHostLiteral('127.0.0.1'));
        $this->assertFalse(HostGuard::isPublicHostLiteral('10.0.0.1'));
        $this->assertFalse(HostGuard::isPublicHostLiteral('100.64.0.1')); // Tailscale CGNAT
        $this->assertFalse(HostGuard::isPublicHostLiteral('2130706433')); // decimal loopback
        $this->assertTrue(HostGuard::isPublicHostLiteral('93.184.216.34'));
        $this->assertTrue(HostGuard::isPublicHostLiteral('push.example.com'));
    }

    public function test_public_url_guard_pins_resolved_public_ip(): void
    {
        HostGuard::resolveUsing(static fn (string $host): array => $host === 'push.example.com' ? ['93.184.216.34'] : []);

        $target = PublicUrlGuard::resolvePublicHttpTarget('https://push.example.com/push/demo?channel=notice');
        $this->assertNotNull($target);
        $this->assertSame('93.184.216.34', $target['ip']);

        $options = PublicUrlGuard::pinnedHttpOptions($target);
        $this->assertFalse($options['allow_redirects']);
        $this->assertSame(['push.example.com:443:93.184.216.34'], $options['curl'][CURLOPT_RESOLVE]);
    }

    public function test_push_message_builds_payload_and_markdown_table(): void
    {
        $table = PushMessage::markdownTable(['项目', '状态'], [['orders', '正常|在线']]);
        $msg = PushMessage::make('日报', '汇总', $table)->withUrl('https://status.example.com/incidents/1');

        $payload = $msg->toPayload();
        $this->assertSame('日报', $payload['title']);
        $this->assertSame('汇总', $payload['description']);
        $this->assertSame('https://status.example.com/incidents/1', $payload['url']);
        $this->assertStringContainsString('| orders | 正常/在线 |', $payload['content']);
    }

    public function test_cooldown_prevents_duplicate_dispatches(): void
    {
        $cache = new Repository(new ArrayStore);
        $dispatched = 0;

        $resolver = new class implements PushEndpointResolver
        {
            public function resolveWebhookUrl(?string $channel = null): ?string
            {
                return 'https://push.example.com/push/demo';
            }
        };

        $client = new class($resolver, $cache, $dispatched) extends MessagePusherClient
        {
            public function __construct(PushEndpointResolver $r, Repository $c, private int &$counter)
            {
                parent::__construct($r, $c);
            }

            public function dispatch(PushMessage $message, ?string $webhookUrl = null): bool
            {
                $this->counter++;

                return true;
            }
        };

        $msg = PushMessage::make('告警', '服务异常');
        $this->assertTrue($client->dispatchWithCooldown('err:500', 600, $msg));
        $this->assertFalse($client->dispatchWithCooldown('err:500', 600, $msg));
        $this->assertSame(1, $dispatched);
    }

    /** @return list<array{0: string}> */
    public static function validChannelProvider(): array
    {
        return [
            ['alert'],
            ['notice'],
            ['digest'],
        ];
    }

    #[DataProvider('validChannelProvider')]
    public function test_allowed_channels_are_accepted_and_included_in_payload(string $channel): void
    {
        $viaWith = PushMessage::make('标题', '摘要')->withChannel($channel);
        $this->assertSame($channel, $viaWith->channel);
        $this->assertSame($channel, $viaWith->toPayload()['channel'] ?? null);

        $viaCtor = new PushMessage(title: '标题', description: '摘要', channel: $channel);
        $this->assertSame($channel, $viaCtor->channel);
        $this->assertSame($channel, $viaCtor->toPayload()['channel'] ?? null);
    }

    /** @return list<array{0: string}> */
    public static function invalidChannelProvider(): array
    {
        return [
            [''],
            ['all'],
            ['bark'],
            ['ALERT'],
            ['alert '],
            ['email'],
        ];
    }

    #[DataProvider('invalidChannelProvider')]
    public function test_invalid_channel_is_rejected_by_with_channel(string $channel): void
    {
        $this->expectException(InvalidArgumentException::class);

        PushMessage::make('标题', '摘要')->withChannel($channel);
    }

    #[DataProvider('invalidChannelProvider')]
    public function test_invalid_channel_is_rejected_by_constructor(string $channel): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PushMessage(title: '标题', description: '摘要', channel: $channel);
    }

    public function test_invalid_channel_in_extra_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        PushMessage::make('标题', '摘要')->withExtra(['channel' => 'bark']);
    }

    public function test_for_app_formats_prefixed_title(): void
    {
        $msg = PushMessage::forApp('prod', 'orders', '数据库主从延迟', '延迟超过 30s', '详情内容')
            ->withChannel('alert');

        $this->assertSame('[prod][orders] 数据库主从延迟', $msg->title);
        $payload = $msg->toPayload();
        $this->assertSame('[prod][orders] 数据库主从延迟', $payload['title']);
        $this->assertSame('延迟超过 30s', $payload['description']);
        $this->assertSame('详情内容', $payload['content']);
        $this->assertSame('alert', $payload['channel']);
    }

    public function test_for_app_rejects_empty_env_app_or_summary(): void
    {
        foreach ([['', 'orders', '摘要'], ['prod', ' ', '摘要'], ['prod', 'orders', '']] as [$env, $app, $summary]) {
            try {
                PushMessage::forApp($env, $app, $summary, '详情');
                $this->fail('Expected InvalidArgumentException for empty title component.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_job_throws_on_5xx_response(): void
    {
        HostGuard::resolveUsing(static fn (): array => ['93.184.216.34']);
        Http::fake(['*' => Http::response(['message' => 'upstream error'], 500)]);

        $this->expectException(RequestException::class);

        (new SendPushMessageJob('https://push.example.com/push/demo', ['title' => 't', 'description' => 'd', 'content' => 'c']))->handle();
    }

    public function test_job_throws_on_3xx_non_2xx_response(): void
    {
        HostGuard::resolveUsing(static fn (): array => ['93.184.216.34']);
        Http::fake(['*' => Http::response('', 302, ['Location' => 'https://push.example.com/login'])]);

        $this->expectException(RuntimeException::class);

        (new SendPushMessageJob('https://push.example.com/push/demo', ['title' => 't', 'description' => 'd', 'content' => 'c']))->handle();
    }

    public function test_job_throws_on_json_success_false(): void
    {
        HostGuard::resolveUsing(static fn (): array => ['93.184.216.34']);
        Http::fake(['*' => Http::response(['success' => false, 'message' => 'invalid token'], 200)]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('invalid token');

        (new SendPushMessageJob('https://push.example.com/push/demo', ['title' => 't', 'description' => 'd', 'content' => 'c']))->handle();
    }

    public function test_job_propagates_network_exception_without_swallowing(): void
    {
        HostGuard::resolveUsing(static fn (): array => ['93.184.216.34']);
        Http::fake(static fn () => throw new ConnectionException('connection timed out'));

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('connection timed out');

        (new SendPushMessageJob('https://push.example.com/push/demo', ['title' => 't', 'description' => 'd', 'content' => 'c']))->handle();
    }

    public function test_job_logs_warning_and_returns_when_blocked_by_ssrf_guard(): void
    {
        Http::fake();

        (new SendPushMessageJob('http://127.0.0.1/push/demo', ['title' => 't', 'description' => 'd', 'content' => 'c']))->handle();

        Http::assertNothingSent();
        $this->assertCount(1, $this->logs);
        $this->assertSame('warning', $this->logs[0]['level']);
        $this->assertSame('message_pusher.blocked_by_ssrf_guard', $this->logs[0]['message']);
        $this->assertSame(['host' => '127.0.0.1'], $this->logs[0]['context']);
    }

    public function test_job_succeeds_on_2xx_with_success_true(): void
    {
        HostGuard::resolveUsing(static fn (): array => ['93.184.216.34']);
        Http::fake(['*' => Http::response(['success' => true, 'message' => ''], 200)]);

        (new SendPushMessageJob('https://push.example.com/push/demo', ['title' => 't', 'description' => 'd', 'content' => 'c']))->handle();

        Http::assertSentCount(1);
    }

    public function test_dispatch_logs_warning_and_returns_false_when_endpoint_missing(): void
    {
        $resolver = new class implements PushEndpointResolver
        {
            public function resolveWebhookUrl(?string $channel = null): ?string
            {
                return null;
            }
        };

        $client = new MessagePusherClient($resolver);
        $msg = PushMessage::make('告警', '磁盘已满')->withChannel(PushMessage::CHANNEL_ALERT);

        $this->assertFalse($client->dispatch($msg));
        $this->assertCount(1, $this->logs);
        $this->assertSame('warning', $this->logs[0]['level']);
        $this->assertSame('message_pusher.endpoint_missing', $this->logs[0]['message']);
        $this->assertSame(['channel' => 'alert'], $this->logs[0]['context']);
    }

    public function test_dispatch_enqueues_send_push_message_job(): void
    {
        $dispatched = [];
        Bus::swap(new class($dispatched)
        {
            /** @param list<object> $dispatched */
            public function __construct(private array &$dispatched) {}

            public function dispatch(object $job): void
            {
                $this->dispatched[] = $job;
            }
        });

        $resolver = new class implements PushEndpointResolver
        {
            public function resolveWebhookUrl(?string $channel = null): ?string
            {
                return 'https://push.example.com/push/demo?channel='.$channel;
            }
        };

        $client = new MessagePusherClient($resolver);
        $msg = PushMessage::make('告警', '队列积压')->withChannel(PushMessage::CHANNEL_ALERT);

        $this->assertTrue($client->dispatch($msg));
        $this->assertCount(1, $dispatched);
        $this->assertInstanceOf(SendPushMessageJob::class, $dispatched[0]);
        $this->assertSame('https://push.example.com/push/demo?channel=alert', $dispatched[0]->url);
        $this->assertSame([], $this->logs);
    }

    public function test_push_message_rejects_empty_description_and_content(): void
    {
        foreach ([
            static fn (): PushMessage => PushMessage::make('只有标题'),
            static fn (): PushMessage => new PushMessage(title: '只有标题', description: '   ', content: "\n\t"),
            static fn (): PushMessage => PushMessage::forApp('prod', 'orders', '只有摘要'),
        ] as $factory) {
            try {
                $factory();
                $this->fail('Expected InvalidArgumentException when both description and content are empty.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_push_message_accepts_either_description_or_content(): void
    {
        $onlyDesc = PushMessage::make('标题', '摘要');
        $this->assertSame('摘要', $onlyDesc->description);

        $onlyContent = PushMessage::make('标题', '', '正文');
        $this->assertSame('正文', $onlyContent->content);
    }

    public function test_service_provider_binds_client_non_singleton_for_octane_safety(): void
    {
        $container = new \Illuminate\Container\Container;
        $endpoint = 'https://push-a.example.com/push/demo';

        $container->bind(PushEndpointResolver::class, static function () use (&$endpoint): PushEndpointResolver {
            $captured = $endpoint;

            return new class($captured) implements PushEndpointResolver
            {
                public function __construct(private readonly string $url) {}

                public function resolveWebhookUrl(?string $channel = null): ?string
                {
                    return $this->url;
                }
            };
        });

        $provider = new \Sunmingyang\MessagePusher\MessagePusherServiceProvider($container);
        $provider->register();

        $this->assertFalse($container->isShared(MessagePusherClient::class));

        $dispatched = [];
        Bus::swap(new class($dispatched)
        {
            /** @param list<object> $dispatched */
            public function __construct(private array &$dispatched) {}

            public function dispatch(object $job): void
            {
                $this->dispatched[] = $job;
            }
        });

        $clientA = $container->make(MessagePusherClient::class);
        $this->assertTrue($clientA->dispatch(PushMessage::make('告警A', '第一次请求')));

        $endpoint = 'https://push-b.example.com/push/demo';
        $clientB = $container->make(MessagePusherClient::class);
        $this->assertNotSame($clientA, $clientB);
        $this->assertTrue($clientB->dispatch(PushMessage::make('告警B', 'Octane下一请求')));

        $this->assertCount(2, $dispatched);
        $this->assertSame('https://push-a.example.com/push/demo', $dispatched[0]->url);
        $this->assertSame('https://push-b.example.com/push/demo', $dispatched[1]->url);
    }
}
