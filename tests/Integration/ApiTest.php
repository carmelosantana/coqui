<?php

declare(strict_types=1);

it('provides an explicit API entrypoint without launching a provider', function () {
    exec(escapeshellarg(dirname(__DIR__, 2) . '/bin/coqui') . ' api --help 2>&1', $lines, $exit);
    expect($exit)->toBe(0)->and(implode("\n", $lines))->toContain('--port', 'COQUI_API_KEY');
});

it('accepts a turn once, serves other requests while it runs and replays the saved answer', function () {
    $root = dirname(__DIR__, 2);
    $dir = sys_get_temp_dir() . '/coqui-http-' . bin2hex(random_bytes(6));
    mkdir($dir, 0700);
    copy(__DIR__ . '/../Fixtures/codex', $dir . '/codex');
    chmod($dir . '/codex', 0700);
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $port = explode(':', $address)[1];
    $server = proc_open([$root . '/bin/coqui', 'api', '--port', $port, '--workspace', $dir],
        [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', "$dir/server.log", 'w']],
        $pipes, $dir, ['PATH' => $dir . ':' . getenv('PATH'), 'HOME' => $dir, 'COQUI_API_KEY' => 'fixture']);
    try {
        $request = static function (string $route, ?array $body = null, string $key = 'fixture') use ($address): array {
            $context = stream_context_create(['http' => [
                'method' => $body === null ? 'GET' : 'POST', 'timeout' => 3, 'ignore_errors' => true,
                'header' => "Authorization: Bearer $key\r\nContent-Type: application/json\r\n",
                'content' => $body === null ? '' : json_encode((object) $body),
            ]]);
            $out = file_get_contents("http://$address/api/v1/$route", false, $context);
            return [(int) explode(' ', http_get_last_response_headers()[0])[1], json_decode($out, true)];
        };
        $deadline = microtime(true) + 5;
        while (!str_contains(file_get_contents("$dir/server.log"), 'started') && microtime(true) < $deadline) {
            usleep(20000);
        }
        expect(file_get_contents("$dir/server.log"))->toContain('started');
        expect($request('sessions', null, 'wrong')[0])->toBe(401);
        [$status, $session] = $request('sessions', []);
        expect($status)->toBe(201)->and($session['model'])->toBe('codex/default');
        $path = 'sessions/' . $session['id'];
        $body = ['prompt' => 'slow child', 'request_id' => 'first'];
        [$status, $turn] = $request("$path/messages", $body);
        expect($status)->toBe(202);
        expect($request("$path/messages", $body)[1]['id'])->toBe($turn['id']);
        expect($request("$path/messages", ['prompt' => 'collision', 'request_id' => 'first'])[0])->toBe(409);
        expect($request("$path/messages", ['prompt' => 'busy'])[0])->toBe(409);
        expect($request('sessions')[1]['sessions'][0]['id'])->toBe($session['id']);
        touch("$dir/release");
        $deadline = microtime(true) + 6;
        do {
            usleep(50000);
            [, $result] = $request("$path/turns/" . $turn['id']);
        } while (in_array($result['status'], ['queued', 'running']) && microtime(true) < $deadline);
        expect($result['status'])->toBe('completed')->and($result['answer'])->toBe('child result');
        expect($request("$path/messages", $body)[1]['id'])->toBe($turn['id']);
        expect($request($path)[1]['turns'])->toBe([$result]);
        expect($request("$path/messages")[1]['messages'])->toBe([
            ['role' => 'user', 'content' => 'slow child'], ['role' => 'assistant', 'content' => 'child result'],
        ]);
        touch("$dir/signed-out");
        [, $failed] = $request("$path/messages", ['prompt' => 'paid fallback forbidden', 'request_id' => 'second']);
        $deadline = microtime(true) + 6;
        do {
            usleep(50000);
            [, $failure] = $request("$path/turns/" . $failed['id']);
        } while (in_array($failure['status'], ['queued', 'running']) && microtime(true) < $deadline);
        expect($failure['status'])->toBe('failed')
            ->and(substr_count(file_get_contents("$dir/events"), '"turn/start"'))->toBe(1)
            ->and($failure['error'] ?? '')->toContain('codex login');
    } finally {
        touch("$dir/release");
        proc_terminate($server);
        proc_close($server);
        cleanupTestTree($dir);
    }
});
