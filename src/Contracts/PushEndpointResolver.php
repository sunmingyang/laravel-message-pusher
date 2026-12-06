<?php

namespace Sunmingyang\MessagePusher\Contracts;

/**
 * 解析目标推送地址（从各业务项目数据库配置表读取，禁止将业务 Webhook 写入 .env）。
 */
interface PushEndpointResolver
{
    public function resolveWebhookUrl(?string $channel = null): ?string;
}
