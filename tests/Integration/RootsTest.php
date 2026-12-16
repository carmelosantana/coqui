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

it('runs Codex with tool schemas, logs policy decisions, and resumes the same thread', function () {
    installFakeCodex($this->dir);
    $args = ['--workspace', 'ws', '-p', 'hello', '-f', 'json'];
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
        ->and(array_column($params['dynamicTools'], 'name'))->toContain('read_file', 'delete_file', 'exec')
        ->and($events[4]['params']['input'])->toBe([['type' => 'text', 'text' => 'hello']])
        ->and($events[5]['result']['contentItems'][0]['text'])->toContain('local note')
        ->and($events[6]['result']['success'])->toBeFalse()
        ->and($this->dir . '/ws/note.txt')->toBeFile();
    $db = new PDO('sqlite:' . $this->dir . '/ws/data/chat.db');
    expect($db->query('SELECT action FROM audit_log ORDER BY rowid')->fetchAll(PDO::FETCH_COLUMN))
        ->toBe(['allowed', 'denied']);
    [$exit, , $err] = runCoqui([...$args, '-s', $response['session']], $this->dir);
    expect($exit)->toBe(0, $err)->and(file_get_contents($this->dir . '/events'))->toContain('thread/resume');
});

it('refuses metered Codex accounts before starting a thread', function () {
    installFakeCodex($this->dir);
    [$exit, , $err] = runCoqui(['-p', 'hello'], $this->dir, env: ['ACCOUNT' => 'apiKey']);
    expect($exit)->not->toBe(0)->and($err)->toContain('codex login')
        ->and(file_get_contents($this->dir . '/events'))->not->toContain('thread/start', 'turn/start');
});

it('keeps a fresh session database free of service and CAP tables', function () {
    $store = new CoquiBot\Coqui\Storage\SessionStorage(':memory:');
    $tables = $store->getPdo()->query("SELECT name FROM sqlite_master WHERE type='table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
    expect($tables)->toBe(['audit_log', 'sessions', 'turns']);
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
    expect($exit)->toBe(0)->and($out)->toContain('replace_in_file', 'read_file', 'exec')
        ->not->toContain('insert_before', 'batch_replace', 'edit_session');
    file_put_contents($this->dir . '/openclaw.json', '{"tools":{"extendedEdits":true}}');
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

it('reads a random file through the signed-in Codex CLI and Coqui policy', function () {
    $nonce = bin2hex(random_bytes(10));
    file_put_contents($this->dir . '/note.txt', $nonce);
    [$exit, $out, $err] = runCoqui([
        '-m', 'codex/default', '--workspace', $this->dir,
        '-p', 'Use the read_file tool on note.txt. Respond with exactly its contents.',
    ], $this->dir, env: getenv());
    expect($exit)->toBe(0, $err)->and(trim($out))->toBe($nonce);
    $db = new PDO('sqlite:' . $this->dir . '/data/chat.db');
    expect($db->query("SELECT count(*) FROM audit_log WHERE tool_name='read_file' AND action='allowed'")->fetchColumn())
        ->toBeGreaterThan(0);
})->skip(getenv('COQUI_LIVE_CODEX') !== '1', 'Set COQUI_LIVE_CODEX=1 to use a ChatGPT subscription.');

it('runs from a symlink outside the checkout', function () {
    symlink(dirname(__DIR__, 2) . '/bin/coqui', $this->dir . '/coqui');
    exec(escapeshellarg($this->dir . '/coqui') . ' --version 2>&1', $lines, $exit);
    expect($exit)->toBe(0, implode("\n", $lines))->and($lines[0])->toContain('coqui');
});
