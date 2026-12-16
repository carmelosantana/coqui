<?php

declare(strict_types=1);

namespace CoquiBot\Coqui\Agent;

use CarmeloSantana\PHPAgents\Contract\ToolInterface;
use CarmeloSantana\PHPAgents\Enum\AgentFinishReason;
use CarmeloSantana\PHPAgents\Message\UserMessage;
use CarmeloSantana\PHPAgents\Provider\ProviderFactory;
use CoquiBot\Coqui\Config\AutoApprovalPolicy;
use CoquiBot\Coqui\Config\CatastrophicBlacklist;
use CoquiBot\Coqui\Config\InteractiveApprovalPolicy;
use CoquiBot\Coqui\Config\OpenClawConfig;
use CoquiBot\Coqui\Provider\CodexSession;
use CoquiBot\Coqui\Provider\ReactCliRuntime;
use CoquiBot\Coqui\Storage\SessionStorage;
use Symfony\Component\Console\Style\SymfonyStyle;

final class AgentRunner
{
    private ?CodexSession $codex = null;

    /** @param array<string,ToolInterface> $tools */
    public function __construct(
        private readonly OpenClawConfig $config,
        private readonly string $workspace,
        private readonly SessionStorage $storage,
        private readonly array $tools,
        private readonly SymfonyStyle $io,
        private readonly bool $autoApprove,
    ) {}

    public function ask(string $session, string $prompt): string
    {
        $row = $this->storage->session($session);
        $model = $row['model'];
        $turn = $this->storage->createTurn($session, $prompt);
        $blacklist = CatastrophicBlacklist::fromConfig($this->config);
        $gated = array_diff(array_keys($this->tools), ['read_file', 'list_dir', 'file_info', 'search_files']);
        $policy = $this->autoApprove
            ? new AutoApprovalPolicy($blacklist, $this->storage, $session, $turn)
            : new InteractiveApprovalPolicy($this->io, array_fill_keys($gated, ['*']), $blacklist, $this->storage, $session, $turn);

        if (str_starts_with($model, 'codex/')) {
            if ($this->codex === null || $this->codex->threadId !== $row['thread_id']) {
                $this->codex = new CodexSession($this->workspace, substr($model, 6), $this->tools, $row['thread_id']);
            } else {
                $this->codex->requireChatGPT();
            }
            try {
                $answer = $this->codex->ask($prompt, $policy);
            } catch (\Throwable $e) {
                $this->codex = null;
                throw $e;
            }
            $thread = $this->codex->threadId;
        } else {
            $provider = (new ProviderFactory($this->config, cliRuntime: new ReactCliRuntime()))->create($model);
            $agent = new OrchestratorAgent($provider, array_values($this->tools), $policy,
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
