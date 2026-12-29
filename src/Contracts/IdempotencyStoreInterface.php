<?php

declare(strict_types=1);

namespace GrowAImaster\WebsiteConnector\Contracts;

interface IdempotencyStoreInterface
{
    /** @return array{statusCode: int, body: array<string, mixed>, createdAt: string}|null */
    public function getIdempotencyRecord(string $siteId, string $key): ?array;

    /** @param array<string, mixed> $body */
    public function saveIdempotencyRecord(string $siteId, string $key, int $statusCode, array $body): void;
}
