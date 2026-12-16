<?php

declare(strict_types=1);

namespace CoquiBot\Coqui\Agent;

use CarmeloSantana\PHPAgents\Agent\AbstractAgent;
use CarmeloSantana\PHPAgents\Contract\ProviderInterface;
use CarmeloSantana\PHPAgents\Contract\ToolExecutionPolicyInterface;
use CarmeloSantana\PHPAgents\Contract\ToolInterface;
use CoquiBot\Coqui\Provider\ToolOnlyProvider;

final class OrchestratorAgent extends AbstractAgent
{
    /** @param list<ToolInterface> $definitions */
    public function __construct(
        ProviderInterface $provider,
        private readonly array $definitions,
        ToolExecutionPolicyInterface $policy,
        int $maxIterations = self::DEFAULT_MAX_ITERATIONS,
    ) {
        parent::__construct(
            provider: new ToolOnlyProvider($provider),
            maxIter: $maxIterations,
            executionPolicy: $policy,
            maxEmptyResponseRetries: 0,
        );
    }

    public function instructions(): string
    {
        return '';
    }

    public function tools(): array
    {
        return $this->definitions;
    }
}
