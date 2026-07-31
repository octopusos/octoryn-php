<?php

declare(strict_types=1);

namespace Octoryn;

use JsonException;

final readonly class ToolCall
{
    public function __construct(
        public string $id,
        public string $name,
        public string $arguments,
        public string $type = 'function',
    ) {
    }

    /** @return array<string, mixed> */
    public function decodeInput(): array
    {
        $value = json_decode($this->arguments, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($value)) {
            throw new JsonException('Tool arguments must decode to an object.');
        }
        /** @var array<string, mixed> $value */
        return $value;
    }
}
