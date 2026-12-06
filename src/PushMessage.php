<?php

namespace Sunmingyang\MessagePusher;

use InvalidArgumentException;

/**
 * 不可变推送消息 DTO（原生兼容 message-pusher API 字段）。
 */
final readonly class PushMessage
{
    public const CHANNEL_ALERT = 'alert';

    public const CHANNEL_NOTICE = 'notice';

    public const CHANNEL_DIGEST = 'digest';

    /** @var list<string> */
    public const ALLOWED_CHANNELS = [
        self::CHANNEL_ALERT,
        self::CHANNEL_NOTICE,
        self::CHANNEL_DIGEST,
    ];

    /**
     * @param  array<string, mixed>  $extra
     */
    public function __construct(
        public string $title,
        public string $description = '',
        public string $content = '',
        public ?string $url = null,
        public ?string $channel = null,
        public array $extra = [],
    ) {
        if (trim($this->description) === '' && trim($this->content) === '') {
            throw new InvalidArgumentException('Push message description or content must not both be empty.');
        }

        if ($this->channel !== null) {
            self::assertValidChannel($this->channel);
        }

        if (array_key_exists('channel', $this->extra) && $this->extra['channel'] !== null) {
            self::assertValidChannel(is_string($this->extra['channel']) ? $this->extra['channel'] : get_debug_type($this->extra['channel']));
        }
    }

    public static function make(string $title, string $description = '', string $content = ''): self
    {
        return new self($title, $description, $content);
    }

    public static function forApp(
        string $env,
        string $app,
        string $summary,
        string $description = '',
        string $content = '',
    ): self {
        $env = trim($env);
        $app = trim($app);
        $summary = trim($summary);

        if ($env === '' || $app === '' || $summary === '') {
            throw new InvalidArgumentException('Push message env, app, and summary must not be empty.');
        }

        return new self(sprintf('[%s][%s] %s', $env, $app, $summary), $description, $content);
    }

    public function withUrl(?string $url): self
    {
        return new self($this->title, $this->description, $this->content, $url, $this->channel, $this->extra);
    }

    public function withChannel(?string $channel): self
    {
        return new self($this->title, $this->description, $this->content, $this->url, $channel, $this->extra);
    }

    /** @param  array<string, mixed>  $extra */
    public function withExtra(array $extra): self
    {
        return new self($this->title, $this->description, $this->content, $this->url, $this->channel, array_merge($this->extra, $extra));
    }

    /**
     * @param  list<string>  $headers
     * @param  list<list<string>>  $rows
     */
    public static function markdownTable(array $headers, array $rows): string
    {
        $escape = static fn (string $v): string => str_replace(["\r", "\n", '|'], [' ', ' ', '/'], $v);
        $lines = [
            '| '.implode(' | ', array_map($escape, $headers)).' |',
            '| '.implode(' | ', array_fill(0, count($headers), '---')).' |',
        ];
        foreach ($rows as $row) {
            $lines[] = '| '.implode(' | ', array_map($escape, $row)).' |';
        }

        return implode("\n", $lines);
    }

    /** @return array<string, mixed> */
    public function toPayload(): array
    {
        $payload = array_merge($this->extra, [
            'title' => $this->title,
            'description' => $this->description !== '' ? $this->description : $this->title,
            'content' => $this->content !== '' ? $this->content : ($this->description !== '' ? $this->description : $this->title),
        ]);

        if ($this->url !== null && trim($this->url) !== '') {
            $payload['url'] = trim($this->url);
        }

        if ($this->channel !== null) {
            $payload['channel'] = $this->channel;
        }

        return $payload;
    }

    private static function assertValidChannel(string $channel): void
    {
        if (! in_array($channel, self::ALLOWED_CHANNELS, true)) {
            throw new InvalidArgumentException(
                sprintf('Unsupported push channel [%s]. Allowed channels: %s.', $channel, implode(', ', self::ALLOWED_CHANNELS))
            );
        }
    }
}
