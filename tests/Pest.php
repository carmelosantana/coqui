<?php

declare(strict_types=1);

use CarmeloSantana\PHPAgents\Contract\ToolInterface;
use CarmeloSantana\PHPAgents\Contract\ToolkitInterface;

function toolFromToolkit(ToolkitInterface $toolkit, string $name): ToolInterface
{
	foreach ($toolkit->tools() as $tool) {
		if ($tool->name() === $name) {
			return $tool;
		}
	}

	throw new InvalidArgumentException(sprintf('Tool "%s" not found.', $name));
}

/**
	* @return array<string, mixed>
	*/
function assertStructuredToolResult(CarmeloSantana\PHPAgents\Tool\ToolResult $result): array
{
	expect($result->status)->toBe(CarmeloSantana\PHPAgents\Enum\ToolResultStatus::Success);
	expect($result->mimeType)->toBe('application/json');
	expect($result->displayHint)->toBe('structured-json');

	$data = json_decode($result->content, true);
	expect($data)->toBeArray();

	return $data;
}

function releaseTestObjectProperties(object $context): void
{
	foreach (array_keys(get_object_vars($context)) as $property) {
		if (is_object($context->{$property})) {
			$context->{$property} = null;
		}
	}

	gc_collect_cycles();
}

function cleanupSqliteTestDb(string $dbPath): void
{
	foreach (['', '-wal', '-shm'] as $suffix) {
		$path = $dbPath . $suffix;

		for ($attempt = 0; $attempt < 5; $attempt++) {
			clearstatcache(true, $path);
			if (!file_exists($path)) {
				break;
			}

			if (@unlink($path)) {
				break;
			}

			usleep(50_000);
		}
	}
}

function cleanupTestTree(string $dir): void
{
	if (!is_dir($dir)) {
		return;
	}

	$files = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
		RecursiveIteratorIterator::CHILD_FIRST,
	);

	foreach ($files as $file) {
		$path = $file->getPathname();
		if ($file->isDir()) {
			@rmdir($path);
		} else {
			@unlink($path);
		}
	}

	@rmdir($dir);
}

function fakeCredentials(array $values): CoquiBot\Coqui\Contract\CredentialResolverInterface
{
    return new class($values) implements CoquiBot\Coqui\Contract\CredentialResolverInterface {
        /** @param array<string, string> $values */
        public function __construct(private array $values) {}

        public function get(string $key): ?string
        {
            return $this->values[$key] ?? null;
        }

        public function has(string $key): bool
        {
            return isset($this->values[$key]);
        }

        public function set(string $key, string $value): void
        {
            $this->values[$key] = $value;
        }

        public function delete(string $key): void
        {
            unset($this->values[$key]);
        }

        public function loadIntoProcessEnv(): void {}

        /** @return string[] */
        public function keys(): array
        {
            return array_keys($this->values);
        }

        public function envPath(): string
        {
            return '/tmp/.env';
        }
    };
}

/**
 * A resolver that fails on one method, to exercise the redactor's fail-closed paths.
 *
 * @param 'get'|'keys' $throwOn
 */
function throwingCredentials(string $throwOn): CoquiBot\Coqui\Contract\CredentialResolverInterface
{
    return new class($throwOn) implements CoquiBot\Coqui\Contract\CredentialResolverInterface {
        public function __construct(private string $throwOn) {}

        public function get(string $key): ?string
        {
            if ($this->throwOn === 'get') {
                throw new RuntimeException('resolver unavailable');
            }

            return 'supersecretvalue123';
        }

        public function has(string $key): bool
        {
            return true;
        }

        public function set(string $key, string $value): void {}

        public function delete(string $key): void {}

        public function loadIntoProcessEnv(): void {}

        /** @return string[] */
        public function keys(): array
        {
            if ($this->throwOn === 'keys') {
                throw new RuntimeException('resolver unavailable');
            }

            return ['GITHUB_TOKEN'];
        }

        public function envPath(): string
        {
            return '/tmp/.env';
        }
    };
}
