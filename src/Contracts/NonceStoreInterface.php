<?php

declare(strict_types=1);

namespace GrowAImaster\WebsiteConnector\Contracts;

interface NonceStoreInterface
{
    public function isEphemeral(): bool;

    public function reserveNonce(string $siteId, string $nonce, int $timestampSec, int $ttlSeconds = 600, ?int $nowSec = null): bool;
}
