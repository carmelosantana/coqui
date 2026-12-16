<?php

declare(strict_types=1);

namespace CoquiBot\Coqui\Toolkit;

use CarmeloSantana\PHPAgents\Contract\ToolkitInterface;
use CarmeloSantana\PHPAgents\Tool\Parameter\StringParameter;
use CarmeloSantana\PHPAgents\Tool\Tool;
use CarmeloSantana\PHPAgents\Tool\ToolResult;

final readonly class PersonaToolkit implements ToolkitInterface
{
    public function __construct(private string $workspace) {}

    public function tools(): array
    {
        return [new Tool(
            'persona',
            'List available workspace personas, or read a named persona when the user asks for its style.',
            [new StringParameter('name', 'Optional persona name', false)],
            function (array $input): ToolResult {
                $files = [];
                $dir = $this->workspace . '/personas';
                if (realpath($dir) === $dir && is_dir($dir) && is_readable($dir)) {
                    foreach (scandir($dir) ?: [] as $name) {
                        $path = "$dir/$name/soul.md";
                        if (realpath($path) === $path && is_file($path) && is_readable($path)) {
                            $files[$name] = $path;
                        }
                    }
                }
                if (!isset($input['name'])) {
                    return ToolResult::json(['names' => array_map('strval', array_keys($files))]);
                }
                $path = $files[$input['name']] ?? null;
                if (!$path) {
                    return ToolResult::error('Unknown persona');
                }
                $text = file_get_contents($path, length: 32769);
                return $text !== false && strlen($text) <= 32768
                    ? ToolResult::success($text) : ToolResult::error('Cannot read persona within 32 KiB');
            },
        )];
    }

    public function guidelines(): string
    {
        return '';
    }
}
