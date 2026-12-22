<?php

declare(strict_types=1);

namespace CoquiBot\Coqui\Agent;

use CarmeloSantana\PHPAgents\Contract\ToolInterface;
use CarmeloSantana\PHPAgents\Enum\AgentFinishReason;
use CarmeloSantana\PHPAgents\Message\UserMessage;
use CarmeloSantana\PHPAgents\Provider\Cli\CliProcessRequest;
use CarmeloSantana\PHPAgents\Provider\ProviderFactory;
use CoquiBot\Coqui\Config\OpenClawConfig;
use CoquiBot\Coqui\Config\ToolkitVisibilityRegistry;
use CoquiBot\Coqui\Contract\ToolkitVisibility;
use CoquiBot\Coqui\Exception\ChatGPTLoginRequired;
use CoquiBot\Coqui\Provider\CodexSession;
use CoquiBot\Coqui\Provider\ReactCliRuntime;
use CoquiBot\Coqui\Storage\SessionStorage;
use CoquiBot\Coqui\Toolkit\BackgroundToolkit;

final class AgentRunner
{
    private ?CodexSession $codex = null;

    /** @param array<string,ToolInterface> $tools */
    public function __construct(
        private readonly OpenClawConfig $config,
        private readonly string $workspace,
        private readonly SessionStorage $storage,
        private readonly array $tools,
    ) {}

    /** @return array<string,ToolInterface> */
    public function tools(?string $session): array
    {
        $tools = $this->tools;
        if ($this->config->get('tools.background', true) === true
            && ($session === null || $this->storage->session($session)['parent_id'] === null)) {
            $visibility = new ToolkitVisibilityRegistry($this->workspace);
            $worker = new TurnWorker($this->storage, $this->workspace, $this->config);
            foreach ((new BackgroundToolkit($this->storage, $worker, $session))->tools() as $tool) {
                if ($visibility->getToolVisibility($tool->name()) === ToolkitVisibility::Enabled) {
                    $tools[$tool->name()] = $tool;
                }
            }
        }
        return $tools;
    }

    public function ask(string $session, string $prompt): string
    {
        $this->storage->session($session);
        return $this->runTurn($session, $this->storage->createTurn($session, $prompt), $prompt);
    }

    public function runTurn(string $session, string $turn, string $prompt): string
    {
        $this->storage->claim($turn);
        try {
            return $this->respond($session, $turn, $prompt);
        } catch (\Throwable $e) {
            // Provider exceptions can contain private request data.
            $this->storage->fail($turn, $e instanceof ChatGPTLoginRequired ? $e->getMessage() : 'Provider turn failed');
            throw $e;
        }
    }

    private function respond(string $session, string $turn, string $prompt): string
    {
        $row = $this->storage->session($session);
        $model = $row['model'];

        if (str_starts_with($model, 'codex/')) {
            if ($this->codex === null || $this->codex->threadId !== $row['thread_id']) {
                $this->codex = new CodexSession(
                    $this->workspace, substr($model, 6), $this->tools($session), $row['thread_id'],
                    sandbox: $row['parent_id'] !== null || $this->config->get('tools.sandbox') === true,
                );
            } else {
                $this->codex->requireChatGPT();
            }
            try {
                $answer = $this->codex->ask($prompt);
            } catch (\Throwable $e) {
                $this->codex = null;
                throw $e;
            }
            $thread = $this->codex->threadId;
        } else {
            $runtime = new ReactCliRuntime(workspace: $this->workspace);
            [$name, $id] = ProviderFactory::parseModelString($model);
            if (in_array($name, ['codex-cli', 'codexcli'], true)) {
                $login = $runtime->run(new CliProcessRequest('codex', ['login', 'status'], timeout: 10));
                if (!$login->isSuccess() || !str_contains($login->stderr . $login->stdout, 'Logged in using ChatGPT')) {
                    throw new ChatGPTLoginRequired();
                }
                // An empty model lets codex exec select the account default.
                if ($id === 'default') {
                    $model = 'codex-cli/';
                }
            }
            $provider = (new ProviderFactory($this->config, cliRuntime: $runtime))->create($model);
            $agent = new OrchestratorAgent($provider, array_values($this->tools($session)),
                (int) $this->config->get('agents.defaults.maxIterations', 25));
            $output = $agent->run(new UserMessage($prompt), $this->storage->loadConversation($session));
            if (!in_array($output->finishReason, [AgentFinishReason::Stop, AgentFinishReason::Done], true)) {
                throw new \RuntimeException($output->content ?: $output->finishReason->value);
            }
            $answer = $output->content;
            $thread = null;
        }
        $this->storage->completeTurn($session, $turn, $answer, $thread);
        return $answer;
    }
}
