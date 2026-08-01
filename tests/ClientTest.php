<?php

declare(strict_types=1);

namespace Octoryn\Tests;

use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Octoryn\ApiException;
use Octoryn\Client;
use Octoryn\StructuredOutputException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

final class ClientTest extends TestCase
{
    public function testGenerateTextToolsAndGovernance(): void
    {
        $history = [];
        $client = $this->client([
            new Response(200, [
                'Content-Type' => 'application/json',
                'X-Octoryn-Run-Id' => 'run_php',
                'X-Octoryn-Region' => 'au-sydney',
                'X-Octoryn-Estimated-Cost' => '0.001',
            ], self::fixture('chat-completion.json')),
        ], $history);

        $result = $client->generateText([
            'model' => 'policy/frontier',
            'prompt' => 'Weather?',
            'tools' => [[
                'type' => 'function',
                'function' => [
                    'name' => 'getWeather',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'city' => ['type' => 'string'],
                        ],
                    ],
                ],
            ]],
        ]);

        self::assertSame('Governed answer', $result->text);
        self::assertSame('Sydney', $result->toolCalls[0]->decodeInput()['city']);
        self::assertSame('run_php', $result->octoryn->runId);
        self::assertSame('au-sydney', $result->octoryn->region);
        self::assertSame(0.001, $result->octoryn->estimatedCost);
        self::assertSame(
            'Bearer test-key',
            $history[0]['request']->getHeaderLine('Authorization'),
        );
        self::assertSame('/v1/chat/completions', $history[0]['request']->getUri()->getPath());
    }

    public function testGenerateObjectValidatesJsonSchema(): void
    {
        $history = [];
        $client = $this->client([
            new Response(200, [], json_encode([
                'choices' => [[
                    'message' => [
                        'role' => 'assistant',
                        'content' => '{"risk":"low","score":7}',
                    ],
                    'finish_reason' => 'stop',
                ]],
            ], JSON_THROW_ON_ERROR)),
        ], $history);

        $result = $client->generateObject(
            ['model' => 'policy/risk', 'prompt' => 'Assess'],
            [
                'type' => 'object',
                'properties' => [
                    'risk' => ['type' => 'string'],
                    'score' => ['type' => 'number'],
                ],
                'required' => ['risk', 'score'],
                'additionalProperties' => false,
            ],
            'risk_assessment',
        );

        self::assertSame(['risk' => 'low', 'score' => 7], $result->object);
        $request = json_decode(
            (string) $history[0]['request']->getBody(),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        self::assertSame(
            'json_schema',
            $request['response_format']['type'],
        );
        self::assertTrue(
            $request['response_format']['json_schema']['strict'],
        );
    }

    public function testStructuredValidationPreservesRawOutput(): void
    {
        $client = $this->client([
            new Response(200, [], json_encode([
                'choices' => [[
                    'message' => [
                        'role' => 'assistant',
                        'content' => '{"risk":42}',
                    ],
                    'finish_reason' => 'stop',
                ]],
            ], JSON_THROW_ON_ERROR)),
        ]);

        try {
            $client->generateObject(
                ['model' => 'policy/risk', 'prompt' => 'Assess'],
                [
                    'type' => 'object',
                    'properties' => ['risk' => ['type' => 'string']],
                    'required' => ['risk'],
                ],
            );
            self::fail('Expected StructuredOutputException.');
        } catch (StructuredOutputException $error) {
            self::assertSame('{"risk":42}', $error->rawOutput);
        }
    }

    public function testStreamIsReplayableAndAssemblesSplitTools(): void
    {
        $client = $this->client([
            new Response(200, [
                'Content-Type' => 'text/event-stream',
                'X-Octoryn-Upstream' => 'anthropic',
            ], Utils::streamFor(self::fixture('chat-stream.sse'))),
        ]);

        $stream = $client->streamText([
            'model' => 'policy/frontier',
            'prompt' => 'Weather?',
        ]);
        $first = iterator_to_array($stream);
        $second = iterator_to_array($stream);
        $result = $stream->result();

        self::assertEquals($first, $second);
        self::assertSame('Octoryn', $result->text);
        self::assertSame('Sydney', $result->toolCalls[0]->decodeInput()['city']);
        self::assertSame('anthropic', $result->octoryn->upstream);
        self::assertContains(
            'tool-call-delta',
            array_map(static fn ($event) => $event->type, $first),
        );
    }

    public function testMapsApiErrors(): void
    {
        $client = $this->client([
            new Response(429, ['Retry-After' => '2'], json_encode([
                'error' => [
                    'code' => 'quota_exceeded',
                    'message' => 'budget exhausted',
                ],
            ], JSON_THROW_ON_ERROR)),
        ]);

        try {
            $client->generateText([
                'model' => 'policy/frontier',
                'prompt' => 'hello',
            ]);
            self::fail('Expected ApiException.');
        } catch (ApiException $error) {
            self::assertSame('quota_exceeded', $error->errorCode);
            self::assertSame(2, $error->retryAfter);
        }
    }

    public function testCancellationStopsStream(): void
    {
        $client = $this->client([
            new Response(200, [], Utils::streamFor(
                "data: {\"choices\":[{\"delta\":{\"content\":\"started\"}}]}\n\n",
            )),
        ]);
        $stream = $client->streamText([
            'model' => 'policy/frontier',
            'prompt' => 'hello',
        ]);
        $stream->cancel();
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('cancelled');
        $stream->result();
    }

    /**
     * @param list<Response> $responses
     * @param list<array{request: RequestInterface, response: mixed, error: mixed, options: array<string, mixed>}> $history
     */
    private function client(array $responses, array &$history = []): Client
    {
        $mock = new MockHandler($responses);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        return new Client(
            'test-key',
            'https://router.test/v1/',
            new HttpClient([
                'handler' => $stack,
                'http_errors' => false,
            ]),
        );
    }

    private static function fixture(string $name): string
    {
        $monorepoPath = __DIR__ . '/../../sdk-conformance/v1/' . $name;
        $mirrorPath = __DIR__ . '/../sdk-conformance/v1/' . $name;
        $contents = file_get_contents(
            file_exists($monorepoPath) ? $monorepoPath : $mirrorPath,
        );
        if ($contents === false) {
            throw new \RuntimeException('Missing conformance fixture: ' . $name);
        }
        return $contents;
    }
}
