<?php

declare(strict_types=1);

namespace CoquiBot\Coqui\Storage;

use CarmeloSantana\PHPAgents\Message\AssistantMessage;
use CarmeloSantana\PHPAgents\Message\Conversation;
use CarmeloSantana\PHPAgents\Message\UserMessage;
use CoquiBot\Coqui\Contract\AuditRedactorInterface;
use CoquiBot\Coqui\Support\IdGenerator;
use CoquiBot\Coqui\Support\SqlitePragmas;
use PDO;

final class SessionStorage
{
    private PDO $db;

    public function __construct(
        string $dbPath,
        private readonly ?AuditRedactorInterface $auditRedactor = new AuditRedactor(),
    ) {
        if (!is_dir(dirname($dbPath))) {
            mkdir(dirname($dbPath), 0700, true);
        }
        $this->db = new PDO("sqlite:$dbPath");
        SqlitePragmas::applyTo($this->db);
        $this->db->exec(<<<SQL
            CREATE TABLE IF NOT EXISTS sessions (
                id TEXT PRIMARY KEY, model TEXT NOT NULL, thread_id TEXT, updated_at TEXT NOT NULL
            );
            CREATE TABLE IF NOT EXISTS turns (
                id TEXT PRIMARY KEY, session_id TEXT NOT NULL REFERENCES sessions(id),
                prompt TEXT NOT NULL, answer TEXT
            );
            CREATE INDEX IF NOT EXISTS turns_session ON turns(session_id);
            CREATE TABLE IF NOT EXISTS audit_log (
                id TEXT PRIMARY KEY, session_id TEXT REFERENCES sessions(id),
                turn_id TEXT REFERENCES turns(id), tool_name TEXT NOT NULL, arguments TEXT NOT NULL,
                action TEXT NOT NULL, reason TEXT, created_at TEXT NOT NULL
            );
            CREATE INDEX IF NOT EXISTS audit_session ON audit_log(session_id);
        SQL);
    }

    public function getPdo(): PDO
    {
        return $this->db;
    }

    public function createSession(string $model): string
    {
        $id = IdGenerator::hex();
        $this->db->prepare('INSERT INTO sessions(id, model, updated_at) VALUES (?, ?, ?)')
            ->execute([$id, $model, date('c')]);
        return $id;
    }

    /** @return array{id:string, model:string, thread_id:?string, updated_at:string} */
    public function session(string $id): array
    {
        $stmt = $this->db->prepare('SELECT * FROM sessions WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new \InvalidArgumentException("Unknown session $id");
    }

    /** @return list<array{id:string, model:string, updated_at:string}> */
    public function sessions(): array
    {
        $stmt = $this->db->prepare('SELECT id, model, updated_at FROM sessions ORDER BY updated_at DESC, rowid DESC LIMIT 20');
        $stmt->execute();
        return array_values($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function createTurn(string $sessionId, string $userPrompt): string
    {
        $id = IdGenerator::hex();
        $this->db->prepare('INSERT INTO turns(id, session_id, prompt) VALUES (?, ?, ?)')
            ->execute([$id, $sessionId, $userPrompt]);
        return $id;
    }

    public function completeTurn(string $session, string $turn, string $answer, ?string $thread): void
    {
        $this->db->beginTransaction();
        try {
            $this->db->prepare('UPDATE turns SET answer = ? WHERE id = ?')->execute([$answer, $turn]);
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

    /**
     * Log a tool execution audit entry.
     *
     * @param array<string, mixed> $arguments
     */
    public function logAudit(
        ?string $sessionId,
        string $toolName,
        array $arguments,
        string $action,
        ?string $reason = null,
        ?string $turnId = null,
    ): string {
        $id = IdGenerator::hex();
        $now = date('c');

        // Fail-closed: a redaction or encoding failure must never fall back to
        // the raw arguments. Persist a placeholder instead.
        try {
            $safeArguments = $this->auditRedactor?->redact($arguments) ?? $arguments;
            $encodedArguments = json_encode(
                $safeArguments,
                JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
            );
        } catch (\Throwable) {
            $encodedArguments = '{"_redaction":"redaction-failed"}';
        }

        try {
            $safeReason = $this->auditRedactor?->redactScalar($reason) ?? $reason;
        } catch (\Throwable) {
            $safeReason = '[redaction-failed]';
        }

        $stmt = $this->db->prepare(<<<SQL
            INSERT INTO audit_log (id, session_id, tool_name, arguments, action, reason, turn_id, created_at)
            VALUES (:id, :session_id, :tool_name, :arguments, :action, :reason, :turn_id, :created_at)
        SQL);

        $stmt->execute([
            'id' => $id,
            'session_id' => $sessionId,
            'tool_name' => $toolName,
            'arguments' => $encodedArguments,
            'action' => $action,
            'reason' => $safeReason,
            'turn_id' => $turnId,
            'created_at' => $now,
        ]);

        return $id;
    }

    /**
     * Get audit log entries, optionally filtered by session and/or action.
     *
     * @return array<array<string, mixed>>
     */
    public function getAuditLog(
        ?string $sessionId = null,
        ?string $action = null,
        int $limit = 100,
    ): array {
        $conditions = [];
        $params = [];

        if ($sessionId !== null) {
            $conditions[] = 'session_id = :session_id';
            $params['session_id'] = $sessionId;
        }

        if ($action !== null) {
            $conditions[] = 'action = :action';
            $params['action'] = $action;
        }

        $where = !empty($conditions) ? 'WHERE ' . implode(' AND ', $conditions) : '';

        $stmt = $this->db->prepare(<<<SQL
            SELECT id, session_id, tool_name, arguments, action, reason, created_at
            FROM audit_log
            {$where}
            ORDER BY created_at DESC
            LIMIT :limit
        SQL);

        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value);
        }
        $stmt->bindValue('limit', $limit, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
