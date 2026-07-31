<?php

declare(strict_types=1);

namespace Octoryn;

use Generator;
use IteratorAggregate;
use Psr\Http\Message\StreamInterface;
use Traversable;

/** @implements IteratorAggregate<int, StreamEvent> */
final class TextStream implements IteratorAggregate
{
    /** @var list<StreamEvent> */
    private array $events = [];
    /** @var Generator<int, StreamEvent, mixed, void>|null */
    private ?Generator $source = null;
    private bool $started = false;
    private bool $complete = false;
    private ?TextResult $result = null;
    private ?\Throwable $error = null;

    public function __construct(
        private readonly StreamInterface $body,
        private readonly GovernanceMetadata $governance,
    ) {
    }

    /** @return Traversable<int, StreamEvent> */
    public function getIterator(): Traversable
    {
        foreach ($this->events as $event) {
            yield $event;
        }
        if ($this->complete) {
            if ($this->error !== null) {
                throw $this->error;
            }
            return;
        }
        $this->source ??= $this->consume();
        if (!$this->started) {
            $this->source->rewind();
            $this->started = true;
        }
        while ($this->source->valid()) {
            $event = $this->source->current();
            $this->events[] = $event;
            yield $event;
            $this->source->next();
        }
        if ($this->error !== null) {
            throw $this->error;
        }
    }

    public function result(): TextResult
    {
        if (!$this->complete) {
            foreach ($this as $_) {
            }
        }
        if ($this->error !== null) {
            throw $this->error;
        }
        return $this->result
            ?? throw new \LogicException('Octoryn stream has no final result.');
    }

    public function cancel(): void
    {
        $this->body->close();
        $this->error = new \RuntimeException('Octoryn stream cancelled.');
        $this->complete = true;
    }

    /** @return Generator<int, StreamEvent> */
    private function consume(): Generator
    {
        $text = '';
        $usage = null;
        $finishReason = null;
        /** @var array<int, array{id: string, type: string, name: string, arguments: string}> $tools */
        $tools = [];
        /** @var list<string> $data */
        $data = [];
        $buffer = '';
        $done = false;
        try {
            yield new StreamEvent('start', octoryn: $this->governance);
            while (!$this->body->eof()) {
                $buffer .= $this->body->read(1024);
                while (($newline = strpos($buffer, "\n")) !== false) {
                    $line = rtrim(substr($buffer, 0, $newline), "\r");
                    $buffer = substr($buffer, $newline + 1);
                    if ($line !== '') {
                        if (str_starts_with($line, 'data:')) {
                            $data[] = ltrim(substr($line, 5));
                        }
                        continue;
                    }
                    if ($data === []) {
                        continue;
                    }
                    $payload = implode("\n", $data);
                    $data = [];
                    if ($payload === '[DONE]') {
                        $done = true;
                        break 2;
                    }
                    foreach ($this->apply(
                        $payload,
                        $text,
                        $usage,
                        $finishReason,
                        $tools,
                    ) as $event) {
                        yield $event;
                    }
                }
            }
            if (!$done && $buffer !== '') {
                $line = rtrim($buffer, "\r\n");
                if (str_starts_with($line, 'data:')) {
                    $data[] = ltrim(substr($line, 5));
                }
            }
            if (!$done && $data === ['[DONE]']) {
                $done = true;
            }
            if (!$done) {
                throw new \RuntimeException(
                    'Octoryn stream ended before [DONE].',
                );
            }
            $calls = [];
            ksort($tools);
            foreach ($tools as $tool) {
                $call = new ToolCall(
                    $tool['id'],
                    $tool['name'],
                    $tool['arguments'],
                    $tool['type'],
                );
                $calls[] = $call;
                yield new StreamEvent('tool-call', toolCall: $call);
            }
            yield new StreamEvent(
                'finish',
                finishReason: $finishReason,
                octoryn: $this->governance,
            );
            $this->result = new TextResult(
                $text,
                $calls,
                $finishReason,
                $usage,
                $this->governance,
                null,
            );
            $this->complete = true;
        } catch (\Throwable $error) {
            $this->error = $error;
            $this->complete = true;
            yield new StreamEvent(
                'error',
                octoryn: $this->governance,
                error: $error,
            );
        }
    }

    /**
     * @param array<string, mixed>|null $usage
     * @param array<int, array{id: string, type: string, name: string, arguments: string}> $tools
     * @return Generator<int, StreamEvent>
     */
    private function apply(
        string $payload,
        string &$text,
        ?array &$usage,
        ?string &$finishReason,
        array &$tools,
    ): Generator {
        $chunk = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($chunk)) {
            throw new \UnexpectedValueException(
                'Octoryn stream event must be an object.',
            );
        }
        /** @var array<string, mixed> $chunk */
        $recognized = false;
        $rawUsage = $chunk['usage'] ?? null;
        if (is_array($rawUsage)) {
            /** @var array<string, mixed> $rawUsage */
            $usage = $rawUsage;
            yield new StreamEvent('usage', usage: $usage);
            $recognized = true;
        }
        $choices = $chunk['choices'] ?? [];
        if (!is_array($choices)) {
            $choices = [];
        }
        foreach ($choices as $choice) {
            if (!is_array($choice)) {
                continue;
            }
            $delta = is_array($choice['delta'] ?? null)
                ? $choice['delta']
                : [];
            if (is_string($delta['content'] ?? null)) {
                $text .= $delta['content'];
                yield new StreamEvent('text-delta', text: $delta['content']);
                $recognized = true;
            }
            $reasoning = $delta['reasoning']
                ?? $delta['reasoning_content']
                ?? null;
            if (is_string($reasoning)) {
                yield new StreamEvent('reasoning-delta', text: $reasoning);
                $recognized = true;
            }
            $toolParts = $delta['tool_calls'] ?? [];
            if (!is_array($toolParts)) {
                $toolParts = [];
            }
            foreach ($toolParts as $part) {
                if (!is_array($part)) {
                    continue;
                }
                /** @var array<string, mixed> $part */
                $rawIndex = $part['index'] ?? 0;
                $index = is_int($rawIndex) ? $rawIndex : 0;
                $starting = !isset($tools[$index]);
                $tools[$index] ??= [
                    'id' => '',
                    'type' => 'function',
                    'name' => '',
                    'arguments' => '',
                ];
                if (is_string($part['id'] ?? null)) {
                    $tools[$index]['id'] = $part['id'];
                }
                if (is_string($part['type'] ?? null)) {
                    $tools[$index]['type'] = $part['type'];
                }
                $function = is_array($part['function'] ?? null)
                    ? $part['function']
                    : [];
                $name = $function['name'] ?? null;
                $arguments = $function['arguments'] ?? null;
                $tools[$index]['name'] .= is_string($name) ? $name : '';
                $tools[$index]['arguments'] .= is_string($arguments)
                    ? $arguments
                    : '';
                if ($starting) {
                    yield new StreamEvent(
                        'tool-call-start',
                        providerEvent: $part,
                    );
                }
                yield new StreamEvent(
                    'tool-call-delta',
                    providerEvent: $part,
                );
                $recognized = true;
            }
            if (is_string($choice['finish_reason'] ?? null)) {
                $finishReason = $choice['finish_reason'];
            }
        }
        if (!$recognized) {
            yield new StreamEvent('provider-event', providerEvent: $chunk);
        }
    }
}
