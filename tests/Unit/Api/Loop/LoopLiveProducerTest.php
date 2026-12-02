<?php

declare(strict_types=1);

use CoquiBot\Coqui\Api\Loop\LoopLiveProducer;
use CoquiBot\Coqui\Storage\LoopStore;
use CoquiBot\Coqui\Storage\SessionStorage;

beforeEach(function () {
    $this->dbPath = sys_get_temp_dir() . '/coqui-loop-live-' . bin2hex(random_bytes(8)) . '.db';
    $this->storage = new SessionStorage($this->dbPath);
    $this->loops = new LoopStore($this->storage->getPdo());
});

afterEach(function () {
    releaseTestObjectProperties($this);
    cleanupSqliteTestDb($this->dbPath);
});

test('loop live budget sums the tokens of every stage task turn', function () {
    $loopId = $this->loops->createLoop(definitionName: 'review-cycle', goal: 'Count tokens.', configuration: []);
    $iterationId = $this->loops->createIteration($loopId, 1);

    foreach ([[0, 'researcher', 120], [1, 'implementer', 30]] as [$index, $role, $tokens]) {
        $stageId = $this->loops->createStage($iterationId, $index, $role);
        $taskSession = $this->storage->createSession($role, 'test/model');
        $taskId = $this->storage->createTask($taskSession, 'work');
        $turnId = $this->storage->createTurn($taskSession, 'work');
        $this->storage->completeTurn($turnId, 'done', $tokens, 0, $tokens, 1, 10, '[]', 0);
        $this->loops->updateStage($stageId, 'running', taskId: $taskId);
    }

    $wire = (new LoopLiveProducer($this->loops))->toWire($loopId);

    expect($wire['budget']['tokens_used'])->toBe(150);
});

test('loop live budget reports elapsed time from start to completion', function () {
    $loopId = $this->loops->createLoop(definitionName: 'review-cycle', goal: 'Time it.', configuration: []);
    $this->storage->getPdo()->prepare('UPDATE loops SET started_at = ?, completed_at = ? WHERE id = ?')
        ->execute(['2026-12-01T10:00:00Z', '2026-12-01T10:00:02.500Z', $loopId]);

    $wire = (new LoopLiveProducer($this->loops))->toWire($loopId);

    expect($wire['budget']['elapsed_ms'])->toBe(2500);
});
