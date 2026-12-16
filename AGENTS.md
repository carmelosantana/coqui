# Coqui Contributor Guide

Coqui is a terminal-first PHP agent harness. Keep launch fast, provider selection explicit and the tool surface small. The [feature decisions](docs/FEATURES.md) explain the current scope. Historical plans in `docs/superpowers` are background material.

## Start here

- [README](README.md), [commands](docs/COMMANDS.md), [configuration](docs/CONFIGURATION.md) and [toolkits](docs/TOOLKITS.md) describe the public contract.
- [RunCommand](src/Command/RunCommand.php) handles the REPL and one-shot requests. [BootManager](src/Config/BootManager.php) opens the workspace and loads tools on demand. Keep provider processes, discovery, database creation and network work off the fresh terminal startup path.
- [AgentRunner](src/Agent/AgentRunner.php) selects [CodexSession](src/Provider/CodexSession.php) or the native php-agents loop. Keep login with the provider. Never silently switch a subscription request to API billing.
- Send tool definitions and conversation only. [ToolOnlyProvider](src/Provider/ToolOnlyProvider.php) removes the system message inserted by php-agents. Test the actual provider boundary. Avoid injecting roles, memory, toolkit guidelines or hidden user messages.
- [SessionStorage](src/Storage/SessionStorage.php) owns local sessions, turn status and retry IDs. Preserve earlier chat history and leave legacy databases intact.
- Keep the [HTTP API](docs/API.md) optional. [TurnWorker](src/Agent/TurnWorker.php) runs accepted turns and read-only children. Serialize turns per session. A child must never block a new parent turn or spawn more children.
- Main sessions run as the current OS user by default. Keep PHP and shell under one `exec` definition, with no approvals or tool audit. Keep credential wrappers. Pass commands through without command-pattern filtering. Never retry a sandbox request on the host. Automatic memory, personas and extensions remain opt-in.

## Development

Use PHP 8.4 with strict types, four spaces, one class per file, final by default and constructor injection. Prefer built-ins or existing utilities. Composer is the package manager. Keep dependencies focused and use caret constraints.

Write a failing behavior test first. Run focused checks, then follow [testing](docs/TESTING.md) and the [CI reference](docs/GITHUB-ACTIONS.md). Live subscription tests are opt-in. Target Linux, macOS and WSL2. Distinguish verified platform behavior from intended support.

Verify public behavior against source before updating the nearest canonical doc. Keep the README short. Update this guide when contributor workflow changes. Avoid duplicating reference material.

## Generated documentation index

Never edit or commit `config/documentation.json`. The [generator](scripts/generate-documentation-index.php) indexes README, AGENTS and top-level `docs/*.md`. Give each new top-level doc YAML frontmatter with a title matching its H1 and a short description. Double-quote descriptions containing a colon. Run `composer regen-docs` after changing headings or metadata.
