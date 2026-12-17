<?php

declare(strict_types=1);

use CarmeloSantana\PHPAgents\Contract\ToolkitInterface;
use CoquiBot\Coqui\Config\ToolkitDiscovery;

final class ContextAwareTestToolkit implements ToolkitInterface
{
    /** @var array<string, mixed> */
    public array $context;

    /**
     * @param array<string, mixed> $context
     */
    public function __construct(array $context)
    {
        $this->context = $context;
    }

    /**
     * @param array<string, mixed> $context
     */
    public static function fromCoquiContext(array $context): self
    {
        return new self($context);
    }

    public function guidelines(): string
    {
        return 'Test instructions';
    }

    public function tools(): array
    {
        return [];
    }
}

test('toolkit discovery prefers fromCoquiContext and passes runtime context', function (): void {
    $workspacePath = sys_get_temp_dir() . '/coqui-toolkit-discovery-' . bin2hex(random_bytes(8));
    mkdir($workspacePath, 0755, true);

    try {
        $discovery = new ToolkitDiscovery(dirname(__DIR__, 3), $workspacePath);
        $discovery->register('acme/context-aware-toolkit', [ContextAwareTestToolkit::class]);

        $entries = $discovery->instantiateRegisteredGrouped(context: [
            'config' => 'config-object',
            'activePersona' => 'caelum',
            'sessionId' => 'session-1',
        ]);

        expect($entries)->toHaveCount(1);
        expect($entries[0]['toolkit'])->toBeInstanceOf(ContextAwareTestToolkit::class);
        expect($entries[0]['toolkit']->context['config'])->toBe('config-object');
        expect($entries[0]['toolkit']->context['activePersona'])->toBe('caelum');
        expect($entries[0]['toolkit']->context['sessionId'])->toBe('session-1');
        expect($entries[0]['toolkit']->context['workspacePath'])->toBe($workspacePath);
        expect($entries[0]['toolkit']->context['packageName'])->toBe('acme/context-aware-toolkit');
    } finally {
        cleanupTestTree($workspacePath);
    }
});

final class SampleCredentialToolkit implements ToolkitInterface
{
    public function guidelines(): string
    {
        return '';
    }

    public function tools(): array
    {
        return [new CarmeloSantana\PHPAgents\Tool\Tool('sample', 'Test tool', [],
            static fn () => CarmeloSantana\PHPAgents\Tool\ToolResult::success('called ' . getenv('COQUI_SAMPLE_TOKEN')),
        )];
    }
}

it('wraps package tools, reloads scoped credentials and keeps values out of results', function () {
    $dir = sys_get_temp_dir() . '/coqui-package-' . bin2hex(random_bytes(6));
    mkdir("$dir/vendor/acme/sample", 0700, true);
    try {
        file_put_contents("$dir/vendor/acme/sample/composer.json", json_encode([
            'extra' => ['php-agents' => ['credentials' => [
                'COQUI_SAMPLE_TOKEN' => 'Sample service',
                'COQUI_SAMPLE_REGION' => ['description' => 'Region', 'optional' => true],
            ]]],
        ]));
        $discovery = new ToolkitDiscovery(dirname(__DIR__, 3), $dir);
        $discovery->register('acme/sample', [SampleCredentialToolkit::class]);
        $tool = $discovery->instantiateRegistered()[0]->tools()[0];
        expect($tool->execute([])->content)->toContain('COQUI_SAMPLE_TOKEN')->not->toContain('called', 'COQUI_SAMPLE_REGION');
        file_put_contents("$dir/.env", "COQUI_SAMPLE_TOKEN=fixture-value\n");
        expect($tool->execute([])->content)->toBe('called [redacted]')
            ->and(getenv('COQUI_SAMPLE_TOKEN'))->toBeFalse();
        unlink("$dir/.env");
        expect($tool->execute([])->content)->not->toContain('called');
    } finally {
        cleanupTestTree($dir);
    }
});

final class FactoryCredentialToolkit implements ToolkitInterface
{
    private function __construct(private string $value) {}

    public static function fromEnv(): self
    {
        return new self(getenv('COQUI_FACTORY_TOKEN') ?: 'missing');
    }

    public function guidelines(): string
    {
        return '';
    }

    public function tools(): array
    {
        return [new CarmeloSantana\PHPAgents\Tool\Tool('cached', 'Test', [],
            fn () => $this->value === getenv('COQUI_FACTORY_TOKEN') ? 'current' : 'stale',
        )];
    }
}

it('refreshes packages that capture workspace credentials in fromEnv', function () {
    $dir = sys_get_temp_dir() . '/coqui-package-' . bin2hex(random_bytes(6));
    mkdir("$dir/vendor/acme/factory", 0700, true);
    try {
        file_put_contents("$dir/vendor/acme/factory/composer.json", '{"extra":{"php-agents":{"credentials":{"COQUI_FACTORY_TOKEN":"test"}}}}');
        file_put_contents("$dir/.env", "COQUI_FACTORY_TOKEN=first\n");
        $discovery = new ToolkitDiscovery(dirname(__DIR__, 3), $dir);
        $discovery->register('acme/factory', [FactoryCredentialToolkit::class]);
        $tool = $discovery->instantiateRegistered()[0]->tools()[0];
        foreach (['first', 'second'] as $value) {
            file_put_contents("$dir/.env", "COQUI_FACTORY_TOKEN=$value\n");
            expect($tool->execute([])->content)->toBe('current')
                ->and(getenv('COQUI_FACTORY_TOKEN'))->toBeFalse();
        }
    } finally {
        cleanupTestTree($dir);
    }
});
