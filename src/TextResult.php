<?php

declare(strict_types=1);

namespace Octoryn;

final readonly class TextResult
{
    /**
     * @param list<ToolCall> $toolCalls
     * @param array<string, mixed>|null $usage
     * @param array<string, mixed>|null $response
     */
    public function __construct(
        public string $text,
        public array $toolCalls,
        public ?string $finishReason,
        public ?array $usage,
        public GovernanceMetadata $octoryn,
        public ?array $response,
    ) {
    }
}
