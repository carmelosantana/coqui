<?php

declare(strict_types=1);

namespace CoquiBot\Coqui\Storage;

use CarmeloSantana\PHPAgents\Message\AssistantMessage;
use CarmeloSantana\PHPAgents\Message\Conversation;
use CarmeloSantana\PHPAgents\Message\UserMessage;
use CoquiBot\Coqui\Support\IdGenerator;
use CoquiBot\Coqui\Support\SqlitePragmas;
use PDO;

final class SessionStorage
{
    private PDO $db;

    public function __construct(string $dbPath)
    {
        if (!is_dir(dirname($dbPath))) {
            mkdir(dirname($dbPath), 0700, true);
        }
        $this->db = new PDO("sqlite:$dbPath");
        SqlitePragmas::applyTo($this->db);
        $this->db->exec('PRAGMA busy_timeout=5000');
        if ($this->schemaVersion() === 1) {
            return;
        }
        $this->db->exec('BEGIN IMMEDIATE');
        // Another process may have initialized the schema while we waited for the lock.
        $schema = $this->schemaVersion();
        if ($schema > 1) {
            $this->db->exec('ROLLBACK');
            throw new \RuntimeException('This chat database requires a newer Coqui version');
        }
        if ($schema === 1) {
            $this->db->exec('COMMIT');
            return;
        }
        $this->db->exec(<<<SQL
            CREATE TABLE IF NOT EXISTS sessions (
                id TEXT PRIMARY KEY, model TEXT NOT NULL, thread_id TEXT, updated_at TEXT NOT NULL
            );
            CREATE TABLE IF NOT EXISTS turns (
                id TEXT PRIMARY KEY, session_id TEXT NOT NULL REFERENCES sessions(id),
                prompt TEXT NOT NULL, answer TEXT
            );
            CREATE INDEX IF NOT EXISTS turns_session ON turns(session_id);
            ALTER TABLE sessions ADD COLUMN parent_id TEXT REFERENCES sessions(id);
            ALTER TABLE turns ADD COLUMN status TEXT NOT NULL DEFAULT 'queued';
            ALTER TABLE turns ADD COLUMN request_id TEXT;
            ALTER TABLE turns ADD COLUMN started INTEGER;
            ALTER TABLE turns ADD COLUMN pid INTEGER;
            ALTER TABLE turns ADD COLUMN error TEXT;
            UPDATE turns SET status = CASE WHEN answer IS NULL THEN 'failed' ELSE 'completed' END;
            CREATE INDEX children ON sessions(parent_id);
            CREATE UNIQUE INDEX outstanding ON turns(session_id) WHERE status IN ('queued', 'running');
            CREATE UNIQUE INDEX requests ON turns(session_id, request_id);
            PRAGMA user_version=1;
            COMMIT;
        SQL);
    }

    /** @phpstan-impure */
    private function schemaVersion(): int
    {
        $version = $this->db->prepare('PRAGMA user_version');
        $version->execute();
        return (int) $version->fetchColumn();
    }

    public function getPdo(): PDO
    {
        return $this->db;
    }

    public function createSession(string $model, ?string $parent = null): string
    {
        $id = IdGenerator::hex();
        $this->db->prepare('INSERT INTO sessions(id, model, updated_at, parent_id) VALUES (?, ?, ?, ?)')
            ->execute([$id, $model, date('c'), $parent]);
        return $id;
    }

