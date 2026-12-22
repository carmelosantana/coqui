<?php

declare(strict_types=1);

use CoquiBot\Coqui\Config\BootManager;
use CoquiBot\Coqui\Config\OpenClawConfig;

beforeEach(function () {
    $this->dir = sys_get_temp_dir() . '/coqui-host-' . bin2hex(random_bytes(6));
    mkdir($this->dir . '/ws', 0700, true);
    $this->boot = new BootManager(OpenClawConfig::fromArray([]), $this->dir, 'ws');
});

afterEach(function () {
    cleanupTestTree($this->dir);
});

it('uses the workspace as a starting directory for host files and keeps children read only', function () {
    $tools = $this->boot->tools();
    $file = $this->dir . '/outside.txt';
    expect($tools)->toHaveKeys(['write_file', 'replace_in_file', 'delete_file']);
    $tools['write_file']->execute(['path' => $file, 'content' => 'host file']);
    expect($file)->toBeFile()
        ->and($tools['read_file']->execute(['path' => '../outside.txt'])->content)->toContain('host file')
        ->and($tools['search_files']->execute(['pattern' => $this->dir . '/*.txt'])->content)->toContain('outside.txt');
    $child = $this->boot->tools(true);
    expect($child)->not->toHaveKeys(['write_file', 'exec'])
        ->and($child['read_file']->execute(['path' => $file])->content)->not->toContain('host file');
});

it('runs PHP as the current user with a fresh script on each exec and no workspace boundary', function () {
    $tools = $this->boot->tools();
    expect($tools)->toHaveKey('exec');
    foreach (['first', 'updated'] as $value) {
        file_put_contents($this->dir . '/script.php', "<?php echo '$value';");
        $result = $tools['exec']->execute(['command' => 'php script.php', 'cwd' => '..']);
        expect(json_decode($result->content, true)['stdout'])->toBe($value);
    }
});

it('honors sandbox requests and never retries a failed sandbox as a host command', function () {
    $path = getenv('PATH');
    file_put_contents($this->dir . '/codex', <<<'SH'
#!/bin/sh
printf '%s\n' "$@" > sandbox-args
exit 17
SH);
    chmod($this->dir . '/codex', 0700);
    putenv("PATH=$this->dir:$path");
    try {
        $locked = new BootManager(OpenClawConfig::fromArray(['tools' => ['sandbox' => true, 'write' => true]]), $this->dir, 'ws');
        expect($locked->tools())->not->toHaveKeys(['write_file', 'delete_file']);
        foreach ([[$this->boot, true], [$locked, false]] as [$boot, $requested]) {
            $command = "printf '%s' hello > host";
            $result = $boot->tools()['exec']->execute(['command' => $command, 'sandbox' => $requested]);
            expect($this->dir . '/ws/host')->not->toBeFile()
                ->and(json_decode($result->content, true)['exit_code'])->toBe(17)
                ->and(file($this->dir . '/ws/sandbox-args', FILE_IGNORE_NEW_LINES))->toBe([
                    'sandbox', '-P', ':read-only', '--', '/bin/sh', '-c', $command,
                ]);
        }
    } finally {
        putenv("PATH=$path");
    }
});

it('runs PHP input without shell interpolation and reloads edited classes between calls', function () {
    $exec = $this->boot->tools()['exec'];
    foreach (['one', 'two'] as $version) {
        file_put_contents($this->dir . '/ws/Version.php', "<?php final class Version { const NAME = '$version'; }");
        $result = $exec->execute([
            'language' => 'php',
            'command' => <<<'CODE'
require 'Version.php';
echo Version::NAME, ' $HOME';
CODE,
        ]);
        expect(json_decode($result->content, true)['stdout'])->toBe($version . ' $HOME');
    }
});
