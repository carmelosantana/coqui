---
title: What belongs in Coqui
description: "Core feature choices, tradeoffs and migration from the service-based runtime"
---

# What belongs in Coqui

A core feature should help a person start, steer, inspect or resume a terminal conversation. A capability that needs a daemon, its own workflow or a block of model instructions needs a separate justification.

| Decision | Reason and consequence |
| --- | --- |
| Keep the REPL and one-shot JSON | Both run the same turn. Scripts can use exit status and a local session ID. |
| Default to Codex with ChatGPT login | The signed-in CLI owns authentication and history. Its experimental app-server tool interface lets Coqui enforce its own policy for Coqui tools. Codex still controls vendor instructions and native capabilities. |
| Keep explicit local and API models | The php-agents loop can run without Codex. There is no automatic fallback, title job, background model call or summarizer. Long native sessions replay completed user and assistant text and can reach the provider's context limit. |
| Keep eight default tools | Files and shell cover a basic coding session. Extra edits, trusted packages and MCP are opt-in. See [tool configuration](TOOLKITS.md). |
| Retire HTTP, workers, tasks, schedules, notifications, loops and agent groups | No process manager or web listener starts with the terminal. External schedulers can invoke the one-shot command. HTTP clients require the previous release. |
| Retire roles, personas, soul files, skills injection, memory recall, projects, artifacts, delegated agents, vision and runtime package management | The model receives conversation and tool schemas. Users choose a workspace, pass their own instructions as input and install their own extensions. |
| Retire CAP conformance | Coqui defines its own CLI and storage contracts. [MCP and ACP](research/mcp-acp.md) address different integration needs. ACP is research only. |

## Migration

1. Stop services using the previous launcher before switching. Keep the old checkout and its workspace for historical sessions and workflows.
2. Run `composer install` in this checkout. Use a fresh `--workspace` for a trial. Coqui uses `data/chat.db` and leaves the old `data/coqui.db` alone. Legacy sessions cannot be resumed here. Existing workspace files and mounts may still be accessible to tools.
3. Check the selected model in the banner. A previous `openclaw.json` can still select an API model. Set `-m codex/default` to choose the subscription path. Export API credentials in the process environment for explicit API models.
4. Review [commands](COMMANDS.md) and opt in to trusted extensions individually. Replace calls to retired services before switching scripts. Historical plans under `docs/superpowers` describe previous revisions.
