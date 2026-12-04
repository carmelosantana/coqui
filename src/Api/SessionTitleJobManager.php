<?php

declare(strict_types=1);

namespace CoquiBot\Coqui\Api;

use CoquiBot\Coqui\Storage\SessionStorage;
use CoquiBot\Coqui\Support\Clock;
use CoquiBot\Coqui\Support\ProcessSpawner;

/**
 * Manages internal session title worker processes.
 *
 * Title generation is intentionally decoupled from interactive response
 * delivery. The API server periodically reaps finished title workers and
 * starts pending jobs from the session_title_jobs queue.
 */
final class SessionTitleJobManager
{
    private const GRACEFUL_SHUTDOWN_TIMEOUT_MS = 3000;

    /**
     * How long a wrapper may be gone before a child that never recorded its
     * PID is treated as dead (boot can be slow).
     */
    private const float CHILD_LIVENESS_GRACE_SECONDS = 10.0;

    /** @var array<string, resource> */
    private array $processes = [];

    /** @var array<string, array<int, resource>> */
    private array $pipes = [];

    /** @var array<string, int> Wrapper PID captured at spawn */
    private array $pids = [];

    /** @var array<string, float> Wall-clock time each wrapper was first seen exited */
    private array $wrapperExitedAt = [];

    private ?string $lastTickAt = null;

    public function __construct(
        private readonly SessionStorage $storage,
        private readonly string $coquiBinPath,
        private readonly string $configPath,
        private readonly string $workDir,
        private readonly string $workspacePath = '',
        private readonly int $maxConcurrent = 2,
        private readonly bool $unsafeMode = false,
        private readonly float $childLivenessGraceSeconds = self::CHILD_LIVENESS_GRACE_SECONDS,
    ) {}

    public function tick(): void
    {
        $this->lastTickAt = Clock::nowUtc();
        $this->reapFinishedProcesses();
        $this->startPendingJobs();
    }

    public function shutdown(): void
    {
        foreach (array_keys($this->processes) as $jobId) {
            $process = $this->processes[$jobId];
            $pid = $this->signalPid($jobId, $this->storage->getSessionTitleJob($jobId));

            ProcessSpawner::terminateGracefully($process, $pid, self::GRACEFUL_SHUTDOWN_TIMEOUT_MS);
            $this->closeProcess($jobId);
        }
    }

    public function activeCount(): int
    {
        return count($this->processes);
    }

    public function pendingCount(): int
    {
        return count($this->storage->getPendingSessionTitleJobs());
    }

    public function lastTickAt(): ?string
    {
        return $this->lastTickAt;
    }

    /**
     * The tracked handle is the `setsid --fork` wrapper, which exits almost at
     * once, so its exit says nothing about the job. Consult the job row and the
     * PID the child records before failing anything.
     */
    private function reapFinishedProcesses(): void
    {
        foreach ($this->processes as $jobId => $process) {
            $status = proc_get_status($process);

            if ($status['running']) {
                continue;
            }

            $job = $this->storage->getSessionTitleJob($jobId);
            $dbStatus = is_array($job) ? (string) ($job['status'] ?? '') : '';

            if ($dbStatus === 'completed' || $dbStatus === 'failed') {
                $this->closeProcess($jobId);
                continue;
            }

            $wrapperPid = $this->pids[$jobId] ?? 0;
            $childPid = is_array($job) ? (int) ($job['pid'] ?? 0) : 0;
            $childPidRecorded = $childPid > 0 && $childPid !== $wrapperPid;

            if ($childPidRecorded && ProcessSpawner::isProcessAlive($childPid)) {
                continue;
            }

            if (!$childPidRecorded) {
                $firstSeen = $this->wrapperExitedAt[$jobId] ??= microtime(true);
                if ((microtime(true) - $firstSeen) < $this->childLivenessGraceSeconds) {
                    continue;
                }
            }

            $exitCode = $status['exitcode'];
            $stderr = '';
            if (isset($this->pipes[$jobId][2])) {
                $stderr = stream_get_contents($this->pipes[$jobId][2]) ?: '';
            }

            $this->closeProcess($jobId);

            $error = $stderr !== '' ? mb_substr($stderr, 0, 1000) : 'Process exited unexpectedly';
            $this->storage->updateSessionTitleJobStatusConditional(
                $jobId,
                'failed',
                'running',
                ['error' => sprintf('Exit code %d: %s', $exitCode, $error)],
            );
        }
    }

    /**
     * The PID to signal: the child's own recorded PID, else the wrapper's.
     *
     * @param array<string, mixed>|null $job
     */
    private function signalPid(string $jobId, ?array $job): int
    {
        $childPid = is_array($job) ? (int) ($job['pid'] ?? 0) : 0;

        return $childPid > 0 ? $childPid : ($this->pids[$jobId] ?? 0);
    }

    private function startPendingJobs(): void
    {
        $available = $this->maxConcurrent - count($this->processes);
        if ($available <= 0) {
            return;
        }

        $jobs = $this->storage->getPendingSessionTitleJobs($available);
        foreach ($jobs as $job) {
            $this->spawnProcess((string) $job['id']);
        }
    }

    private function spawnProcess(string $jobId): bool
    {
        $cmd = [
            PHP_BINARY,
            $this->coquiBinPath,
            'session-title:run',
            $jobId,
            '--workdir', $this->workDir,
        ];

        if ($this->workspacePath !== '') {
            $cmd[] = '--workspace';
            $cmd[] = $this->workspacePath;
        }

        if ($this->configPath !== '') {
            $cmd[] = '--config';
            $cmd[] = $this->configPath;
        }

        if ($this->unsafeMode) {
            $cmd[] = '--unsafe';
        }

        $result = ProcessSpawner::spawn($cmd, $this->workDir);
        if ($result === null) {
            $this->storage->updateSessionTitleJobStatus($jobId, 'failed', ['error' => 'Failed to spawn session title worker']);
            return false;
        }

        $this->processes[$jobId] = $result['process'];
        $this->pipes[$jobId] = $result['pipes'];

        $pid = ProcessSpawner::getPid($result['process']);
        $extra = $pid > 0 ? ['pid' => $pid] : [];
        if ($pid > 0) {
            $this->pids[$jobId] = $pid;
        }

        $this->storage->updateSessionTitleJobStatusConditional($jobId, 'running', 'pending', $extra);

        return true;
    }

    private function closeProcess(string $jobId): void
    {
        if (isset($this->pipes[$jobId])) {
            foreach ($this->pipes[$jobId] as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }

            unset($this->pipes[$jobId]);
        }

        if (isset($this->processes[$jobId])) {
            proc_close($this->processes[$jobId]);
            unset($this->processes[$jobId]);
        }

        unset($this->pids[$jobId], $this->wrapperExitedAt[$jobId]);
    }
}