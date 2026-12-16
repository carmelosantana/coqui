<?php

declare(strict_types=1);

namespace CoquiBot\Coqui\Provider;

use CarmeloSantana\PHPAgents\Contract\MessageInterface;
use CarmeloSantana\PHPAgents\Contract\ProviderInterface;
use CarmeloSantana\PHPAgents\Enum\ProviderFinishReason;
use CarmeloSantana\PHPAgents\Enum\Role;
use CarmeloSantana\PHPAgents\Provider\Response;

/** AbstractAgent always prepends a system message, even with empty instructions. */
final readonly class ToolOnlyProvider implements ProviderInterface
{
    public function __construct(private ProviderInterface $provider) {}

    /** @param MessageInterface[] $messages
     *  @return list<MessageInterface>
     */
    private function conversation(array $messages): array
    {
        return array_values(array_filter($messages, static fn (MessageInterface $m) => $m->role() !== Role::System));
    }

    public function stream(array $messages, array $tools = [], array $options = []): iterable
    {
        foreach ($this->provider->stream($this->conversation($messages), $tools, $options) as $chunk) {
            if ($chunk->finishReason === ProviderFinishReason::Error) {
                throw new \RuntimeException($chunk->content ?: 'Provider stream failed');
            }
            yield $chunk;
        }
    }

    public function chat(array $messages, array $tools = [], array $options = []): Response
    {
        return $this->provider->chat($this->conversation($messages), $tools, $options);
    }

    public function structured(array $messages, string $schema, array $options = []): mixed
    {
        return $this->provider->structured($this->conversation($messages), $schema, $options);
    }

    public function models(): array
    {
        return $this->provider->models();
    }

    public function isAvailable(): bool
    {
        return $this->provider->isAvailable();
    }

    public function getModel(): string
    {
        return $this->provider->getModel();
    }

    public function withModel(string $model): static
    {
        return new self($this->provider->withModel($model));
    }
}
