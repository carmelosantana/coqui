---
title: MCP and ACP for Coqui
description: "Stable protocol boundaries and a subscription-first REPL integration without CAP"
---

# MCP and ACP for Coqui

**Recommendation as of 2026-12-16.** Make Coqui the Agent Client Protocol (ACP) client and let a signed-in external agent run the conversation. Use Model Context Protocol (MCP) for tools. Start with local stdio and keep both paths independent of Coqui Agent Protocol (CAP).

The current [Codex adapter](../../src/Provider/CodexSession.php) uses [app-server dynamic tools](https://developers.openai.com/codex/app-server/#dynamic-tool-calls-experimental), an experimental vendor API. It checks for [ChatGPT sign-in](https://developers.openai.com/codex/auth/) before sending a turn. This gives Coqui a direct way to approve and audit calls without an MCP bridge. ACP remains a proposal for other agents.

## Stable boundaries

- **MCP [2026-07-28 is current](https://modelcontextprotocol.io/docs/2026-07-28/learn/versioning).** The [next revision](https://blog.modelcontextprotocol.io/posts/mcp-release-cycle/) is targeted for March 2027. Modern requests carry `io.modelcontextprotocol/protocolVersion` and `io.modelcontextprotocol/clientCapabilities` in [`params._meta`](https://modelcontextprotocol.io/specification/2026-07-28/basic). [Coqui’s client](../../src/Mcp/McpClient.php) sends the legacy `2025-11-25` handshake. Supporting both requires more than changing the date. The [stdio compatibility procedure](https://modelcontextprotocol.io/specification/2026-07-28/basic/transports/stdio) probes with `server/discover`, negotiates recognized version errors and falls back to `initialize` on other errors or timeout.
- **ACP [v1 is current, v2 is preview](https://agentclientprotocol.com/protocol/v1/overview).** [Session setup](https://agentclientprotocol.com/protocol/v1/session-setup) accepts `mcpServers` connection details. Agents must support stdio MCP servers. HTTP is optional. Sending MCP requests directly over the ACP connection via `mcp/message` remains a [draft](https://agentclientprotocol.com/rfds/mcp-over-acp).

## Tools without a system prompt

[MCP tools](https://modelcontextprotocol.io/specification/2026-07-28/server/tools) travel as data. `tools/list` returns `name`, JSON Schema `inputSchema` and optional fields including `description` and `outputSchema`. `tools/call` takes a name and arguments. Preserve `content`, `structuredContent` and the distinction between `isError` and JSON-RPC errors. [Prompt templates](https://modelcontextprotocol.io/specification/2026-07-28/server/prompts) are separate.

In ACP, omit the optional, [capability-gated `systemPrompt`](https://agentclientprotocol.com/protocol/v1/session-setup#system-prompt) to leave the agent’s own instructions intact. [Tool call updates](https://agentclientprotocol.com/protocol/v1/tool-calls) report execution. They do not register tools.

## Future ACP adapter

1. **Delegate one REPL turn.** Add a provider option in [AgentRunner](../../src/Agent/AgentRunner.php) alongside the Codex app server. Launch the agent over [stdio](https://agentclientprotocol.com/protocol/v1/transports), [initialize](https://agentclientprotocol.com/protocol/v1/initialization), map each local session to one `session/new` result and reuse it. Send `session/prompt`, stream `session/update`, handle `session/request_permission`, and map cancellation to `session/cancel`. Await the [final stop reason](https://agentclientprotocol.com/protocol/v1/prompt-turn). Permission requests are optional, so require independent controls on the agent’s own tools.
2. **Keep login with the agent.** Follow its [advertised authentication flow](https://agentclientprotocol.com/protocol/v1/authentication). One candidate is [`copilot --acp --stdio`, currently in public preview](https://docs.github.com/en/copilot/reference/copilot-cli-reference/acp-server), using [Copilot CLI login and plan access](https://docs.github.com/en/copilot/how-tos/copilot-cli/set-up-copilot-cli/authenticate-copilot-cli). Avoid silently switching to metered API keys.
3. **Add Coqui tools only when needed.** Start with [`mcpServers: []`](https://agentclientprotocol.com/protocol/v1/session-setup). Later expose selected tools through a local stdio MCP server with policy checks, approvals and audit at execution. Use [the same tool definitions](../../src/Config/BootManager.php) as the native runner. Keep [server guidelines](../../src/Mcp/McpServerToolkit.php) out of the delegated prompt. Upgrade Coqui’s [existing MCP client](../../src/Mcp/McpClient.php) independently.
