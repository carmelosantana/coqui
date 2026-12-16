<?php

declare(strict_types=1);

use CarmeloSantana\PHPAgents\Message\Conversation;
use CarmeloSantana\PHPAgents\Message\SystemMessage;
use CarmeloSantana\PHPAgents\Message\UserMessage;
use CarmeloSantana\PHPAgents\Provider\OpenAICompatibleProvider;
use CarmeloSantana\PHPAgents\Provider\Response;
use CoquiBot\Coqui\Agent\OrchestratorAgent;
use CoquiBot\Coqui\Config\AutoApprovalPolicy;
use CoquiBot\Coqui\Config\CatastrophicBlacklist;
use CoquiBot\Coqui\Toolkit\FileSystemToolkit;

it('sends only conversation and tool definitions even with legacy system history', function () {
    $provider = new class('fixture') extends OpenAICompatibleProvider {
        public array $roles = [];
        public array $names = [];

        public function stream(array $messages, array $tools = [], array $options = []): iterable
        {
            $this->roles = array_map(fn ($message) => $message->role()->value, $messages);
            $this->names = array_map(fn ($tool) => $tool->name(), $tools);
            yield new Response('hello', \CarmeloSantana\PHPAgents\Enum\ProviderFinishReason::Stop);
        }
    };
    $agent = new OrchestratorAgent(
        $provider,
        (new FileSystemToolkit(sys_get_temp_dir()))->tools(),
        new AutoApprovalPolicy(new CatastrophicBlacklist()),
    );
    $history = new Conversation();
    $history->add(new SystemMessage('old instructions'));
    $output = $agent->run(new UserMessage('hi'), $history);
    expect($provider->roles)->toBe(['user'])
        ->and($provider->names)->toContain('read_file')
        ->and($output->content)->toBe('hello');
});
