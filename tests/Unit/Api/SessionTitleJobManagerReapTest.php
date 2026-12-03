<?php

declare(strict_types=1);

use CoquiBot\Coqui\Api\SessionTitleJobManager;
use CoquiBot\Coqui\Storage\SessionStorage;
use CoquiBot\Coqui\Support\ProcessSpawner;

/**
 * Title workers are spawned through ProcessSpawner, which wraps them in
 * `setsid --fork`: the wrapper exits at once while the real child runs on.
 * These tests spawn a fake `session-title:run` through the real manager.
 */
beforeEach(function () {
    $this->workspace = sys_get_temp_dir() . '/coqui-title-reap-' . bin2hex(random_bytes(8));
    mkdir($this->workspace . '/data', 0775, true);
    $this->dbPath = $this->workspace . '/data/coqui.db';
    $this->storage = new SessionStorage($this->dbPath);
    $this->sessionId = $this->storage->createSession('orchestrator', 'test/model');

    $this->autoload = dirname((new ReflectionClass(SessionStorage::class))->getFileName(), 3) . '/vendor/autoload.php';
    $this->sentinel = $this->workspace . '/sentinel';
    $this->ready = $this->workspace . '/ready';
});

afterEach(function () {
    releaseTestObjectProperties($this);
    cleanupSqliteTestDb($this->dbPath);
    cleanupTestTree($this->workspace);
});

/**
 * A fake `session-title:run` that records its own PID like the real command,
 * then stays alive until the sentinel file is removed and completes the job.
 */
function writeFakeTitleBin(string $path, string $autoload, string $dbPath, string $sentinel, string $ready): void
{
    $src = '<?php' . "\n"
        . "require " . var_export($autoload, true) . ";\n"
        . "use CoquiBot\\Coqui\\Storage\\SessionStorage;\n"
        . "\$argv = \$_SERVER['argv'];\n"
        . "\$id = '';\n"
        . "foreach (\$argv as \$i => \$a) { if (\$a === 'session-title:run') { \$id = \$argv[\$i + 1] ?? ''; break; } }\n"
        . "\$storage = new SessionStorage(" . var_export($dbPath, true) . ");\n"
        . "\$storage->updateSessionTitleJobStatus(\$id, 'running', ['pid' => getmypid()]);\n"
        . "file_put_contents(" . var_export($ready, true) . ", '1');\n"
        . "while (file_exists(" . var_export($sentinel, true) . ")) { usleep(50000); }\n"
        . "\$storage->updateSessionTitleJobStatus(\$id, 'completed');\n"
        . "exit(0);\n";

    file_put_contents($path, $src);
}

function tickTitleUntil(SessionTitleJobManager $manager, callable $predicate, float $timeoutSeconds = 20.0): bool
{
    $deadline = microtime(true) + $timeoutSeconds;
    while (microtime(true) < $deadline) {
        $manager->tick();
        if ($predicate()) {
            return true;
        }
        usleep(100000);
    }

    return $predicate();
}

function makeTitleManager(string $bin, string $workspace, SessionStorage $storage): SessionTitleJobManager
{
    return new SessionTitleJobManager(
        storage: $storage,
        coquiBinPath: $bin,
        configPath: '',
        workDir: $workspace,
        workspacePath: $workspace,
    );
}

test('reap does not fail a title job whose detached child is still running', function () {
    $bin = $this->workspace . '/fake-coqui';
    writeFakeTitleBin($bin, $this->autoload, $this->dbPath, $this->sentinel, $this->ready);
    file_put_contents($this->sentinel, '1');

    $manager = makeTitleManager($bin, $this->workspace, $this->storage);
    $jobId = $this->storage->enqueueSessionTitleJob($this->sessionId, 'Name this session');

    $ready = $this->ready;
    expect(tickTitleUntil($manager, fn() => file_exists($ready)))->toBeTrue();
    for ($i = 0; $i < 5; $i++) {
        $manager->tick();
        usleep(100000);
    }

    expect($this->storage->getSessionTitleJob($jobId)['status'])->toBe('running');

    unlink($this->sentinel);
    $storage = $this->storage;
    expect(tickTitleUntil($manager, fn() => $storage->getSessionTitleJob($jobId)['status'] === 'completed'))->toBeTrue();
});

test('shutdown stops the detached session-title:run child, not just the exited setsid wrapper', function () {
    $bin = $this->workspace . '/fake-coqui';
    writeFakeTitleBin($bin, $this->autoload, $this->dbPath, $this->sentinel, $this->ready);
    file_put_contents($this->sentinel, '1');

    $manager = makeTitleManager($bin, $this->workspace, $this->storage);
    $jobId = $this->storage->enqueueSessionTitleJob($this->sessionId, 'Name this session');

    $ready = $this->ready;
    expect(tickTitleUntil($manager, fn() => file_exists($ready)))->toBeTrue();
    $childPid = (int) ($this->storage->getSessionTitleJob($jobId)['pid'] ?? 0);
    expect($childPid)->toBeGreaterThan(0);

    $manager->shutdown();

    $deadline = microtime(true) + 5.0;
    while (ProcessSpawner::isProcessAlive($childPid) && microtime(true) < $deadline) {
        usleep(100000);
    }
    $stopped = !ProcessSpawner::isProcessAlive($childPid);
    if (!$stopped) {
        posix_kill($childPid, SIGKILL);
    }

    expect($stopped)->toBeTrue();
});

test('session-title:run records its own PID for the manager to signal', function () {
    $source = (string) file_get_contents(__DIR__ . '/../../../src/Command/SessionTitleRunCommand.php');

    expect($source)->toContain("updateSessionTitleJobStatus(\$jobId, 'running', ['pid' => getmypid()])");
});
