<?php

declare(strict_types=1);

namespace GrowAImaster\WebsiteConnector\Contracts;

interface DatabaseAdapterInterface
{
    public function healthCheck(): bool;

    /** @return array<string, bool> */
    public function capabilities(): array;

    /** @return array<string, mixed>|null */
    public function findArticleByExternalId(string $externalArticleId): ?array;

    /**
     * @param array<string, mixed> $article
     * @return array<string, mixed>
     */
    public function createArticle(array $article): array;

    /**
     * @param array<string, mixed> $patch
     * @return array<string, mixed>|null
     */
    public function updateArticle(string $externalArticleId, array $patch): ?array;

    /**
     * @param array{externalArticleId:string, slug:string, sourceUrl:string, bytes:string, mimeType:string, filename:string, altText:string} $image
     * @return array{url:string}
     */
    public function storeFeaturedImage(array $image): array;
}
