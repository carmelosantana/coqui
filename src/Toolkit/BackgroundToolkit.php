<?php

declare(strict_types=1);

namespace CoquiBot\Coqui\Toolkit;

use CarmeloSantana\PHPAgents\Contract\ToolkitInterface;
use CarmeloSantana\PHPAgents\Tool\Parameter\StringParameter;
use CarmeloSantana\PHPAgents\Tool\Tool;
use CarmeloSantana\PHPAgents\Tool\ToolResult;
use CoquiBot\Coqui\Agent\TurnWorker;
use CoquiBot\Coqui\Storage\SessionStorage;

final readonly class BackgroundToolkit implements ToolkitInterface
{
    public function __construct(
        private SessionStorage $storage,
        private TurnWorker $worker,
        private ?string $parent,
    ) {}

    public function tools(): array
    {
        return [
            new Tool(
                'spawn_agent',
                'Start a separate read-only agent with a self-contained prompt. Returns immediately. Uses the same model and workspace without chat history.',
                [new StringParameter('prompt', 'Task for the child agent', maxLength: 32000)],
                function (array $input): ToolResult {
                    if ($this->parent === null) {
                        return ToolResult::error('Start a conversation before delegating');
                    }
                    $parent = $this->storage->session($this->parent);
                    if ($parent['parent_id'] !== null || trim($input['prompt']) === '') {
                        return ToolResult::error('Only a main session can delegate a nonempty task');
                    }
                    $child = $this->storage->createSession($parent['model'], $this->parent);
                    $id = $this->worker->submit($child, $input['prompt']);
                    return ToolResult::json(['session_id' => $child, 'id' => $id]);
                },
            ),
            new Tool(
                'agent_status',
                'Check child agent progress and results for this conversation. Does not wait.',
                [new StringParameter('id', 'Optional turn ID returned by spawn_agent', false)],
                function (array $input): ToolResult {
                    $jobs = $this->parent === null ? [] : $this->storage->children($this->parent);
                    if (isset($input['id'])) {
                        $jobs = array_values(array_filter($jobs, fn ($job) => $job['id'] === $input['id']));
                    }
                    return ToolResult::json(['jobs' => $jobs]);
                },
            ),
        ];
    }

    public function guidelines(): string
    {
        return '';
    }
}
