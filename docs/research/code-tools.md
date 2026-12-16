---
title: Code execution and tool selection in Coqui
description: "Evidence for direct calls, deferred discovery and code execution, with PHP reload and isolation tradeoffs"
---

# Code execution and tool selection in Coqui

**Coqui decision as of 2026-12-16.** Keep [direct file and background tools](../TOOLKITS.md) and one `exec` tool with PHP and shell modes. Main sessions default to host access. If extension schemas crowd the context, expose search and load matching schemas on demand. If intermediate results dominate, test a PHP worker that filters them before returning an answer.

## What smaller toolsets buy

**Microsoft Freehand** is [Microsoft’s single-`bash` harness](https://github.com/microsoft/FreeHand). Even [MCP discovery and calls](https://github.com/microsoft/FreeHand/blob/main/docs/usage.md#mcp-servers) go through a CLI. In [the authors’ Terminal-Bench 4 experiment, tables 6–7](https://arxiv.org/html/2612.02442v1#A5), GPT-6-astra averaged 57.1% at $3.12 per task with Freehand and 54.6% at $4.78 with the Codex prompt and 22 tools inside Freehand. The experiment changed the prompt and tools together. All three lower-tier models scored higher with their first-party harnesses. A universal advantage for one tool remains unproven.

**Claude Code** retains [`Read`, `Edit` and `Bash`](https://code.claude.com/docs/en/tools-reference). On Linux, macOS and WSL, [default file searches use Bash](https://code.claude.com/docs/en/tools-reference#glob-tool-behavior). [MCP tool search](https://code.claude.com/docs/en/mcp) can defer definitions until needed. Coqui should preserve direct search so [read-only children](../../src/Config/BootManager.php) can search without shell access.

**Programmatic calls** reduce a different cost. In [Anthropic’s API](https://platform.claude.com/docs/en/agents-and-tools/tool-use/programmatic-tool-calling), generated Python calls client tools and processes intermediate results outside model context. [Anthropic’s evaluations](https://platform.claude.com/docs/en/agents-and-tools/tool-use/programmatic-tool-calling#token-efficiency) found roughly 38% fewer billed input tokens on a 75-tool project management benchmark, but about 8% higher cost on short sequential τ²-bench tasks. Accuracy held steady in both. [Codex’s feature registry](https://github.com/openai/codex/blob/main/codex-rs/features/src/lib.rs#L1480-L1492) marks JavaScript code mode and its tool search as under development and off by default.

## Credentials and optional isolation

[Freehand commands](https://github.com/microsoft/FreeHand/blob/main/docs/security.md) can use the operator’s credentials. Its [container example](https://github.com/microsoft/FreeHand/blob/main/docs/container.md) limits mounts but retains network access. [Claude Code’s optional Bash sandbox](https://code.claude.com/docs/en/sandboxing) covers selected commands. [Cloudflare’s MCP server](https://blog.cloudflare.com/code-mode-mcp/) exposes `search` and `execute` in isolates with no environment or default external fetch. Its scoped API client handles authentication.

For Coqui, keep login with the [provider](../../src/Provider/CodexSession.php) and service credentials with trusted connectors. Use host PHP execution only in trusted environments. Give it the same scrutiny as shell access. A [scrubbed environment](../../src/Toolkit/ShellToolkit.php) still leaves host files accessible. For untrusted code, require an isolated worker with no home mount or network and route each requested operation through the host’s existing tool permissions. If isolation is requested but unavailable, refuse the run.

## PHP reload tradeoffs

[The REPL](../../src/Command/RunCommand.php) caches tools across `/new`. [PHP 8.4 rejects class redeclaration](https://github.com/php/php-src/blob/PHP-8.4/Zend/zend_compile.c#L1242-L1252), and [CodexSession](../../src/Provider/CodexSession.php) sends schemas on thread creation only. Today, restart Coqui after changing loaded toolkit code and start a new Codex thread for schema changes.

The [PHP execution option](../../src/Toolkit/ShellToolkit.php) starts [a fresh PHP process](https://www.php.net/manual/en/function.proc-open.php) on demand. Each call pays startup but picks up edits and drops prior state. If startup dominates, [restart a warm worker on file changes](https://frankenphp.dev/docs/worker/) between calls. Compare a single file read and a batch of filtered lookups against direct calls on the same model. Measure correctness, model turns, input tokens and elapsed time.
