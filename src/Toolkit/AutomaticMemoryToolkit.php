<?php

declare(strict_types=1);

namespace CoquiBot\Coqui\Toolkit;

use CarmeloSantana\PHPAgents\Contract\ToolkitInterface;
use CarmeloSantana\PHPAgents\Tool\Parameter\StringParameter;
use CarmeloSantana\PHPAgents\Tool\Tool;
use CarmeloSantana\PHPAgents\Tool\ToolResult;
use PDO;

final readonly class AutomaticMemoryToolkit implements ToolkitInterface
{
    public function __construct(private PDO $db)
    {
        // Only an opted-in connection records turns. Store references, never duplicate text.
        $db->exec(<<<SQL
            CREATE TABLE IF NOT EXISTS memory_turns (turn_id TEXT PRIMARY KEY REFERENCES turns(id) ON DELETE CASCADE);
            CREATE TEMP TRIGGER IF NOT EXISTS remember_turn AFTER UPDATE OF status ON main.turns
            WHEN NEW.status='completed' AND EXISTS (
                SELECT 1 FROM sessions WHERE id=NEW.session_id AND parent_id IS NULL
            )
            BEGIN
                INSERT OR IGNORE INTO memory_turns VALUES (NEW.id);
            END;
        SQL);
    }

    public function tools(): array
    {
        return [new Tool(
            'memory_search',
            'Find up to five recent excerpts from remembered conversations in this workspace by literal text.',
            [new StringParameter('query', 'Text to find in a prompt or answer', maxLength: 256)],
            function (array $input): ToolResult {
                $query = trim($input['query']);
                if ($query === '') {
                    return ToolResult::error('Specify text to search for');
                }
                $stmt = $this->db->prepare(<<<SQL
                    SELECT substr(prompt, max(1, instr(lower(prompt), lower(:q))-120), 512) AS prompt,
                           substr(answer, max(1, instr(lower(answer), lower(:q))-120), 512) AS answer
                    FROM memory_turns m JOIN turns t ON t.id=m.turn_id
                    WHERE instr(lower(t.prompt), lower(:q)) OR instr(lower(t.answer), lower(:q))
                    ORDER BY m.rowid DESC LIMIT 5
                SQL);
                $stmt->execute(['q' => $query]);
                return ToolResult::json(['matches' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
            },
        )];
    }

    public function guidelines(): string
    {
        return '';
    }
}
