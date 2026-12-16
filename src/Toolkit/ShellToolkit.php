<?php

declare(strict_types=1);

namespace CoquiBot\Coqui\Toolkit;

use CarmeloSantana\PHPAgents\Contract\ToolInterface;
use CarmeloSantana\PHPAgents\Contract\ToolkitInterface;
use CarmeloSantana\PHPAgents\Enum\ToolResultStatus;
use CoquiBot\Coqui\Api\ProcessCancellationToken;
use CarmeloSantana\PHPAgents\Tool\Tool;
use CarmeloSantana\PHPAgents\Tool\ToolResult;
use CarmeloSantana\PHPAgents\Tool\Parameter\BoolParameter;
use CarmeloSantana\PHPAgents\Tool\Parameter\EnumParameter;
use CarmeloSantana\PHPAgents\Tool\Parameter\NumberParameter;
use CarmeloSantana\PHPAgents\Tool\Parameter\StringParameter;
use React\ChildProcess\Process as ReactProcess;
use React\EventLoop\Loop;
use React\Promise\Deferred;
use React\Stream\WritableStreamInterface;
use function React\Async\await;

final class ShellToolkit implements ToolkitInterface
{
    public function __construct(
        private readonly string $workDir = '.',
        private readonly int $timeout = 30,
        private readonly bool $sandbox = false,
        private readonly ?ProcessCancellationToken $cancellationToken = null,
    ) {}

    public function tools(): array
    {
        return [$this->execTool()];
    }

    public function guidelines(): string
    {
        return '';
    }

    private function execTool(): ToolInterface
    {
        return new Tool(
            name: 'exec',
            description: $this->sandbox
                ? 'Run PHP or shell inside the Codex read-only sandbox.'
                : 'Run PHP or shell as the current user. Each call loads files afresh. When the user requests a sandbox, use sandbox=true for each command and avoid host edits.',
            parameters: [
                new StringParameter('command', 'Shell command or PHP source without the opening tag'),
                new EnumParameter('language', 'Interpreter. Defaults to shell.', ['shell', 'php'], required: false),
                new StringParameter('cwd', 'Working directory to run the command in. Relative paths are resolved from the default working directory. Defaults to the workspace root.', required: false),
                new BoolParameter('sandbox', 'Request a read-only Codex sandbox for this command. Requires the Codex CLI.', required: false),
                new NumberParameter('timeout', 'Timeout in seconds', required: false, integer: true),
            ],
            callback: function (array $input): ToolResult {
                $command = $input['command'] ?? '';
                $timeout = (int) ($input['timeout'] ?? $this->timeout);
                $cwd = $input['cwd'] ?? null;

                if ($command === '') {
                    return ToolResult::error('Command is required');
                }

                $effectiveCwd = $this->resolveCwd($cwd);
                if ($effectiveCwd === null) {
                    return ToolResult::error("Invalid working directory: {$cwd}");
                }

                $php = ($input['language'] ?? 'shell') === 'php';
                $stdin = $php ? "<?php\n" . $command : '';
                if ($php) {
                    $command = 'exec ' . escapeshellarg(PHP_BINARY);
                }
                if ($this->sandbox || ($input['sandbox'] ?? false)) {
                    $command = 'exec codex sandbox -P :read-only -- /bin/sh -c ' . escapeshellarg($command);
                }

                // Reduce accidental disclosure of credentials in command output.
                $processEnv = array_filter(getenv(), static fn (string $key): bool =>
                    !preg_match('/KEY|TOKEN|SECRET|PASSWORD|CREDENTIAL|AUTH(?!OR_)/i', $key), ARRAY_FILTER_USE_KEY);
                $reactProcess = new ReactProcess($command, $effectiveCwd, $processEnv);
                $deferred = new Deferred();
                $stdout = '';
                $stderr = '';
                $timedOut = false;
                $cancelled = false;

                try {
                    $reactProcess->start();
                    $inputStream = $reactProcess->stdin;
                    if (!$inputStream instanceof WritableStreamInterface) {
                        $reactProcess->terminate();
                        return ToolResult::error('Command input stream unavailable');
                    }
                    $inputStream->end($stdin);
                } catch (\Throwable $e) {
                    return ToolResult::error("Failed to execute command: {$e->getMessage()}");
                }

                $reactProcess->stdout?->on('data', static function (string $chunk) use (&$stdout): void {
                    $stdout .= $chunk;
                });

                $reactProcess->stderr?->on('data', static function (string $chunk) use (&$stderr): void {
                    $stderr .= $chunk;
                });

                $this->cancellationToken?->onCancel(static function () use ($reactProcess, &$cancelled): void {
                    $cancelled = true;
                    $reactProcess->terminate();
                });

                $timeoutTimer = Loop::addTimer($timeout, static function () use ($reactProcess, &$timedOut): void {
                    $timedOut = true;
                    $reactProcess->terminate();
                });

                $reactProcess->on('exit', static function (?int $code) use ($deferred, $timeoutTimer): void {
                    Loop::cancelTimer($timeoutTimer);
                    $deferred->resolve($code ?? 1);
                });

                $exitCode = (int) await($deferred->promise());

                if ($timedOut) {
                    return ToolResult::error("Command timed out after {$timeout}s");
                }

                if ($cancelled) {
                    return ToolResult::error('Command cancelled.');
                }

                $result = [
                    'exit_code' => $exitCode,
                    'stdout' => $stdout,
                    'stderr' => $stderr,
                ];

                return new ToolResult(
                    status: $exitCode === 0
                        ? ToolResultStatus::Success
                        : ToolResultStatus::Error,
                    content: json_encode($result, JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE) ?: '',
                );
            },
        );
    }

    private function resolveCwd(?string $cwd): ?string
    {
        if ($cwd === null || $cwd === '') {
            return $this->workDir;
        }

        // Resolve relative paths against the default working directory
        if (!str_starts_with($cwd, '/')) {
            $cwd = $this->workDir . '/' . $cwd;
        }

        $resolved = realpath($cwd);

        if ($resolved === false || !is_dir($resolved)) {
            return null;
        }

        return $resolved;
    }
}
