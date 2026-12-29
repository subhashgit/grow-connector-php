<?php

declare(strict_types=1);

namespace GrowAImaster\WebsiteConnector\Contracts;

interface NativeSchemaAdapterInterface extends DatabaseAdapterInterface
{
    public function getStorageMode(): string;

    public function getDatabaseType(): string;

    public function getOrmAdapter(): ?string;

    /** @return array<string, mixed> */
    public function discoverSchema(): array;

    /**
     * @param array<string, mixed> $req
     * @return array<string, mixed>
     */
    public function validateMapping(array $req): array;

    /**
     * @param array<string, mixed> $req
     * @return array<string, mixed>
     */
    public function previewMapping(array $req): array;

    public function deleteArticle(string $externalArticleId): bool;
}
