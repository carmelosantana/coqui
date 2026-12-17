<?php

declare(strict_types=1);

function runCoqui(array $args, string $dir, string $stdin = '', array $env = []): array
{
    $process = proc_open([dirname(__DIR__, 2) . '/bin/coqui', ...$args], [
        ['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w'],
    ], $pipes, $dir, ['HOME' => $dir, 'PATH' => $dir . ':' . getenv('PATH'), ...$env]);
    fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    return [proc_close($process), $out, $err];
}

beforeEach(function () {
    $this->dir = sys_get_temp_dir() . '/coqui-roots-' . bin2hex(random_bytes(6));
    mkdir($this->dir, 0700);
});

afterEach(function () {
    cleanupTestTree($this->dir);
});

it('starts a subscription REPL without configuration, a provider process or workspace writes', function () {
    file_put_contents($this->dir . '/codex', "#!/bin/sh\ntouch launched\n");
    chmod($this->dir . '/codex', 0700);
    [$exit, $out, $err] = runCoqui(['run', '--model=codex/default', '--no-ansi'], $this->dir, "/help\n/quit\n");
    expect($exit)->toBe(0, $err)
        ->and($out)->toContain('codex/default', 'You:', '/tools')
        ->and(scandir($this->dir))->toBe(['.', '..', 'codex']);
});

function installFakeCodex(string $dir): void
{
    copy(__DIR__ . '/../Fixtures/codex', $dir . '/codex');
    chmod($dir . '/codex', 0700);
    mkdir($dir . '/ws');
    file_put_contents($dir . '/ws/note.txt', 'local note');
}

it('honors an explicit sandbox on Codex start and resume', function () {
    installFakeCodex($this->dir);
    $args = ['--sandbox', '--workspace', 'ws', '-p', 'hello', '-f', 'json'];
    [$exit, $out, $err] = runCoqui($args, $this->dir);
    expect($exit)->toBe(0, $err)->and($out)->toBeJson();
    $response = json_decode($out, true);
    expect($response['content'])->toBe('answer');
    $events = array_map(fn ($s) => json_decode($s, true), file($this->dir . '/events'));
    expect(array_column($events, 'method'))->toBe(['initialize', 'initialized', 'account/read', 'thread/start', 'turn/start']);
    $params = $events[3]['params'];
    expect($params)->not->toHaveKeys(['baseInstructions', 'developerInstructions', 'systemPrompt'])
        ->and($params['sandbox'])->toBe('read-only')
        ->and($params['environments'])->toBe([])
        ->and(array_column($params['dynamicTools'], 'name'))->toContain('read_file')
        ->not->toContain('delete_file')
        ->and($events[4]['params']['input'])->toBe([['type' => 'text', 'text' => 'hello']])
        ->and($events[5]['result']['contentItems'][0]['text'])->toContain('local note')
        ->and($events[6]['result']['success'])->toBeFalse()
        ->and($this->dir . '/ws/note.txt')->toBeFile();
    [$exit, , $err] = runCoqui([...$args, '-s', $response['session']], $this->dir);
    expect($exit)->toBe(0, $err)->and(file_get_contents($this->dir . '/events'))->toContain('thread/resume');
    $events = array_map(fn ($s) => json_decode($s, true), file($this->dir . '/events'));
    expect($events[10]['params']['sandbox'])->toBe('read-only');
});

it('refuses metered Codex accounts before starting a thread', function () {
    installFakeCodex($this->dir);
    [$exit, , $err] = runCoqui(['-p', 'hello'], $this->dir, env: ['ACCOUNT' => 'apiKey']);
    expect($exit)->not->toBe(0)->and($err)->toContain('codex login')
        ->and(file_get_contents($this->dir . '/events'))->not->toContain('thread/start', 'turn/start');
});

it('keeps a fresh session database free of audit and CAP tables', function () {
    $store = new CoquiBot\Coqui\Storage\SessionStorage(':memory:');
    $tables = $store->getPdo()->query("SELECT name FROM sqlite_master WHERE type='table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
    expect($tables)->toBe(['sessions', 'turns']);
});

it('keeps production PHP within half the 79d87b3 baseline', function () {
    $lines = 0;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src')) as $file) {
        if ($file->getExtension() === 'php') {
            $lines += count(file($file->getPathname()));
        }
    }
    expect($lines)->toBeLessThanOrEqual(44152);
});

it('advertises a small default set and lets a workspace opt into the extra file edits', function () {
    [$exit, $out] = runCoqui([], $this->dir, "/tools\n/quit\n");
    expect($exit)->toBe(0)->and($out)->toContain('read_file')
        ->not->toContain('insert_before', 'batch_replace', 'edit_session');
    file_put_contents($this->dir . '/openclaw.json', '{"tools":{"extendedEdits":true,"write":true}}');
    [, $out] = runCoqui([], $this->dir, "/tools\n/quit\n");
    expect($out)->toContain('insert_before', 'batch_replace', 'edit_session');
});

