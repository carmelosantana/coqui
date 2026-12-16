<?php

declare(strict_types=1);

namespace CoquiBot\Coqui\Config;

use CarmeloSantana\PHPAgents\Contract\ToolInterface;
use CoquiBot\Coqui\Contract\MountDefinition;
use CoquiBot\Coqui\Contract\ToolkitVisibility;
use CoquiBot\Coqui\Mcp\McpRuntime;
use CoquiBot\Coqui\Storage\EditHistory;
use CoquiBot\Coqui\Storage\SessionStorage;
use CoquiBot\Coqui\Toolkit\AutomaticMemoryToolkit;
use CoquiBot\Coqui\Toolkit\FileSystemToolkit;
use CoquiBot\Coqui\Toolkit\PersonaToolkit;
use CoquiBot\Coqui\Toolkit\ShellToolkit;

final class BootManager
{
    public readonly string $workspace;
    public readonly SessionStorage $storage;

    public function __construct(
        private readonly OpenClawConfig $config,
        string $dir,
        ?string $override,
    ) {
        $path = (new WorkspaceResolver($config, $dir, $override))->resolve();
        $this->workspace = realpath($path) ?: throw new \RuntimeException('Invalid workspace');
        $this->storage = new SessionStorage($path . '/data/chat.db');
    }

    /** @return array<string,ToolInterface> */
    public function tools(bool $child = false): array
    {
        $path = $this->workspace;
        $config = $this->config;
        $mounts = new MountManager($path, array_map(MountDefinition::fromArray(...), $config->get('agents.defaults.mounts', [])));
        if ($mounts->hasMounts()) {
            $mounts->initialize();
        }
        $allowed = $mounts->allowedPaths();
        $write = !$child && $config->get('tools.write') === true;
        $kits = [
            new FileSystemToolkit(
                $path,
                readOnly: !$write,
                allowedPaths: $allowed,
                history: $write ? new EditHistory($path . '/data') : null,
                extendedEdits: $config->get('tools.extendedEdits') === true,
            ),
        ];
        if (!$child && $config->get('tools.shell') === true) {
            $kits[] = new ShellToolkit(
                $path,
                ShellConfigResolver::resolveAllowed($config),
                ShellConfigResolver::resolveDenied($config),
                rootPath: $path,
                allowedPaths: $allowed,
            );
        }
        $visibility = new ToolkitVisibilityRegistry($path);
        if (!$child && $config->get('tools.memory') === true
            && $visibility->getToolVisibility('memory_search') === ToolkitVisibility::Enabled) {
            $kits[] = new AutomaticMemoryToolkit($this->storage->getPdo());
        }
        if (!$child && $config->get('tools.personas') === true) {
            $kits[] = new PersonaToolkit($path);
        }
        if (!$child && $config->get('tools.packages') === true) {
            (new WorkspaceComposerManager($path))->loadAutoloader();
            $discovery = new ToolkitDiscovery(dirname(__DIR__, 2), $path, $visibility);
            foreach ($discovery->instantiateRegisteredGrouped(context: ['config' => $config]) as $entry) {
                if ($visibility->getPackageVisibility($entry['package']) === ToolkitVisibility::Enabled) {
                    $kits[] = $entry['toolkit'];
                }
            }
        }
        if (!$child && $config->get('tools.mcp') === true) {
            $mcp = McpRuntime::fromWorkspace($path, $config->get(...));
            $mcp->connectEnabled();
            if ($errors = $mcp->manager()->errors()) {
                throw new \RuntimeException(implode("\n", $errors));
            }
            array_push($kits, ...$mcp->serverToolkits());
        }
        $tools = [];
        foreach ($kits as $kit) {
            foreach ($kit->tools() as $tool) {
                $name = $tool->name();
                if ($visibility->getToolVisibility($name) !== ToolkitVisibility::Enabled) {
                    continue;
                }
                if (isset($tools[$name]) || in_array($name, ['done', 'spawn_agent', 'agent_status'], true)) {
                    throw new \LogicException("Reserved or duplicate tool name $name");
                }
                $tools[$name] = $tool;
            }
        }
        return $tools;
    }
}
