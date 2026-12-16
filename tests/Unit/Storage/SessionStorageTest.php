<?php

declare(strict_types=1);

use CoquiBot\Coqui\Storage\SessionStorage;

it('resumes only completed turns from the chosen session in submission order', function () {
    $file = tempnam(sys_get_temp_dir(), 'coqui-chat');
    try {
        $db = new SessionStorage($file);
        $session = $db->createSession('ollama/qwen');
        $other = $db->createSession('codex/default');
        $db->createTurn($session, 'interrupted');
        $db->completeTurn($session, $db->createTurn($session, 'one'), 'first', null);
        $db->completeTurn($other, $db->createTurn($other, 'private'), 'other', 'thread-a');
        $db->completeTurn($session, $db->createTurn($session, 'two'), 'second', null);

        $db = new SessionStorage($file);
        expect($db->session($other)['thread_id'])->toBe('thread-a')
            ->and($db->session($session)['model'])->toBe('ollama/qwen')
            ->and($db->sessions())->toHaveCount(2)
            ->and(array_column($db->loadConversation($session)->toArray(), 'content'))
            ->toBe(['one', 'first', 'two', 'second']);
    } finally {
        unset($db);
        cleanupSqliteTestDb($file);
    }
});

it('refuses unknown session ids', function () {
    (new SessionStorage(':memory:'))->session('unknown');
})->throws(InvalidArgumentException::class, 'Unknown session');
