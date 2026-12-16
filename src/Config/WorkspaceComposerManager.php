<?php

declare(strict_types=1);

namespace CoquiBot\Coqui\Config;

use CarmeloSantana\PathHelper\PathHelper;

final readonly class WorkspaceComposerManager
{
    public function __construct(private string $workspacePath) {}

    /**
     * Load the workspace autoloader if it exists.
     *
     * The workspace autoloader is registered with prepend=false so it does NOT
     * override classes already provided by the project's autoloader. This
     * prevents stale transitive copies of php-agents (or any shared dependency)
     * in workspace/vendor/ from shadowing the project's current version.
     *
     * Returns true if the autoloader was loaded, false if not available.
     */
    public function loadAutoloader(): bool
    {
        $autoloader = PathHelper::trimTrailingSlash($this->workspacePath) . '/vendor/autoload.php';

        if (!file_exists($autoloader)) {
            return false;
        }

        // Load and obtain the ClassLoader instance
        $loader = require $autoloader;

        // If Composer returned a ClassLoader, un-register its default (prepended)
        // registration and re-register with prepend=false so project classes win.
        if ($loader instanceof \Composer\Autoload\ClassLoader) {
            $loader->unregister();
            $loader->register(false);
        }

        return true;
    }
}
