<?php

declare(strict_types=1);

namespace Octoryn;

use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Opis\JsonSchema\Validator;
use Psr\Http\Message\ResponseInterface;

final class Client
{
    private readonly ClientInterface $http;
    private readonly string $apiKey;
    private readonly string $baseUri;

    public function __construct(
        string $apiKey,
        string $baseUri = 'https://api.octoryn.dev/v1/',
        ?ClientInterface $http = null,
    ) {
        if (trim($apiKey) === '') {
            throw new \InvalidArgumentException('Octoryn API key is required.');
        }
        $this->apiKey = $apiKey;
        $this->baseUri = rtrim($baseUri, '/') . '/';
        $this->http = $http ?? new HttpClient([
            'timeout' => 600,
            'http_errors' => false,
        ]);
    }

    /** @param array<string, mixed> $options */
    public function generateText(array $options): TextResult
    {
        $response = $this->request($this->buildRequest($options, false), false);
        return $this->normalize($this->decodeResponse($response), $this->governance($response));
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $schema
     */
    public function generateObject(
        array $options,
        array $schema,
        string $schemaName = 'response',
        ?string $schemaDescription = null,
    ): ObjectResult {
        $payload = $this->buildRequest($options, false);
        $payload['response_format'] = [
            'type' => 'json_schema',
            'json_schema' => [
                'name' => $schemaName,
                'description' => $schemaDescription,
                'strict' => true,
                'schema' => $schema,
            ],
        ];
        $response = $this->request($payload, false);
        $result = $this->normalize(
            $this->decodeResponse($response),
            $this->governance($response),
        );
        try {
            $object = json_decode($result->text, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new StructuredOutputException(
                $result->text,
                'Octoryn structured output is not valid JSON.',
                $error,
            );
        }
        $schemaObject = json_decode(
            json_encode($schema, JSON_THROW_ON_ERROR),
            flags: JSON_THROW_ON_ERROR,
        );
        if (!is_object($schemaObject)) {
            throw new \InvalidArgumentException('JSON Schema must be an object.');
        }
        $validation = (new Validator())->validate($object, $schemaObject);
        if (!$validation->isValid()) {
            throw new StructuredOutputException(
                $result->text,
                'Octoryn structured output does not match the requested JSON Schema.',
            );
        }
        return new ObjectResult(
            json_decode($result->text, true, flags: JSON_THROW_ON_ERROR),
            $result,
        );
    }

    /** @param array<string, mixed> $options */
    public function streamText(array $options): TextStream
    {
        $response = $this->request($this->buildRequest($options, true), true);
        return new TextStream(
            $response->getBody(),
            $this->governance($response),
        );
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function buildRequest(array $options, bool $stream): array
    {
        $model = $options['model'] ?? null;
        if (!is_string($model) || trim($model) === '') {
            throw new \InvalidArgumentException('Model is required.');
        }
        $hasPrompt = array_key_exists('prompt', $options);
        $hasMessages = array_key_exists('messages', $options);
        if ($hasPrompt === $hasMessages) {
            throw new \InvalidArgumentException(
                'Pass exactly one of prompt or messages.',
            );
        }
        $messages = [];
        if (isset($options['system'])) {
            $messages[] = ['role' => 'system', 'content' => $options['system']];
        }
        if ($hasPrompt) {
            $messages[] = ['role' => 'user', 'content' => $options['prompt']];
        } else {
            if (!is_array($options['messages'])) {
                throw new \InvalidArgumentException('Messages must be an array.');
            }
            $messages = [...$messages, ...$options['messages']];
        }
        $payload = [
            'model' => $model,
            'messages' => $messages,
            'stream' => $stream,
        ];
        $mapping = [
            'temperature' => 'temperature',
            'topP' => 'top_p',
            'maxOutputTokens' => 'max_tokens',
            'tools' => 'tools',
            'toolChoice' => 'tool_choice',
            'metadata' => 'metadata',
        ];
        foreach ($mapping as $input => $output) {
            if (array_key_exists($input, $options)) {
                $payload[$output] = $options[$input];
            }
        }
        return $payload;
    }

    /** @param array<string, mixed> $payload */
    private function request(array $payload, bool $stream): ResponseInterface
    {
        try {
            $response = $this->http->request(
                'POST',
                $this->baseUri . 'chat/completions',
                [
                'json' => $payload,
                'stream' => $stream,
                'headers' => [
                    'Authorization' => 'Bearer ' . $this->apiKey,
                    'User-Agent' => 'octoryn-php/0.1.0',
                    'X-Octoryn-Sdk' => 'php/0.1.0',
                    'Accept' => $stream
                        ? 'text/event-stream'
                        : 'application/json',
                ],
                ],
            );
        } catch (GuzzleException $error) {
            throw new \RuntimeException('Octoryn request failed.', 0, $error);
        }
        if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
            $this->throwApiError($response);
        }
        return $response;
    }

    /** @return array<string, mixed> */
    private function decodeResponse(ResponseInterface $response): array
    {
        $decoded = json_decode(
            (string) $response->getBody(),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        if (!is_array($decoded)) {
            throw new \UnexpectedValueException('Octoryn response must be an object.');
        }
        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @param array<string, mixed> $response
     */
    private function normalize(
        array $response,
        GovernanceMetadata $governance,
    ): TextResult {
        $choices = $response['choices'] ?? null;
        if (!is_array($choices)) {
            throw new \UnexpectedValueException(
                'Octoryn response contained no choices.',
            );
        }
        $choice = $choices[0] ?? null;
        if (!is_array($choice)) {
            throw new \UnexpectedValueException(
                'Octoryn response contained no choices.',
            );
        }
        $message = is_array($choice['message'] ?? null)
            ? $choice['message']
            : [];
        $content = $message['content'] ?? null;
        $text = is_string($content) ? $content : $this->textParts($content);
        $toolCalls = [];
        $rawToolCalls = $message['tool_calls'] ?? [];
        if (!is_array($rawToolCalls)) {
            $rawToolCalls = [];
        }
        foreach ($rawToolCalls as $call) {
            if (!is_array($call) || !is_array($call['function'] ?? null)) {
                continue;
            }
            $function = $call['function'];
            $toolCalls[] = new ToolCall(
                self::stringValue($call['id'] ?? null),
                self::stringValue($function['name'] ?? null),
                self::stringValue($function['arguments'] ?? null, '{}'),
                self::stringValue($call['type'] ?? null, 'function'),
            );
        }
        $finishReason = $choice['finish_reason'] ?? null;
        $usage = $response['usage'] ?? null;
        /** @var array<string, mixed>|null $usage */
        $usage = is_array($usage) ? $usage : null;
        return new TextResult(
            $text,
            $toolCalls,
            is_string($finishReason) ? $finishReason : null,
            $usage,
            $governance,
            $response,
        );
    }

    private function textParts(mixed $content): string
    {
        if (!is_array($content)) {
            return '';
        }
        $text = '';
        foreach ($content as $part) {
            if (
                is_array($part)
                && ($part['type'] ?? null) === 'text'
                && is_string($part['text'] ?? null)
            ) {
                $text .= $part['text'];
            }
        }
        return $text;
    }

    private function governance(ResponseInterface $response): GovernanceMetadata
    {
        $header = static fn (string $name): ?string =>
            $response->hasHeader($name)
                ? $response->getHeaderLine($name)
                : null;
        $cost = $header('X-Octoryn-Estimated-Cost');
        return new GovernanceMetadata(
            $header('X-Octoryn-Run-Id'),
            $header('X-Octoryn-Upstream'),
            $header('X-Octoryn-Byok'),
            $header('X-Octoryn-Region'),
            $header('X-Octoryn-Route'),
            $header('X-Octoryn-Policy-Decision'),
            $header('X-Octoryn-Evidence-Hash'),
            $cost === null ? null : (float) $cost,
        );
    }

    private function throwApiError(ResponseInterface $response): never
    {
        $body = json_decode((string) $response->getBody(), true);
        $rawError = is_array($body) ? ($body['error'] ?? null) : null;
        $error = is_array($rawError) ? $rawError : [];
        $retry = $response->getHeaderLine('Retry-After');
        throw new ApiException(
            $response->getStatusCode(),
            self::stringValue(
                $error['message'] ?? null,
                $response->getReasonPhrase(),
            ),
            is_string($error['code'] ?? null) ? $error['code'] : null,
            is_string($error['type'] ?? null) ? $error['type'] : null,
            $response->getHeaderLine('X-Request-Id') ?: null,
            $retry === '' ? null : (int) $retry,
        );
    }

    private static function stringValue(
        mixed $value,
        string $default = '',
    ): string {
        return is_string($value) ? $value : $default;
    }
}
