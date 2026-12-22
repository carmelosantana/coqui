<?php

declare(strict_types=1);

namespace CoquiBot\Coqui\Agent;

use CoquiBot\Coqui\Config\OpenClawConfig;
use CoquiBot\Coqui\Storage\SessionStorage;

/** Start a short-lived worker. Only identifiers cross the process boundary. */
final readonly class TurnWorker
{
    public function __construct(
        private SessionStorage $storage,
        private string $workspace,
        private OpenClawConfig $config,
    ) {}

    public function submit(string $session, string $prompt, ?string $requestId = null): string
    {
        if (trim($prompt) === '') {
            throw new \InvalidArgumentException('Empty prompt');
        }
        $turn = $this->storage->createTurn($session, $prompt, $requestId);
        try {
            $env = getenv(null, true);
            unset($env['COQUI_API_KEY']);
            // The launcher exits immediately. The worker must not inherit terminal pipes.
            $process = proc_open([
                '/bin/sh', '-c', '"$@" </dev/null >/dev/null 2>&1 &', 'coqui',
                PHP_BINARY, dirname(__DIR__, 2) . '/bin/coqui-worker',
                $this->workspace, $session, $turn, $this->config->path ?? '',
            ], [], $pipes, null, $env);
            if (!$process || proc_close($process) !== 0) {
                throw new \RuntimeException('Cannot launch worker');
            }
        } catch (\Throwable $e) {
            $this->storage->fail($turn);
            throw $e;
        }
        return $turn;
    }
}
