<?php

declare(strict_types=1);

use CarmeloSantana\PHPAgents\Exception\ClientHttpStatusException;
use CarmeloSantana\PHPAgents\Exception\ServerHttpStatusException;
use CarmeloSantana\PHPAgents\Message\UserMessage;
use CarmeloSantana\PHPAgents\Provider\OllamaProvider;
use CoquiBot\Coqui\Provider\ReactHttpClientAdapter;
use CoquiBot\Coqui\Provider\ReactHttpResponse;
use React\EventLoop\Loop;
use React\Http\Browser;
use React\Http\Message\Response;
use React\Http\Message\ResponseException;
use React\Promise\PromiseInterface;
use React\Stream\ThroughStream;
use Symfony\Component\HttpClient\Exception\ClientException;
use Symfony\Component\HttpClient\Exception\ServerException;

/** A PSR response whose body streams $body on the next loop tick, like requestStreaming(). */
function streamedErrorResponse(int $status, string $body): Response
{
    $stream = new ThroughStream();
    Loop::futureTick(static function () use ($stream, $body): void {
        $stream->end($body);
    });

    return new Response($status, ['Content-Type' => 'application/json'], $stream);
}

/**
 * A Browser stand-in that answers every request with $status and, like React's
 * Browser, rejects an error status unless withRejectErrorResponse(false) was set.
 */
function errorStatusBrowser(int $status): Browser
{
    return new class ($status) extends Browser {
        private bool $reject = true;

        public function __construct(private readonly int $status)
        {
            // Skip parent constructor — no real connector needed.
        }

        public function withTimeout($timeout): static
        {
            return $this;
        }

        public function withRejectErrorResponse($obeySuccessCode): static
        {
            $clone = clone $this;
            $clone->reject = (bool) $obeySuccessCode;

            return $clone;
        }

        public function requestStreaming($method, $url, $headers = [], $body = ''): PromiseInterface
        {
            $response = streamedErrorResponse($this->status, '{"error":{"message":"bad key"}}');

            return $this->reject
                ? \React\Promise\reject(new ResponseException($response))
                : \React\Promise\resolve($response);
        }
    };
}

test('an error response reports its status and throws Symfony status exceptions only when asked', function (int $status, string $exception) {
    $response = new ReactHttpResponse(\React\Promise\resolve(streamedErrorResponse($status, '{"error":"x"}')), 'https://provider.test/v1');

    expect($response->getStatusCode())->toBe($status)
        ->and($response->getContent(false))->toBe('{"error":"x"}')
        ->and(fn() => $response->getContent())->toThrow($exception)
        ->and(fn() => $response->getHeaders())->toThrow($exception)
        ->and(fn() => $response->toArray())->toThrow($exception);
})->with([
    'unauthorized' => [401, ClientException::class],
    'unavailable' => [503, ServerException::class],
]);

test('a provider streaming through the React adapter raises php-agents status exceptions', function (int $status, string $class) {
    $provider = new OllamaProvider('m', 'https://provider.test/v1', new ReactHttpClientAdapter(errorStatusBrowser($status)));

    expect(fn() => iterator_to_array($provider->streamEvents([new UserMessage('hi')]), false))
        ->toThrow($class, "Provider returned HTTP {$status}");
})->with([
    'unauthorized' => [401, ClientHttpStatusException::class],
    'unavailable' => [503, ServerHttpStatusException::class],
]);

test('an error body that arrives with the headers can still be read after the status check', function () {
    // A real connection emits the first body bytes in the same tick the headers
    // resolve; nothing listens yet when the caller only asked for the status.
    $stream = new ThroughStream();
    $deferred = new \React\Promise\Deferred();
    $response = new ReactHttpResponse($deferred->promise(), 'https://provider.test/v1');
    Loop::futureTick(static function () use ($deferred, $stream): void {
        $deferred->resolve(new Response(401, ['Content-Type' => 'application/json'], $stream));
        $stream->end('{"error":{"message":"Invalid API key"}}');
    });

    expect($response->getStatusCode())->toBe(401);
    \React\Async\delay(0.01);

    expect($response->getContent(false))->toBe('{"error":{"message":"Invalid API key"}}');
});

test('an error body is held to one MiB', function () {
    $response = new ReactHttpResponse(\React\Promise\resolve(streamedErrorResponse(500, str_repeat('x', 2_000_000))));

    expect(strlen($response->getContent(false)))->toBe(1_048_576);
});