it('rechecks subscription access when the active login changes between prompts', function () {
    installFakeCodex($this->dir);
    [$exit, $out] = runCoqui([], $this->dir, "one\ntwo\n/quit\n", ['SWITCH_ACCOUNT' => '1']);
    expect($exit)->toBe(0)->and($out)->toContain('answer', 'codex login');
    $events = file_get_contents($this->dir . '/events');
    expect(substr_count($events, '"turn/start"'))->toBe(1);
});

it('does not spawn git just to print the first prompt', function () {
    file_put_contents($this->dir . '/git', "#!/bin/sh\ntouch '$this->dir/probed'\n");
    chmod($this->dir . '/git', 0700);
    [$exit, $out] = runCoqui([], $this->dir, "/quit\n");
    expect($exit)->toBe(0)->and($out)->toContain('codex/default')
        ->and($this->dir . '/probed')->not->toBeFile();
});

it('reads a random file through the signed-in Codex CLI using the workspace tool', function () {
    $nonce = bin2hex(random_bytes(10));
    file_put_contents($this->dir . '/note.txt', $nonce);
    [$exit, $out, $err] = runCoqui([
        '-m', 'codex/default', '--workspace', $this->dir,
        '-p', 'Use the read_file tool on note.txt. Respond with exactly its contents.',
    ], $this->dir, env: getenv());
    expect($exit)->toBe(0, $err)->and(trim($out))->toBe($nonce);
})->skip(getenv('COQUI_LIVE_CODEX') !== '1', 'Set COQUI_LIVE_CODEX=1 to use a ChatGPT subscription.');

it('runs from a symlink outside the checkout', function () {
    symlink(dirname(__DIR__, 2) . '/bin/coqui', $this->dir . '/coqui');
    exec(escapeshellarg($this->dir . '/coqui') . ' --version 2>&1', $lines, $exit);
    expect($exit)->toBe(0, implode("\n", $lines))->and($lines[0])->toContain('coqui');
});

function waitForCoqui(callable $ready): void
{
    $deadline = microtime(true) + 6;
    while (!$ready()) {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('Timed out awaiting worker');
        }
        usleep(25000);
    }
}

it('lets an agent delegate a child and keep talking before that child finishes', function () {
    installFakeCodex($this->dir);
    $args = ['--workspace', 'ws', '-f', 'json'];
    [$exit, $out, $err] = runCoqui([...$args, '-p', 'delegate'], $this->dir);
    expect($exit)->toBe(0, $err);
    $id = json_decode($out, true)['session'];
    $db = new CoquiBot\Coqui\Storage\SessionStorage($this->dir . '/ws/data/chat.db');
    try {
        expect($db->children($id))->toHaveCount(1);
        waitForCoqui(fn () => file_exists($this->dir . '/ws/started'));
        [$exit, $out, $err] = runCoqui([...$args, '-s', $id, '-p', 'follow-up'], $this->dir);
        expect($exit)->toBe(0, $err)->and(json_decode($out, true)['content'])->toBe('answer')
            ->and($db->children($id)[0]['status'])->toBe('running')
            ->and($db->turns($id))->toHaveCount(2);
    } finally {
        touch($this->dir . '/ws/release');
    }
    waitForCoqui(fn () => $db->children($id)[0]['status'] === 'completed');
    [$exit, , $err] = runCoqui([...$args, '-s', $db->children($id)[0]['session_id'], '-p', 'resume'], $this->dir);
    expect($exit)->not->toBe(0)->and($err)->toContain('child session');
    [, $out] = runCoqui(['--workspace', 'ws', '-s', $id], $this->dir, "/jobs\n/quit\n");
    expect($out)->toContain('child result');
    $events = array_map(fn ($s) => json_decode($s, true), file($this->dir . '/events'));
    $starts = array_values(array_filter($events, fn ($e) => ($e['method'] ?? '') === 'thread/start'));
    expect(array_column($starts[0]['params']['dynamicTools'], 'name'))->toContain('spawn_agent', 'agent_status')
        ->and(array_column($starts[1]['params']['dynamicTools'], 'name'))->not->toContain('spawn_agent');
});

it('lists tools without creating placeholder sessions and respects disabled delegation', function () {
    file_put_contents($this->dir . '/openclaw.json', '{"tools":{"background":false}}');
    [$exit, $out] = runCoqui(['--workspace', 'ws'], $this->dir, "/tools\n/quit\n");
    $db = new CoquiBot\Coqui\Storage\SessionStorage($this->dir . '/ws/data/chat.db');
    expect($exit)->toBe(0)->and($out)->toContain('read_file')->not->toContain('spawn_agent', 'agent_status')
        ->and($db->sessions())->toBe([]);
});

