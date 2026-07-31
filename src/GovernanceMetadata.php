<?php

declare(strict_types=1);

namespace Octoryn;

final readonly class GovernanceMetadata
{
    public function __construct(
        public ?string $runId = null,
        public ?string $upstream = null,
        public ?string $byok = null,
        public ?string $region = null,
        public ?string $route = null,
        public ?string $policyDecision = null,
        public ?string $evidenceHash = null,
        public ?float $estimatedCost = null,
    ) {
    }
}
