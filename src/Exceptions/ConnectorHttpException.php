<?php

declare(strict_types=1);

namespace GrowAImaster\WebsiteConnector\Exceptions;

class ConnectorHttpException extends \RuntimeException
{
    public string $errorCode;
    public int $statusCode;

    public function __construct(string $errorCode, string $message, int $statusCode = 400)
    {
        parent::__construct($message, $statusCode);
        $this->errorCode = $errorCode;
        $this->statusCode = $statusCode;
    }
}
