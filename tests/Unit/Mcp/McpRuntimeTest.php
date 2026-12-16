<?php

declare(strict_types=1);

use CoquiBot\Coqui\Mcp\McpRuntime;
use CoquiBot\Coqui\Mcp\McpServerToolkit;

it('builds a runtime with no policy and an empty server list', function (): void {
    $workspace = sys_get_temp_dir() . '/mcp-runtime-' . uniqid();
    $runtime = McpRuntime::fromWorkspace($workspace);

    expect($runtime->serverToolkits())->toBe([]);
    expect($runtime->managementService())->not->toBeNull();
});

it('exposes one server toolkit per enabled server', function (): void {
    $workspace = sys_get_temp_dir() . '/mcp-runtime-' . uniqid();
    $runtime = McpRuntime::fromWorkspace($workspace);
    $runtime->config()->addServer('github', ['command' => 'npx', 'args' => ['-y', 'x']]);
    $runtime->config()->save();

    $toolkits = $runtime->serverToolkits();
    expect($toolkits)->toHaveCount(1);
    expect($toolkits[0])->toBeInstanceOf(McpServerToolkit::class);
});

it('applies the stdio policy at connection time to saved servers', function () {
    $workspace = sys_get_temp_dir() . '/mcp-policy-' . bin2hex(random_bytes(6));
    try {
        $runtime = McpRuntime::fromWorkspace($workspace,
            fn ($key) => str_ends_with($key, '.deniedStdioCommands') ? [['coqui-test-unavailable']] : []);
        $runtime->config()->addServer('sample', ['command' => 'coqui-test-unavailable']);
        $runtime->config()->save();
        expect(fn () => $runtime->manager()->connectServer('sample'))
            ->toThrow(InvalidArgumentException::class, 'blocked by policy');
    } finally {
        cleanupTestTree($workspace);
    }
});
