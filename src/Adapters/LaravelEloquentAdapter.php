<?php

declare(strict_types=1);

namespace GrowAImaster\WebsiteConnector\Adapters;

use GrowAImaster\WebsiteConnector\Contracts\DatabaseAdapterInterface;
use GrowAImaster\WebsiteConnector\Contracts\IdempotencyStoreInterface;
use GrowAImaster\WebsiteConnector\Contracts\NonceStoreInterface;

/**
 * Laravel Eloquent + PDO wrapper bridging Laravel's DB/Eloquent models into GrowAImaster Protocol v1
 * while keeping connector nonces & idempotency inside dedicated connector tables (`gwa_nonces`, `gwa_idempotency`).
 */
class LaravelEloquentAdapter implements DatabaseAdapterInterface, NonceStoreInterface, IdempotencyStoreInterface
{
    private PdoConnectorStore $connectorStore;
    /** @var callable(string):?array<string, mixed> */
    private $findArticle;
    /** @var callable(array<string, mixed>):array<string, mixed> */
    private $createArticle;
    /** @var callable(string, array<string, mixed>):?array<string, mixed> */
    private $updateArticle;
    /** @var callable(array<string, mixed>):array{url:string}|null */
    private $storeImage;
    /** @var callable(string):bool|null */
    private $deleteArticle;

    /**
     * @param callable(string):?array<string, mixed> $findArticle
     * @param callable(array<string, mixed>):array<string, mixed> $createArticle
     * @param callable(string, array<string, mixed>):?array<string, mixed> $updateArticle
     * @param callable(array<string, mixed>):array{url:string}|null $storeImage
     * @param callable(string):bool|null $deleteArticle
     */
    public function __construct(
        \PDO $pdo,
        string $siteUrl,
        callable $findArticle,
        callable $createArticle,
        callable $updateArticle,
        ?callable $storeImage = null,
        ?callable $deleteArticle = null
    ) {
        $this->connectorStore = new PdoConnectorStore($pdo, $siteUrl);
        $this->findArticle = $findArticle;
        $this->createArticle = $createArticle;
        $this->updateArticle = $updateArticle;
        $this->storeImage = $storeImage;
        $this->deleteArticle = $deleteArticle;
    }

    public function supportsDelete(): bool
    {
        return $this->deleteArticle !== null;
    }

    public function deleteArticle(string $externalArticleId): bool
    {
        if ($this->deleteArticle === null) {
            throw new \GrowAImaster\WebsiteConnector\Exceptions\ConnectorHttpException(
                'NOT_SUPPORTED',
                'Delete callback is not configured on LaravelEloquentAdapter.',
                501
            );
        }
        return (bool) ($this->deleteArticle)($externalArticleId);
    }

    public function isEphemeral(): bool
    {
        return false;
    }

    public function healthCheck(): bool
    {
        return $this->connectorStore->healthCheck();
    }

    public function capabilities(): array
    {
        return [
            'createArticle' => true,
            'updateArticle' => true,
            'drafts' => true,
            'publish' => true,
            'featuredImageUpload' => $this->storeImage !== null,
            'seoMetadata' => true,
            'categories' => true,
            'tags' => true,
            'statusLookup' => true,
            'asyncProcessing' => false,
            'nativeScheduling' => false,
        ];
    }

    public function findArticleByExternalId(string $externalArticleId): ?array
    {
        return ($this->findArticle)($externalArticleId);
    }

    public function createArticle(array $article): array
    {
        return ($this->createArticle)($article);
    }

    public function updateArticle(string $externalArticleId, array $patch): ?array
    {
        return ($this->updateArticle)($externalArticleId, $patch);
    }

    public function storeFeaturedImage(array $image): array
    {
        if ($this->storeImage !== null) {
            return ($this->storeImage)($image);
        }
        return ['url' => $image['sourceUrl']];
    }

    public function reserveNonce(string $siteId, string $nonce, int $timestampSec, int $ttlSeconds = 600, ?int $nowSec = null): bool
    {
        return $this->connectorStore->reserveNonce($siteId, $nonce, $timestampSec, $ttlSeconds, $nowSec);
    }

    public function getIdempotencyRecord(string $siteId, string $key): ?array
    {
        return $this->connectorStore->getIdempotencyRecord($siteId, $key);
    }

    public function saveIdempotencyRecord(string $siteId, string $key, int $statusCode, array $body): void
    {
        $this->connectorStore->saveIdempotencyRecord($siteId, $key, $statusCode, $body);
    }
}
