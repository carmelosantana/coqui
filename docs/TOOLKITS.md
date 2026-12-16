---
title: Tools and toolkits
description: "Read-only defaults, background agents, optional memory, personas, Composer extensions and MCP servers"
---

# Tools and toolkits

Use `/tools` to see the current definitions. A fresh workspace offers `read_file`, `list_dir`, `search_files`, `file_info`, `spawn_agent` and `agent_status`. The native php-agents loop adds a completion tool. Coqui sends no system prompt, toolkit guidelines, memory snippets or persona text at startup.

## Choose capabilities

Set these booleans under `tools` in [configuration](CONFIGURATION.md). Only `background` defaults to true. Start a new Codex session after changing definitions.

| Setting | What it enables |
| --- | --- |
| `background` | A parent can start a read-only child using the same provider and inspect its result. See [background agents](COMMANDS.md#background-agents). |
| `write` | `write_file`, `replace_in_file` and `delete_file` |
| `extendedEdits` | With `write`, adds multi-file edits, transactional editing and history. |
| `shell` | `exec` with the configured shell command restrictions. Shell commands may modify files even when `write` is off. |
| `memory` | [Automatic memory](../src/Toolkit/AutomaticMemoryToolkit.php) records references to completed main-session turns while enabled. `memory_search` returns up to five matching excerpts across the workspace. |
| `personas` | [Persona lookup](../src/Toolkit/PersonaToolkit.php) lists names and reads a requested `personas/NAME/soul.md` file up to 32 KiB. |
| `packages`, `mcp` | Load trusted extensions as described below. |

Enabled tools execute without confirmation or a tool audit log. Filesystem restrictions, shell command filters, environment scrubbing for `exec` and catastrophic command checks still apply. These checks do not provide OS isolation. Treat workspaces, mounts, configurations and extensions as trusted. Coqui requests a read-only Codex sandbox, disables its shell tool, hooks, apps and plugins, and supplies no execution environments. Vendor features and history remain under Codex control.

## Memory and personas

For example, set `{"tools":{"memory":true,"personas":true}}`. Complete a conversation about a preferred formatter. In a new conversation ask “Search memory for formatter.” Turning memory off stops capture and removes the search tool. Previous references remain in `data/chat.db` and become searchable when re-enabled. The toolkit never backfills earlier conversations or runs a summarization model.

Save style guidance in `personas/editor/soul.md` in the workspace, then ask “Use the editor persona to revise this draft.” The file arrives as a tool result. It never selects a model or changes the system prompt. Child agents receive only read tools. Workspace files, including persona files, may still be readable with those tools.

## Extend the harness

- Add a php-agents `ToolkitInterface` instance in [BootManager](../src/Config/BootManager.php). Give each tool a unique name, description, parameters and callback. Names `done`, `spawn_agent` and `agent_status` are reserved. Keep usage guidance in the definitions.
- For `tools.packages`, register trusted classes in the workspace's `toolkits.json`, for example `{"acme/notes":["Acme\\Notes\\NotesToolkit"]}`. Coqui loads the workspace Composer autoloader and registry on demand. Construction supports `fromCoquiContext`, `fromEnv`, a no-argument constructor or a workspace path. Packages manage their own credentials. Legacy `stub` and `disabled` visibility entries hide tools.
- For `tools.mcp`, add a workspace `mcp.json` such as `{"mcpServers":{"notes":{"command":"/absolute/path/to/notes-server","args":[]}}}`. Servers start during tool loading. `agents.defaults.mcp.allowedStdioCommands` and `deniedStdioCommands` take arrays of exact command and argument lists. Deny rules take precedence. The current client uses the 2025-11-25 handshake. See the [protocol research](research/mcp-acp.md).
