<?php

declare(strict_types=1);

use CoquiBot\Coqui\Config\BootManager;
use CoquiBot\Coqui\Config\OpenClawConfig;

it('offers automatic memory and persona files only through optional parent tools', function () {
    $dir = sys_get_temp_dir() . '/coqui-[kits]-' . bin2hex(random_bytes(6));
    mkdir($dir . '/personas/editor', 0700, true);
    file_put_contents($dir . '/personas/editor/soul.md', 'Prefer short sentences.');
    symlink(dirname($dir), $dir . '/personas/escape');
    try {
        $default = new BootManager(OpenClawConfig::fromArray([]), $dir, $dir);
        expect($default->tools())->not->toHaveKeys(['memory_search', 'persona']);
        $id = $default->storage->createSession('codex/default');
        $default->storage->completeTurn($id, $default->storage->createTurn($id, 'old preference'), 'old', null);
        $config = OpenClawConfig::fromArray(['tools' => ['memory' => true, 'personas' => true]]);
        $boot = new BootManager($config, $dir, $dir);
        $tools = $boot->tools();
        expect($tools)->toHaveKeys(['memory_search', 'persona'])
            ->and($boot->tools(true))->not->toHaveKeys(['memory_search', 'persona']);
        $db = $boot->storage;
        $db->completeTurn($id, $db->createTurn($id, 'my preference'), 'short prose', null);
        $child = $db->createSession('codex/default', $id);
        $db->completeTurn($child, $db->createTurn($child, 'child preference'), 'child', null);
        $db->fail($db->createTurn($id, 'failed preference'));
        $tools = (new BootManager($config, $dir, $dir))->tools();
        $memory = assertStructuredToolResult($tools['memory_search']->execute(['query' => 'Preference']));
        expect($memory['matches'])->toBe([['prompt' => 'my preference', 'answer' => 'short prose']]);
        expect(assertStructuredToolResult($tools['persona']->execute([]))['names'])->toBe(['editor'])
            ->and($tools['persona']->execute(['name' => 'editor'])->content)->toContain('Prefer short sentences.')
            ->and($tools['persona']->execute(['name' => '../editor'])->content)->not->toContain('Prefer short sentences.');
    } finally {
        unlink($dir . '/personas/escape');
        cleanupTestTree($dir);
    }
});
