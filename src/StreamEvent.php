<?php

declare(strict_types=1);

namespace Octoryn;

final readonly class StreamEvent
{
    /**
     * @param array<string, mixed>|null $usage
     * @param array<string, mixed>|null $providerEvent
     */
    public function __construct(
        public string $type,
        public ?string $text = null,
        public ?ToolCall $toolCall = null,
        public ?array $usage = null,
        public ?string $finishReason = null,
        public ?GovernanceMetadata $octoryn = null,
        public ?array $providerEvent = null,
        public ?\Throwable $error = null,
    ) {
    }
}
