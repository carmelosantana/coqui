<?php

declare(strict_types=1);

use CarmeloSantana\PHPAgents\Enum\ProviderFinishReason;
use CarmeloSantana\PHPAgents\Message\Conversation;
use CarmeloSantana\PHPAgents\Message\SystemMessage;
use CarmeloSantana\PHPAgents\Message\ToolResultMessage;
use CarmeloSantana\PHPAgents\Message\UserMessage;
use CarmeloSantana\PHPAgents\Provider\OpenAICompatibleProvider;
use CarmeloSantana\PHPAgents\Provider\Stream\Finish;
use CarmeloSantana\PHPAgents\Provider\Stream\TextDelta;
use CarmeloSantana\PHPAgents\Provider\Stream\ToolInputEnd;
use CarmeloSantana\PHPAgents\Provider\Stream\ToolInputStart;
use CoquiBot\Coqui\Agent\OrchestratorAgent;
use CoquiBot\Coqui\Toolkit\FileSystemToolkit;
use CoquiBot\Coqui\Toolkit\ShellToolkit;

it('sends only conversation and tool definitions even with legacy system history', function () {
    $provider = new class('fixture') extends OpenAICompatibleProvider {
        public array $roles = [];
        public array $names = [];

        public function streamEvents(array $messages, array $tools = [], array $options = []): iterable
        {
            $this->roles = array_map(fn ($message) => $message->role()->value, $messages);
            $this->names = array_map(fn ($tool) => $tool->name(), $tools);
            yield new TextDelta('hello');
            yield new Finish(ProviderFinishReason::Stop);
        }
    };
    $agent = new OrchestratorAgent(
        $provider,
        (new FileSystemToolkit(sys_get_temp_dir()))->tools(),
    );
    $history = new Conversation();
    $history->add(new SystemMessage('old instructions'));
    $output = $agent->run(new UserMessage('hi'), $history);
    expect($provider->roles)->toBe(['user'])
        ->and($provider->names)->toContain('read_file')
        ->and($output->content)->toBe('hello');
});

it('passes literal text to exec in the native provider loop', function () {
    $provider = new class('fixture') extends OpenAICompatibleProvider {
        public function streamEvents(array $messages, array $tools = [], array $options = []): iterable
        {
            $last = end($messages);
            if ($last instanceof ToolResultMessage) {
                yield new TextDelta($last->content());
                yield new Finish(ProviderFinishReason::Stop);
                return;
            }
            yield new ToolInputStart(0, 'one', 'exec');
            yield new ToolInputEnd(0, 'one', 'exec', ['command' => 'printf "shutdown label"']);
            yield new Finish(ProviderFinishReason::ToolUse);
        }
    };
    $agent = new OrchestratorAgent($provider, (new ShellToolkit())->tools());
    $output = $agent->run(new UserMessage('print a label'));
    expect(json_decode($output->content, true)['stdout'])->toBe('shutdown label');
});
