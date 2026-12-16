---
title: What belongs in Coqui
description: "Core feature choices, tradeoffs and migration from the service-based runtime"
---

# What belongs in Coqui

Coqui runs one conversation at a time per session. The REPL, headless command and [local HTTP API](API.md) share the same runner and SQLite store. Starting a terminal launches no server, provider or worker.

| Decision | Reason and consequence |
| --- | --- |
| Keep REPL and one-shot JSON | Scripts can use exit status and a local session ID. Both entry points work independently of the server. |
| Lead with ChatGPT via Codex | The signed-in CLI owns authentication and thread history. Coqui sends conversation and tool definitions. Codex controls vendor instructions and native capabilities. |
| Keep explicit local and API models | The php-agents loop works without Codex. Long native sessions replay completed text and can reach the provider's context limit. There is no billing fallback or automatic summarizer. |
| Keep optional HTTP | Clients can reconnect, inspect turns and retry a send by ID. [T3 Code’s design](research/t3-code-api.md) informed these choices. |
| Keep background delegation | A child uses a short-lived process, fresh session and read-only tools. The parent can keep talking. The user or agent checks results as needed. |
| Offer automatic memory and personas as [optional toolkits](TOOLKITS.md) | Enable each independently. Neither injects instructions or calls a second model to summarize history. |
| Run main sessions with user access | The workspace is a starting directory. File edits and a single PHP and shell tool are on by default. Use `--sandbox` for read-only operation. See [the research](research/code-tools.md). |
| Retire approval prompts and audit logging | Keep credential handling inside trusted connectors and a last check for recognizable catastrophic commands. Neither isolates the agent from the account. |
| Retire schedules, loops, projects, artifacts, service management and prompt injection | Users can invoke the one-shot command from their own schedulers and choose workspace directories directly. |
| Retire CAP conformance | Coqui defines its own contracts. [MCP and ACP](research/mcp-acp.md) address different integration needs. ACP is research only. |

## Migration

1. Stop old services and back up your workspace before switching. Keep the old checkout for legacy workflows. The new API has a smaller set of routes and response shapes.
2. Run `composer install` and try a fresh `--workspace`. Coqui leaves `data/coqui.db` alone. The earlier terminal-only `data/chat.db` upgrades on first use. Completed turns and thread IDs survive, outstanding turns become failed and historical audit rows stay in place. Avoid sharing this database with older binaries.
3. Check the banner. A previous `openclaw.json` can still select an API model. Use `-m codex/default` to select a subscription for a new terminal session. Export credentials in the process environment for explicit API models.
4. Review [commands](COMMANDS.md) and [tool settings](TOOLKITS.md). Remove `--auto-approve` from scripts. The old shell allowlist and write filters are gone. Review API clients, mounts and credentials before starting a host session. Start a new Codex session to pick up new tool definitions. Historical plans under `docs/superpowers` describe previous revisions.
