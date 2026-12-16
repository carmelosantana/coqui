<?php

declare(strict_types=1);

namespace CoquiBot\Coqui\Config;

use CarmeloSantana\PHPAgents\Contract\ToolInterface;
use CoquiBot\Coqui\Contract\MountDefinition;
use CoquiBot\Coqui\Contract\ToolkitVisibility;
use CoquiBot\Coqui\Mcp\McpRuntime;
use CoquiBot\Coqui\Storage\AuditRedactor;
use CoquiBot\Coqui\Storage\EditHistory;
use CoquiBot\Coqui\Storage\SessionStorage;
use CoquiBot\Coqui\Toolkit\FileSystemToolkit;
use CoquiBot\Coqui\Toolkit\ShellToolkit;

final class BootManager
{
    public readonly string $workspace;
    public readonly SessionStorage $storage;
    private readonly CredentialResolver $credentials;
    private ?ToolkitDiscovery $discovery = null;

    public function __construct(
        private readonly OpenClawConfig $config,
        string $dir,
        ?string $override,
    ) {
        $path = (new WorkspaceResolver($config, $dir, $override))->resolve();
        $this->workspace = realpath($path) ?: throw new \RuntimeException('Invalid workspace');
        $this->credentials = new CredentialResolver($path);
        $this->storage = new SessionStorage($path . '/data/chat.db', auditRedactor: new AuditRedactor(
            $this->credentials,
            fn () => array_keys($this->discovery?->collectAllCredentialRequirements() ?? []),
            extraNames: ['OPENAI_API_KEY', 'ANTHROPIC_API_KEY', 'GEMINI_API_KEY', 'COQUI_API_KEY'],
        ));
    }

    /** @return array<string,ToolInterface> */
    public function tools(): array
    {
        $path = $this->workspace;
        $config = $this->config;
        $mounts = new MountManager($path, array_map(MountDefinition::fromArray(...), $config->get('agents.defaults.mounts', [])));
        if ($mounts->hasMounts()) {
            $mounts->initialize();
        }
        $allowed = $mounts->allowedPaths();
        $kits = [
            new FileSystemToolkit(
                $path,
                allowedPaths: $allowed,
                history: new EditHistory($path . '/data'),
                extendedEdits: $config->get('tools.extendedEdits') === true,
            ),
            new ShellToolkit($path, ShellConfigResolver::resolveAllowed($config),
                ShellConfigResolver::resolveDenied($config), rootPath: $path, allowedPaths: $allowed),
        ];
        $visibility = new ToolkitVisibilityRegistry($path);
        if ($config->get('tools.packages') === true) {
            (new WorkspaceComposerManager($path))->loadAutoloader();
            $this->discovery = new ToolkitDiscovery(dirname(__DIR__, 2), $path, $this->credentials, $visibility);
            foreach ($this->discovery->instantiateRegisteredGrouped(context: ['config' => $config]) as $entry) {
                if ($visibility->getPackageVisibility($entry['package']) === ToolkitVisibility::Enabled) {
                    $kits[] = $entry['toolkit'];
                }
            }
        }
        if ($config->get('tools.mcp') === true) {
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
                if (isset($tools[$name]) || $name === 'done') {
                    throw new \LogicException("Reserved or duplicate tool name $name");
                }
                $tools[$name] = $tool;
            }
        }
        return $tools;
    }
}
