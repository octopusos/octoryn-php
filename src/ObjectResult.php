<?php

declare(strict_types=1);

namespace Octoryn;

final readonly class ObjectResult
{
    public function __construct(
        public mixed $object,
        public TextResult $result,
    ) {
    }
}
