<?php

declare(strict_types=1);

namespace CoquiBot\Coqui\Provider;

use CarmeloSantana\PHPAgents\Contract\ToolInterface;
use CarmeloSantana\PHPAgents\Enum\ToolResultStatus;
use CarmeloSantana\PHPAgents\Tool\ToolResult;
use CoquiBot\Coqui\Exception\ChatGPTLoginRequired;

/** One app-server process per interactive session. Codex owns login and thread history. */
final class CodexSession
{
    /** @var resource */
    private $process;
    /** @var resource */
    private $input;
    /** @var resource */
    private $output;
    private int $sequence = 0;
    public readonly string $threadId;

    /** @return array<string,string> */
    public static function subscriptionEnvironment(): array
    {
        // codex exec accepts per-invocation key overrides even with an existing login.
        $env = getenv(null, true);
        unset($env['CODEX_API_KEY'], $env['OPENAI_API_KEY'], $env['COQUI_API_KEY']);
        return $env;
    }

    /** @param array<string, ToolInterface> $tools */
    public function __construct(string $workspace, string $model, private readonly array $tools, ?string $threadId, bool $sandbox)
    {
        $process = proc_open([
            'codex', 'app-server', '--stdio',
            '--disable', 'shell_tool', '--disable', 'apps', '--disable', 'hooks',
            '--disable', 'plugins', '-c', 'web_search="disabled"', '-c', 'project_doc_max_bytes=0',
        ], [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes, $workspace, self::subscriptionEnvironment());
        if (!$process) {
            throw new \RuntimeException('Cannot start codex app-server');
        }
        $this->process = $process;
        [$this->input, $this->output] = $pipes;
        try {
            $this->request('initialize', [
                'clientInfo' => ['name' => 'coqui', 'version' => '1'],
                'capabilities' => ['experimentalApi' => true],
            ]);
            $this->send(['method' => 'initialized']);
            $this->requireChatGPT();
            $params = [
                'cwd' => $workspace, 'sandbox' => $sandbox ? 'read-only' : 'danger-full-access', 'approvalPolicy' => 'never',
                'modelProvider' => 'openai',
            ];
            if ($model !== 'default') {
                $params['model'] = $model;
            }
            if ($threadId === null) {
                $params['environments'] = [];
                $params['dynamicTools'] = [];
                foreach ($tools as $tool) {
                    $schema = $tool->toFunctionSchema()['function'];
                    $params['dynamicTools'][] = [
                        'type' => 'function', 'name' => $schema['name'],
                        'description' => $schema['description'], 'inputSchema' => $schema['parameters'],
                    ];
                }
                $result = $this->request('thread/start', $params);
            } else {
                $result = $this->request('thread/resume', $params + ['threadId' => $threadId, 'excludeTurns' => true]);
            }
            $this->threadId = $result['thread']['id'] ?? throw new \RuntimeException('Missing Codex thread ID');
        } catch (\Throwable $e) {
            $this->close();
            throw $e;
        }
    }

    public function requireChatGPT(): void
    {
        $account = $this->request('account/read', ['refreshToken' => false]);
        if (($account['account']['type'] ?? null) !== 'chatgpt') {
            throw new ChatGPTLoginRequired();
        }
    }

    public function ask(string $prompt): string
    {
        $start = $this->request('turn/start', [
            'threadId' => $this->threadId, 'environments' => [],
            'input' => [['type' => 'text', 'text' => $prompt]],
        ]);
        $id = $start['turn']['id'] ?? throw new \RuntimeException('Missing Codex turn ID');
        $answer = '';
        while (true) {
            $event = $this->receive();
            $params = $event['params'] ?? [];
            $method = $event['method'] ?? '';
            $current = ($params['threadId'] ?? null) === $this->threadId
                && ($params['turnId'] ?? $params['turn']['id'] ?? null) === $id;
            if (isset($event['id'])) {
                if (!$current || $method !== 'item/tool/call') {
                    $this->reject($event['id']);
                    continue;
                }
                $name = $params['tool'] ?? '';
                $args = $params['arguments'] ?? [];
                $result = ToolResult::error('Unavailable tool');
                if (isset($this->tools[$name]) && is_array($args)) {
                    $result = $this->tools[$name]->execute($args);
                }
                $this->send(['id' => $event['id'], 'result' => [
                    'success' => $result->status === ToolResultStatus::Success,
                    'contentItems' => [['type' => 'inputText', 'text' => $result->content]],
                ]]);
            } elseif ($current && $method === 'item/completed' && $params['item']['type'] === 'agentMessage') {
                $answer = $params['item']['text'];
            } elseif ($current && $method === 'turn/completed') {
                if ($params['turn']['status'] !== 'completed' || $answer === '') {
                    throw new \RuntimeException($params['turn']['error']['message'] ?? 'Codex turn ended without an answer');
                }
                return $answer;
            }
        }
    }

    /** @param array<string,mixed> $params
     *  @return array<string,mixed>
     */
    private function request(string $method, array $params): array
    {
        $id = ++$this->sequence;
        $this->send(compact('method', 'params', 'id'));
        while (true) {
            $event = $this->receive();
            if (isset($event['method'], $event['id'])) {
                $this->reject($event['id']);
            } elseif (($event['id'] ?? null) === $id) {
                return $event['result'] ?? throw new \RuntimeException($event['error']['message'] ?? "$method failed");
            }
        }
    }

    private function reject(int|string $id): void
    {
        $this->send(['id' => $id, 'error' => ['code' => -32601, 'message' => 'Unsupported request']]);
    }

    /** @param array<string,mixed> $frame */
    private function send(array $frame): void
    {
        $line = json_encode($frame, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
        while ($line !== '') {
            $sent = fwrite($this->input, $line);
            if (!$sent) {
                throw new \RuntimeException('Cannot write to Codex');
            }
            $line = substr($line, $sent);
        }
    }

    /** @return array<string,mixed> */
    private function receive(): array
    {
        $read = [$this->output];
        $write = $except = null;
        if (!stream_select($read, $write, $except, 180) || ($line = fgets($this->output)) === false) {
            throw new \RuntimeException('Codex stopped responding. Check codex --version and codex login status.');
        }
        return json_decode($line, true, flags: JSON_THROW_ON_ERROR);
    }

    private function close(): void
    {
        fclose($this->input);
        fclose($this->output);
        proc_terminate($this->process);
        proc_close($this->process);
    }

    public function __destruct()
    {
        $this->close();
    }
}
