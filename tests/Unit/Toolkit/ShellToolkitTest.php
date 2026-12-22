<?php

declare(strict_types=1);

use CarmeloSantana\PHPAgents\Contract\ToolInterface;
use CarmeloSantana\PHPAgents\Enum\ToolResultStatus;
use CoquiBot\Coqui\Api\ProcessCancellationToken;
use CoquiBot\Coqui\Toolkit\ShellToolkit;
use React\EventLoop\Loop;

function shellExecTool(ShellToolkit $toolkit): ToolInterface
{
    foreach ($toolkit->tools() as $tool) {
        if ($tool->toFunctionSchema()['function']['name'] === 'exec') {
            return $tool;
        }
    }

    throw new RuntimeException("exec tool not found");
}

beforeEach(function () {
    $this->workDir = sys_get_temp_dir() . '/coqui-shell-' . bin2hex(random_bytes(8));
    mkdir($this->workDir, 0755, true);
});

afterEach(function () {
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($this->workDir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($files as $file) {
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($this->workDir);
});

// ---------------------------------------------------------------
// cwd parameter resolution
// ---------------------------------------------------------------

test('exec uses default workDir when no cwd given', function () {
    $toolkit = new ShellToolkit(workDir: $this->workDir);
    $tool = shellExecTool($toolkit);

    $result = $tool->execute(['command' => 'pwd']);

    expect($result->status)->toBe(ToolResultStatus::Success);
    $output = json_decode($result->content, true);
    expect(trim($output['stdout']))->toBe(realpath($this->workDir));
})->skip(PHP_OS_FAMILY === 'Windows', 'pwd output format differs on Windows (MSYS vs realpath)');

test('exec resolves relative cwd from workDir', function () {
    mkdir($this->workDir . '/sub');
    $toolkit = new ShellToolkit(workDir: $this->workDir);
    $tool = shellExecTool($toolkit);

    $result = $tool->execute(['command' => 'pwd', 'cwd' => 'sub']);

    expect($result->status)->toBe(ToolResultStatus::Success);
    $output = json_decode($result->content, true);
    expect(trim($output['stdout']))->toBe(realpath($this->workDir . '/sub'));
})->skip(PHP_OS_FAMILY === 'Windows', 'pwd output format differs on Windows (MSYS vs realpath)');

test('exec returns error for non-existent cwd', function () {
    $toolkit = new ShellToolkit(workDir: $this->workDir);
    $tool = shellExecTool($toolkit);

    $result = $tool->execute(['command' => 'pwd', 'cwd' => '/does/not/exist/coqui-test']);

    expect($result->status)->toBe(ToolResultStatus::Error);
});

test('exec returns error when cwd is a file not a directory', function () {
    file_put_contents($this->workDir . '/notadir.txt', 'content');
    $toolkit = new ShellToolkit(workDir: $this->workDir);
    $tool = shellExecTool($toolkit);

    $result = $tool->execute(['command' => 'pwd', 'cwd' => $this->workDir . '/notadir.txt']);

    expect($result->status)->toBe(ToolResultStatus::Error);
});

// ---------------------------------------------------------------
// Host execution
// ---------------------------------------------------------------

test('exec returns shell output', function () {
    $toolkit = new ShellToolkit(workDir: $this->workDir);
    $tool = shellExecTool($toolkit);

    $result = $tool->execute(['command' => 'echo hello']);

    expect($result->status)->toBe(ToolResultStatus::Success);
    $output = json_decode($result->content, true);
    expect(trim($output['stdout']))->toBe('hello');
})->skip(PHP_OS_FAMILY === 'Windows', 'ShellToolkit exec is designed for Unix environments');

test('exec terminates running command when cancellation token is triggered', function () {
    $token = new ProcessCancellationToken();
    $toolkit = new ShellToolkit(workDir: $this->workDir, cancellationToken: $token, timeout: 10);
    $tool = shellExecTool($toolkit);

    Loop::addTimer(0.05, static function () use ($token): void {
        $token->cancel();
    });

    $result = $tool->execute(['command' => 'sleep 5']);

    expect($result->status)->toBe(ToolResultStatus::Error)
        ->and($result->content)->toContain('Command cancelled.');
})->skip(PHP_OS_FAMILY === 'Windows', 'sleep command is intended for Unix environments');

// ---------------------------------------------------------------
// Environment scrubbing (scrubEnvironment)
// ---------------------------------------------------------------

test('env scrubbing removes API keys from subprocess', function () {
    // Set a fake API key in the environment
    $originalKey = getenv('COQUI_TEST_API_KEY');
    putenv('COQUI_TEST_API_KEY=sk-test-secret-12345');

    $toolkit = new ShellToolkit(
        workDir: $this->workDir,
    );
    $tool = shellExecTool($toolkit);

    $result = $tool->execute(['command' => 'env']);

    expect($result->status)->toBe(ToolResultStatus::Success);
    $output = json_decode($result->content, true);
    expect($output['stdout'])->not->toContain('sk-test-secret-12345');

    // Restore
    if ($originalKey === false) {
        putenv('COQUI_TEST_API_KEY');
    } else {
        putenv("COQUI_TEST_API_KEY={$originalKey}");
    }
})->skip(PHP_OS_FAMILY === 'Windows', 'ShellToolkit exec is designed for Unix environments');

test('env scrubbing preserves PATH', function () {
    $toolkit = new ShellToolkit(
        workDir: $this->workDir,
    );
    $tool = shellExecTool($toolkit);

    $result = $tool->execute(['command' => 'echo $PATH']);

    expect($result->status)->toBe(ToolResultStatus::Success);
    $output = json_decode($result->content, true);
    expect(trim($output['stdout']))->not->toBeEmpty();
})->skip(PHP_OS_FAMILY === 'Windows', 'ShellToolkit exec is designed for Unix environments');

test('env scrubbing preserves HOME', function () {
    $toolkit = new ShellToolkit(
        workDir: $this->workDir,
    );
    $tool = shellExecTool($toolkit);

    $result = $tool->execute(['command' => 'echo $HOME']);

    expect($result->status)->toBe(ToolResultStatus::Success);
    $output = json_decode($result->content, true);
    expect(trim($output['stdout']))->not->toBeEmpty();
})->skip(PHP_OS_FAMILY === 'Windows', 'ShellToolkit exec is designed for Unix environments');

test('env scrubbing preserves GIT_ variables', function () {
    $original = getenv('GIT_AUTHOR_NAME');
    putenv('GIT_AUTHOR_NAME=TestUser');

    $toolkit = new ShellToolkit(
        workDir: $this->workDir,
    );
    $tool = shellExecTool($toolkit);

    $result = $tool->execute(['command' => 'env | grep GIT_AUTHOR_NAME']);

    expect($result->status)->toBe(ToolResultStatus::Success);
    $output = json_decode($result->content, true);
    expect($output['stdout'])->toContain('GIT_AUTHOR_NAME=TestUser');

    if ($original === false) {
        putenv('GIT_AUTHOR_NAME');
    } else {
        putenv("GIT_AUTHOR_NAME={$original}");
    }
})->skip(PHP_OS_FAMILY === 'Windows', 'ShellToolkit exec is designed for Unix environments');
