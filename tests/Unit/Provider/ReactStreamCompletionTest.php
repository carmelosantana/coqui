<?php

declare(strict_types=1);

use CarmeloSantana\PHPAgents\Exception\ProviderException;
use CarmeloSantana\PHPAgents\Message\UserMessage;
use CarmeloSantana\PHPAgents\Provider\OllamaProvider;
use CarmeloSantana\PHPAgents\Provider\Stream\Finish;
use CarmeloSantana\PHPAgents\Provider\Stream\TextDelta;
use CoquiBot\Coqui\Exception\ProviderErrorClassifier;
use CoquiBot\Coqui\Provider\FallbackProvider;
use CoquiBot\Coqui\Provider\ReactHttpClientAdapter;
use React\EventLoop\Loop;
use React\Http\Browser;
use React\Http\Message\Response as ReactResponse;
use React\Promise\PromiseInterface;
use React\Stream\ThroughStream;

/**
 * A Browser whose streaming request answers 200 text/event-stream and then
 * plays the given SSE frames from the event loop. The last frame is written
 * by end(), so it arrives in the same tick as the stream's end.
 *
 * @param list<string> $frames
 */
function makeSseBrowser(array $frames): Browser
{
    return new class ($frames) extends Browser {
        /** @param list<string> $frames */
        public function __construct(private readonly array $frames) {}

        public function requestStreaming($method, $url, $headers = [], $body = ''): PromiseInterface
        {
            $body = new ThroughStream();
            $frames = $this->frames;
            $last = array_pop($frames);

            Loop::addTimer(0.01, static function () use ($body, $frames, $last): void {
                foreach ($frames as $frame) {
                    $body->write($frame);
                }
                $body->end($last);
            });

            return \React\Promise\resolve(new ReactResponse(200, ['Content-Type' => 'text/event-stream'], $body));
        }

        public function withTimeout($timeout): static
        {
            return $this;
        }

        public function withRejectErrorResponse($obeySuccessCode): static
        {
            return $this;
        }
    };
}

/**
 * @param list<string> $frames
 * @return list<object>
 */
function makeReactOllama(array $frames, string $model = 'qwen3:latest'): OllamaProvider
{
    return new OllamaProvider(
        model: $model,
        baseUrl: 'http://ollama.test/v1',
        httpClient: new ReactHttpClientAdapter(makeSseBrowser($frames)),
    );
}

/**
 * @param list<string> $frames
 * @return list<object>
 */
function streamOllamaThroughReact(array $frames): array
{
    return collectStreamEvents(makeReactOllama($frames));
}

/**
 * @return list<object>
 */
function collectStreamEvents(\CarmeloSantana\PHPAgents\Contract\ProviderInterface $provider): array
{
    $events = [];
    foreach ($provider->streamEvents([new UserMessage('Say hi')]) as $event) {
        $events[] = $event;
    }

    return $events;
}

/**
 * @return list<string>
 */
function okOllamaFrames(string $text): array
{
    return [
        sseFrame(['choices' => [['index' => 0, 'delta' => ['content' => $text]]]]),
        sseFrame(['choices' => [['index' => 0, 'delta' => [], 'finish_reason' => 'stop']]]),
        "data: [DONE]\n\n",
    ];
}

function sseFrame(array $payload): string
{
    return 'data: ' . json_encode($payload) . "\n\n";
}

test('the React adapter delivers the final chunk, so Ollama\'s [DONE] marks the stream complete', function () {
    $events = streamOllamaThroughReact([
        sseFrame(['choices' => [['index' => 0, 'delta' => ['content' => 'Hi']]]]),
        sseFrame(['choices' => [['index' => 0, 'delta' => [], 'finish_reason' => 'stop']]]),
        sseFrame(['choices' => [], 'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 1, 'total_tokens' => 4]]),
        "data: [DONE]\n\n",
    ]);

    $text = implode('', array_map(
        static fn(object $e): string => $e instanceof TextDelta ? $e->delta : '',
        $events,
    ));
    $finish = array_values(array_filter($events, static fn(object $e): bool => $e instanceof Finish));

    expect($text)->toBe('Hi')
        ->and($finish)->toHaveCount(1)
        ->and($finish[0]->complete)->toBeTrue();
});

test('an in-band error frame on an Ollama stream throws ProviderException', function () {
    streamOllamaThroughReact([
        sseFrame(['choices' => [['index' => 0, 'delta' => ['content' => 'Hi']]]]),
        sseFrame(['error' => ['message' => 'model ran out of memory', 'type' => 'server_error']]),
        "data: [DONE]\n\n",
    ]);
})->throws(ProviderException::class, 'model ran out of memory');

test('an in-band error before any output follows the Anthropic error-event fallback rule', function () {
    $error = ['message' => 'model not loaded', 'type' => 'server_error'];
    $provider = new FallbackProvider(
        makeReactOllama([sseFrame(['error' => $error]), "data: [DONE]\n\n"]),
        [makeReactOllama(okOllamaFrames('From fallback'), 'llama3.2')],
    );

    // Both providers raise ProviderException::streamError(); it carries no
    // status, so the classifier treats them alike.
    $anthropic = ProviderException::streamError('server_error', 'model not loaded');
    $ollama = null;
    try {
        collectStreamEvents($provider);
    } catch (ProviderException $e) {
        $ollama = $e;
    }

    expect($ollama)->not->toBeNull()
        ->and($ollama->getMessage())->toBe($anthropic->getMessage())
        ->and(ProviderErrorClassifier::isRetryable($ollama))->toBe(ProviderErrorClassifier::isRetryable($anthropic));
});

test('an in-band timeout before any output fails over to the fallback provider', function () {
    $provider = new FallbackProvider(
        makeReactOllama([
            sseFrame(['error' => ['message' => 'upstream request timed out', 'type' => 'server_error']]),
            "data: [DONE]\n\n",
        ]),
        [makeReactOllama(okOllamaFrames('From fallback'), 'llama3.2')],
    );

    $text = implode('', array_map(
        static fn(object $e): string => $e instanceof TextDelta ? $e->delta : '',
        collectStreamEvents($provider),
    ));

    expect($text)->toBe('From fallback');
});

test('an in-band error after output is raised, not failed over', function () {
    $fallback = makeReactOllama(okOllamaFrames('From fallback'), 'llama3.2');
    $provider = new FallbackProvider(
        makeReactOllama([
            sseFrame(['choices' => [['index' => 0, 'delta' => ['content' => 'Hi']]]]),
            sseFrame(['error' => ['message' => 'model ran out of memory', 'type' => 'server_error']]),
            "data: [DONE]\n\n",
        ]),
        [$fallback],
    );

    collectStreamEvents($provider);
})->throws(ProviderException::class, 'model ran out of memory');