it('starts Codex in host mode and executes an enabled tool without approval', function () {
    installFakeCodex($this->dir);
    [$exit, , $err] = runCoqui(['--workspace', 'ws', '-p', 'hello'], $this->dir);
    expect($exit)->toBe(0, $err);
    $events = array_map(fn ($s) => json_decode($s, true), file($this->dir . '/events'));
    $params = $events[3]['params'];
    expect($params['sandbox'])->toBe('danger-full-access')
        ->and($params['approvalPolicy'])->toBe('never')
        ->and(array_column($params['dynamicTools'], 'name'))->toContain('exec', 'write_file')
        ->and($events[6]['result']['success'])->toBeTrue()
        ->and($this->dir . '/ws/note.txt')->not->toBeFile();
});

it('exposes one exec tool and passes shell and PHP input without command pattern checks', function () {
    installFakeCodex($this->dir);
    file_put_contents($this->dir . '/openclaw.json', '{"agents":{"defaults":{"blacklist":["/legacy/"]}}}');
    [$exit, , $err] = runCoqui(['--workspace', 'ws', '-p', 'print labels'], $this->dir);
    expect($exit)->toBe(0, $err);
    $events = array_map(fn ($line) => json_decode($line, true), file($this->dir . '/events'));
    $names = array_column($events[3]['params']['dynamicTools'], 'name');
    expect(array_count_values($names)['exec'])->toBe(1)->and($names)->not->toContain('php_execute');
    foreach ([5 => 'shutdown label', 6 => 'legacy label'] as $index => $expected) {
        $result = $events[$index]['result'];
        expect($result['success'])->toBeTrue($result['contentItems'][0]['text'])
            ->and(json_decode($result['contentItems'][0]['text'], true)['stdout'])->toBe($expected);
    }
});

it('round trips a nonce through the signed-in php-agents Codex CLI provider', function () {
    $nonce = bin2hex(random_bytes(8));
    [$exit, $out, $err] = runCoqui([
        '-m', 'codex-cli/default', '--workspace', $this->dir,
        '-p', "Reply with exactly this text and nothing else: $nonce",
    ], $this->dir, env: getenv());
    expect($exit)->toBe(0, $err)->and(trim($out))->toBe($nonce);
})->skip(getenv('COQUI_LIVE_CODEX') !== '1', 'Set COQUI_LIVE_CODEX=1 to use a ChatGPT subscription.');

it('refuses an API key login before starting php-agents codex exec', function () {
    file_put_contents($this->dir . '/codex', <<<'SH'
#!/bin/sh
echo "$1" >> "$HOME/calls"
if [ "$1" = login ]; then echo "Logged in using an API key" >&2; exit 0; fi
exit 1
SH);
    chmod($this->dir . '/codex', 0700);
    [$exit, , $err] = runCoqui(['-m', 'codex-cli/default', '-p', 'hello'], $this->dir);
    expect($exit)->not->toBe(0)->and($err)->toContain('codex login')
        ->and(trim(file_get_contents($this->dir . '/calls')))->toBe('login');
});

it('reads a nonce on Ollama and recalls it after resuming the session', function () {
    $nonce = bin2hex(random_bytes(8));
    file_put_contents($this->dir . '/note.txt', $nonce);
    $model = 'ollama/' . (getenv('COQUI_OLLAMA_MODEL') ?: 'qwen3.5:9b');
    $args = ['--workspace', $this->dir, '-m', $model, '-f', 'json'];
    [$exit, $out, $err] = runCoqui([...$args, '-p',
        'Use read_file to read note.txt. Reply with the exact file contents only.',
    ], $this->dir, env: getenv());
    expect($exit)->toBe(0, $err);
    $response = json_decode($out, true, flags: JSON_THROW_ON_ERROR);
    expect(trim($response['content']))->toBe($nonce);
    unlink($this->dir . '/note.txt');
    [$exit, $out, $err] = runCoqui([...$args, '-s', $response['session'], '-p',
        'Repeat your previous answer exactly from conversation history. Use no tools.',
    ], $this->dir, env: getenv());
    expect($exit)->toBe(0, $err)
        ->and(trim(json_decode($out, true, flags: JSON_THROW_ON_ERROR)['content']))->toBe($nonce);
})->skip(getenv('COQUI_LIVE_OLLAMA') !== '1', 'Set COQUI_LIVE_OLLAMA=1 to test the configured Ollama server.');

it('keeps API key overrides out of both Codex subscription processes', function () {
    installFakeCodex($this->dir);
    $env = ['CODEX_API_KEY' => 'fake', 'OPENAI_API_KEY' => 'fake'];
    foreach (['codex/default', 'codex-cli/default'] as $model) {
        [$exit, $out, $err] = runCoqui(['--workspace', 'ws', '-m', $model, '-p', 'hello'], $this->dir, env: $env);
        expect($exit)->toBe(0, $err)->and(trim($out))->toBe('answer');
    }
    expect(file_exists($this->dir . '/api-override'))->toBeFalse();
});