    /** @return array{id:string, model:string, thread_id:?string, updated_at:string, parent_id:?string} */
    public function session(string $id): array
    {
        $stmt = $this->db->prepare('SELECT * FROM sessions WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new \InvalidArgumentException("Unknown session $id");
    }

    /** @return list<array{id:string, model:string, updated_at:string}> */
    public function sessions(): array
    {
        $stmt = $this->db->prepare('SELECT id, model, updated_at FROM sessions WHERE parent_id IS NULL ORDER BY updated_at DESC, rowid DESC LIMIT 20');
        $stmt->execute();
        return array_values($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function createTurn(string $sessionId, string $userPrompt, ?string $requestId = null): string
    {
        $this->recoverInterrupted($sessionId);
        $id = IdGenerator::hex();
        $stmt = $this->db->prepare('INSERT OR IGNORE INTO turns(id, session_id, prompt, request_id, started)
            VALUES (?, ?, ?, ?, unixepoch())');
        $stmt->execute([$id, $sessionId, $userPrompt, $requestId]);
        if (!$stmt->rowCount()) {
            throw new \DomainException('Session busy or duplicate request');
        }
        return $id;
    }

    public function claim(string $turn): void
    {
        $stmt = $this->db->prepare("UPDATE turns SET status='running', pid=? WHERE id=? AND status='queued'");
        $stmt->execute([getmypid(), $turn]);
        if (!$stmt->rowCount()) {
            throw new \DomainException('Turn already claimed');
        }
    }

    public function fail(string $turn, string $error = 'Turn interrupted'): void
    {
        $this->db->prepare("UPDATE turns SET status='failed', error=? WHERE id=? AND status IN ('queued','running')")
            ->execute([$error, $turn]);
    }

    private function recoverInterrupted(string $session): void
    {
        $stmt = $this->db->prepare("SELECT id, pid, started FROM turns WHERE session_id=? AND status IN ('queued','running')");
        $stmt->execute([$session]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return;
        }
        if ($row['pid'] === null && time() - $row['started'] > 60) {
            $this->db->prepare("UPDATE turns SET status='failed' WHERE id=? AND status='queued'")->execute([$row['id']]);
        } elseif ($row['pid'] && function_exists('posix_kill') && !posix_kill($row['pid'], 0) && posix_get_last_error() === 3) {
            $this->fail($row['id']);
        }
    }

    /** @return array{id:string,session_id:string,prompt:string,answer:?string,status:string,request_id:?string,error:?string} */
    public function turn(string $session, string $id): array
    {
        $this->recoverInterrupted($session);
        $stmt = $this->db->prepare('SELECT id, session_id, prompt, answer, status, request_id, error FROM turns WHERE session_id=? AND id=?');
        $stmt->execute([$session, $id]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new \InvalidArgumentException('Unknown turn');
    }

    /** @return list<array{id:string,session_id:string,prompt:string,answer:?string,status:string,request_id:?string,error:?string}> */
    public function turns(string $session): array
    {
        $this->recoverInterrupted($session);
        $stmt = $this->db->prepare('SELECT id, session_id, prompt, answer, status, request_id, error FROM turns WHERE session_id=? ORDER BY rowid');
        $stmt->execute([$session]);
        return array_values($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return list<array{id:string,session_id:string,prompt:string,answer:?string,status:string,request_id:?string,error:?string}> */
    public function children(string $session): array
    {
        $stmt = $this->db->prepare('SELECT id FROM sessions WHERE parent_id=? ORDER BY rowid');
        $stmt->execute([$session]);
        $children = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $child) {
            array_push($children, ...$this->turns($child));
        }
        return $children;
    }

    public function completeTurn(string $session, string $turn, string $answer, ?string $thread): void
    {
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare("UPDATE turns SET answer=?, status='completed'
                WHERE id=? AND session_id=? AND status IN ('running','queued')");
            $stmt->execute([$answer, $turn, $session]);
            if (!$stmt->rowCount()) {
                throw new \DomainException('Turn no longer active');
            }
            $this->db->prepare('UPDATE sessions SET thread_id = ?, updated_at = ? WHERE id = ?')
                ->execute([$thread, date('c'), $session]);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function loadConversation(string $session): Conversation
    {
        $stmt = $this->db->prepare('SELECT prompt, answer FROM turns WHERE session_id = ? AND answer IS NOT NULL ORDER BY rowid');
        $stmt->execute([$session]);
        $history = new Conversation();
        foreach ($stmt as $row) {
            $history->add(new UserMessage($row['prompt']));
            $history->add(new AssistantMessage($row['answer']));
        }
        return $history;
    }
}
