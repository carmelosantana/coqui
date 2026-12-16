<?php

declare(strict_types=1);

namespace CoquiBot\Coqui\Tool;

use CarmeloSantana\PHPAgents\Contract\ToolInterface;
use CarmeloSantana\PHPAgents\Contract\ToolkitInterface;
use CarmeloSantana\PHPAgents\Tool\Tool;
use CarmeloSantana\PHPAgents\Tool\ToolResult;

/** Credential names come from a trusted Composer package, never from model input. */
final class CredentialGuardToolkit implements ToolkitInterface
{
    /** @var array<string,ToolInterface> */
    private array $loaded = [];
    private ?string $fingerprint = null;

    /**
     * @param \Closure():?ToolkitInterface $factory
     * @param array<string,bool> $required
     */
    public function __construct(
        private readonly \Closure $factory,
        private readonly string $workspace,
        private readonly array $required,
    ) {}

    /** @return array<string,bool> */
    public static function requirements(string $manifest): array
    {
        if (!is_file($manifest)) {
            return [];
        }
        $json = json_decode((string) file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
        $names = [];
        foreach ($json['extra']['php-agents']['credentials'] ?? [] as $key => $definition) {
            if (is_string($key) && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $key)) {
                $names[$key] = !is_array($definition) || empty($definition['optional']);
            }
        }
        return $names;
    }

    public function tools(): array
    {
        $wrapped = [];
        $this->scoped($this->values());
        foreach ($this->loaded as $name => $tool) {
            $wrapped[] = new Tool($tool->name(), $tool->description(), $tool->parameters(),
                function (array $input) use ($name): ToolResult {
                    $values = $this->values();
                    $missing = array_diff_key(array_filter($this->required), $values);
                    if ($missing) {
                        return ToolResult::error('Configure locally in the environment or workspace .env: ' . implode(', ', array_keys($missing)));
                    }
                    return $this->scoped($values, $name, $input) ?? ToolResult::error('Package tool unavailable');
                });
        }
        return $wrapped;
    }

    /**
     * @param array<string,string> $values
     * @param array<string,mixed> $input
     */
    private function scoped(array $values, ?string $name = null, array $input = []): ?ToolResult
    {
        $previous = [];
        try {
            foreach ($values as $key => $value) {
                $previous[$key] = getenv($key);
                putenv("$key=$value");
            }
            // Some factories cache clients at construction. Refresh them on rotation.
            $fingerprint = hash('sha256', serialize($values));
            if ($this->fingerprint !== $fingerprint) {
                $this->loaded = [];
                foreach (($this->factory)()?->tools() ?? [] as $tool) {
                    $this->loaded[$tool->name()] = $tool;
                }
                $this->fingerprint = $fingerprint;
            }
            if ($name === null || !isset($this->loaded[$name])) {
                return null;
            }
            $result = $this->loaded[$name]->execute($input);
            return $result->withContent(strtr($result->content, array_fill_keys(array_values($values), '[redacted]')));
        } catch (\Throwable) {
            return ToolResult::error('Package tool failed');
        } finally {
            foreach ($previous as $key => $value) {
                putenv($value === false ? $key : "$key=$value");
            }
        }
    }

    /** @return array<string,string> */
    private function values(): array
    {
        $path = $this->workspace . '/.env';
        $values = [];
        foreach (is_file($path) ? (file($path, FILE_IGNORE_NEW_LINES) ?: []) : [] as $line) {
            [$key, $value] = array_pad(explode('=', $line, 2), 2, '');
            $key = trim($key);
            $value = trim(trim($value), "\"'");
            if (isset($this->required[$key]) && $value !== '') {
                $values[$key] = $value;
            }
        }
        foreach ($this->required as $name => $_) {
            $value = getenv($name);
            if ($value !== false && $value !== '') {
                $values[$name] ??= $value;
            }
        }
        return $values;
    }

    public function guidelines(): string
    {
        return '';
    }
}
