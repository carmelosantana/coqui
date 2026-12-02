<?php

declare(strict_types=1);

/**
 * AgentTurnManager::cancel() stops an API turn by sending SIGTERM to its
 * turn:run child. That child's SIGTERM handler only cancels a token, and the
 * handler replaces the default kill, so the token has to reach the agent or a
 * Stop does nothing.
 */
test('turn:run hands its SIGTERM cancellation token to every agent run', function () {
    $source = (string) file_get_contents(__DIR__ . '/../../../src/Command/TurnRunCommand.php');

    foreach (['runWithObserver', 'runSegment'] as $method) {
        preg_match('/\$agentRunner->' . $method . '\((.*?)\n\s*\);/s', $source, $call);

        expect($call)->not->toBeEmpty("TurnRunCommand no longer calls {$method}()")
            ->and($call[1])->toContain('cancellationToken: $cancellationToken');
    }
});

test('turn:run records a stopped turn row as cancelled and a failed one as failed', function () {
    $source = (string) file_get_contents(__DIR__ . '/../../../src/Command/TurnRunCommand.php');

    preg_match('/if \(\$cancellationToken->isCancelled\(\)\) \{(.*?)return 2;/s', $source, $cancelBranch);
    preg_match('/if \(\$turnResult->error !== null\) \{(.*?)return Command::FAILURE;/s', $source, $errorBranch);

    expect($cancelBranch[1] ?? '')->toContain('setTurnStatusForProcess($turnProcessId, TurnStatus::Cancelled)')
        ->and($errorBranch[1] ?? '')->toContain('setTurnStatusForProcess($turnProcessId, TurnStatus::Failed)');
});

test('turn:run appends complete before it writes a terminal turn process status', function () {
    $source = (string) file_get_contents(__DIR__ . '/../../../src/Command/TurnRunCommand.php');

    preg_match_all("/appendTurnEvent\\(\\s*\\\$turnProcessId,\\s*'complete'|updateTurnProcessStatus\\(\\\$turnProcessId, '(?:failed|completed)'/", $source, $calls);

    // Calls alternate complete → status for every terminal branch.
    $kinds = array_map(static fn(string $c): string => str_starts_with($c, 'append') ? 'complete' : 'status', $calls[0]);
    expect($kinds)->toBe(['complete', 'status', 'complete', 'status', 'complete', 'status', 'complete', 'status']);
});
