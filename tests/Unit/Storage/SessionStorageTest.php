<?php

declare(strict_types=1);

use CoquiBot\Coqui\Storage\SessionStorage;

it('resumes only completed turns from the chosen session in submission order', function () {
    $file = tempnam(sys_get_temp_dir(), 'coqui-chat');
    try {
        $db = new SessionStorage($file);
        $session = $db->createSession('ollama/qwen');
        $other = $db->createSession('codex/default');
        $db->fail($db->createTurn($session, 'interrupted'));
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

it('allows only one outstanding turn per session across connections', function () {
    $file = tempnam(sys_get_temp_dir(), 'coqui-chat');
    try {
        $first = new SessionStorage($file);
        $second = new SessionStorage($file);
        $id = $first->createSession('codex/default');
        $first->createTurn($id, 'first');
        expect(fn () => $second->createTurn($id, 'second'))->toThrow(DomainException::class, 'busy');
    } finally {
        unset($first, $second);
        cleanupSqliteTestDb($file);
    }
});

it('migrates saved chat history and releases interrupted turns without rewriting old audit rows', function () {
    $file = tempnam(sys_get_temp_dir(), 'coqui-chat');
    try {
        $old = new PDO("sqlite:$file");
        $old->exec(<<<SQL
            CREATE TABLE sessions (id TEXT PRIMARY KEY, model TEXT, thread_id TEXT, updated_at TEXT);
            CREATE TABLE turns (id TEXT PRIMARY KEY, session_id TEXT, prompt TEXT, answer TEXT);
            CREATE TABLE audit_log (id TEXT PRIMARY KEY);
            INSERT INTO sessions VALUES ('s', 'codex/default', 'thread', '2026-11-01');
            INSERT INTO turns VALUES ('t', 's', 'first', 'saved'), ('u', 's', 'second', NULL);
            INSERT INTO audit_log VALUES ('historical');
        SQL);
        unset($old);
        $db = new SessionStorage($file);
        expect(array_column($db->turns('s'), 'status'))->toBe(['completed', 'failed'])
            ->and($db->session('s')['thread_id'])->toBe('thread');
        $db->completeTurn('s', $db->createTurn('s', 'third'), 'new', 'thread');
        expect($db->getPdo()->query('SELECT id FROM audit_log')->fetchAll(PDO::FETCH_COLUMN))->toBe(['historical']);
    } finally {
        unset($db);
        cleanupSqliteTestDb($file);
    }
});
