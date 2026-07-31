<?php

declare(strict_types=1);

namespace Octoryn;

final class ApiException extends \RuntimeException
{
    public function __construct(
        public readonly int $statusCode,
        string $message,
        public readonly ?string $errorCode = null,
        public readonly ?string $errorType = null,
        public readonly ?string $requestId = null,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message, $statusCode);
    }
}
