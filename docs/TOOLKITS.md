---
title: Tools and toolkits
description: "Default tool schemas, approvals, audit, Composer extensions and local MCP servers"
---

# Tools and toolkits

Use `/tools` to see what Coqui offers in the current workspace. The default definitions are `read_file`, `list_dir`, `search_files`, `file_info`, `write_file`, `replace_in_file`, `delete_file` and `exec`. The native php-agents loop adds its own completion tool. Coqui does not inject toolkit guidelines, server instructions or a system message.

## Approvals and audit

The four read tools run without confirmation. Coqui gates every other tool, including extensions. Automatic approval still checks the catastrophic blacklist. Shell command filters, environment scrubbing, write restrictions and filesystem workspace checks remain active. These application checks do not provide OS isolation. Only enable trusted executables and packages.

Coqui requests a read-only Codex sandbox, disables its shell tool, hooks, apps and plugins, and supplies no execution environments. The audit log covers Coqui tool calls. Vendor-side capabilities, configuration and history remain under Codex control. Review your CLI configuration before using a sensitive workspace.

Inspect decisions with SQLite in the workspace.

```sql
SELECT created_at, tool_name, action, reason
FROM audit_log ORDER BY rowid DESC LIMIT 20;
```

The audit writer redacts recognized secrets. Prompts, answers and files can still contain sensitive text.

## Extend the harness

- Set `tools.extendedEdits` to `true` to expose the full filesystem toolkit including multi-file edits, transactional editing and history.
- For local development, add a php-agents `ToolkitInterface` instance to the list in [BootManager](../src/Config/BootManager.php). Each tool needs a unique name, description, parameters and callback. Name collisions and `done` are rejected. Keep usage guidance in the definitions.
- To load installed packages, set `tools.packages` to `true`. Register trusted autoloadable classes in the workspace's `toolkits.json`, for example `{"acme/notes":["Acme\\Notes\\NotesToolkit"]}`. Coqui loads the workspace Composer autoloader and reads the registry on demand. Construction supports `fromCoquiContext`, `fromEnv`, a no-argument constructor or a workspace path. Package credentials declared in `extra.php-agents.credentials` are checked. Legacy `stub` and `disabled` visibility entries hide tools.
- To load local MCP servers, set `tools.mcp` to `true` and add a workspace `mcp.json` such as `{"mcpServers":{"notes":{"command":"/absolute/path/to/notes-server","args":[]}}}`. Only enable trusted commands. Server startup happens during tool loading, before call approvals. `agents.defaults.mcp.allowedStdioCommands` and `deniedStdioCommands` take arrays of exact command and argument lists. Deny rules take precedence. The current client uses the 2025-11-25 handshake. See the [protocol research](research/mcp-acp.md).
