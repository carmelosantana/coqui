---
title: Tools and toolkits
description: "Host access, PHP and shell, optional isolation and package credentials"
---

# Tools and toolkits

Use `/tools` to see the current definitions. The default set includes `read_file`, `list_dir`, `search_files`, `file_info`, `write_file`, `replace_in_file`, `delete_file`, `exec`, `spawn_agent` and `agent_status`. The native php-agents loop adds a completion tool. Coqui sends no system prompt, toolkit guidelines, memory snippets or persona text at startup.

## Choose capabilities

Set these booleans under `tools` in [configuration](CONFIGURATION.md). `background`, `write` and `shell` default to true. Start a new Codex session after changing definitions.

| Setting | What it enables |
| --- | --- |
| `background` | A parent can start a read-only child using the same provider and inspect its result. See [background agents](COMMANDS.md#background-agents). |
| `write` | `write_file`, `replace_in_file` and `delete_file` |
| `extendedEdits` | With `write`, adds multi-file edits, transactional editing and history. |
| `shell` | One `exec` tool for PHP and shell. It can change files even with `write` off. |
| `sandbox` | Force read-only operation across the configured CLI and HTTP server. |
| `memory` | [Automatic memory](../src/Toolkit/AutomaticMemoryToolkit.php) records references to completed main-session turns while enabled. `memory_search` returns up to five matching excerpts across the workspace. |
| `personas` | [Persona lookup](../src/Toolkit/PersonaToolkit.php) lists names and reads a requested `personas/NAME/soul.md` file up to 32 KiB. |
| `packages`, `mcp` | Load trusted extensions as described below. |

## Run PHP and shell commands

By default, main sessions run with your account's filesystem and command access. The workspace sets the starting directory. Absolute paths, parent directories and shell redirections work outside it. Tools execute without confirmation or audit logging. The catastrophic command check can catch recognizable accidents. It cannot evaluate everything a script will do.

The model calls `exec` with a `command` and optional `language`, `cwd`, `timeout` in seconds (default 30) and `sandbox`. Shell is the default language. For example, these two calls run a test and inspect a PHP file.

```json
{"command":"vendor/bin/pest --compact"}
```

```json
{"language":"php","command":"$config = require 'config.php'; echo count($config);"}
```

PHP source travels on stdin to a fresh PHP process. Omit the opening tag. Each call loads edited files again. Variables and classes disappear at exit. Changes to toolkit classes loaded inside the REPL still require a restart. Both languages return `exit_code`, `stdout` and `stderr` after normal process termination.

## Request a sandbox

Ask the agent to sandbox a command and it can set `sandbox: true` on that call. This relies on the model choosing the option. Other calls retain host access. Use `bin/coqui --sandbox` to enforce the choice for the whole invocation, including a resumed session, or set `tools.sandbox` for repeated use.

Forced mode removes file edits, package tools and MCP. Direct file tools stay within the workspace and configured mounts. Background children always receive only read-only file tools. Coqui still writes local chat state.

Sandboxed PHP and shell use [Codex CLI](https://developers.openai.com/codex/cli/reference/#codex-sandbox) with the [`:read-only` profile](https://developers.openai.com/codex/permissions/), even with a different model provider. If the helper fails, the call fails. Read-only execution can still read host files. For confidentiality, use an account or environment that cannot access the sensitive data.

Coqui requests the matching host or read-only mode from Codex, disables its native shell, hooks, apps and plugins, and supplies no execution environments. Vendor features and history remain under Codex control.

## Package credentials

Trusted Composer packages can declare `extra.php-agents.credentials` as a map of environment names to descriptions or objects with `description` and `optional`. Configure values locally. Missing required values block that package call and report the missing names. A workspace `.env` entry takes precedence over a process environment value. Only declared entries are loaded around construction and execution. Changes refresh cached package clients on the next call.

The wrapper redacts literal declared values from result text. The shell also filters common credential variable names. Neither protects against arbitrary code running as your account, transformed values, or direct file reads. Keep secrets out of chat.

## Memory and personas

For example, set `{"tools":{"memory":true,"personas":true}}`. Complete a conversation about a preferred formatter. In a new conversation ask “Search memory for formatter.” Turning memory off stops capture and removes the search tool. Previous references remain in `data/chat.db` and become searchable when re-enabled. The toolkit never backfills earlier conversations or runs a summarization model.

Save style guidance in `personas/editor/soul.md` in the workspace, then ask “Use the editor persona to revise this draft.” The file arrives as a tool result. It never selects a model or changes the system prompt. Child agents receive only read tools. Workspace files, including persona files, may still be readable with those tools.

## Extend the harness

- Add a php-agents `ToolkitInterface` instance in [BootManager](../src/Config/BootManager.php). Give each tool a unique name, description, parameters and callback. Names `done`, `spawn_agent` and `agent_status` are reserved. Keep usage guidance in the definitions.
- For `tools.packages`, register trusted classes in the workspace's `toolkits.json`, for example `{"acme/notes":["Acme\\Notes\\NotesToolkit"]}`. Coqui loads the workspace Composer autoloader and registry on demand. Construction supports `fromCoquiContext`, `fromEnv`, a no-argument constructor or a workspace path. Legacy `stub` and `disabled` visibility entries hide tools.
- For `tools.mcp`, add a workspace `mcp.json` such as `{"mcpServers":{"notes":{"command":"/absolute/path/to/notes-server","args":[]}}}`. Servers start during tool loading. `agents.defaults.mcp.allowedStdioCommands` and `deniedStdioCommands` take arrays of exact command and argument lists. Deny rules take precedence. The current client uses the 2025-11-25 handshake. See the [protocol research](research/mcp-acp.md).
