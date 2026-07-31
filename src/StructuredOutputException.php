<?php

declare(strict_types=1);

namespace Octoryn;

final class StructuredOutputException extends \RuntimeException
{
    public function __construct(
        public readonly string $rawOutput,
        string $message,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
