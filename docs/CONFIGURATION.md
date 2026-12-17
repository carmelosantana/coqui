---
title: Configuration
description: "Choose a model, workspace, mounts and optional extensions"
---

# Configuration

Coqui reads an explicit `--config` file or `openclaw.json` in `--workdir` (default current directory). A missing implicit file is fine. Use trusted configuration only. This example shows the defaults for a fresh chat.

```json
{
  "agents": {
    "defaults": {
      "model": {"primary": "codex/default"},
      "workspace": "~/.coqui/.workspace"
    }
  },
  "tools": {
    "background": true,
    "write": true,
    "shell": true,
    "sandbox": false,
    "extendedEdits": false,
    "memory": false,
    "personas": false,
    "mcp": false,
    "packages": false
  }
}
```

- `--model` overrides the primary. `codex/default` lets Codex choose its model. `codex/MODEL` selects a specific model. The CLI must support [app-server dynamic tools](https://developers.openai.com/codex/app-server/). Tested with Codex 0.178.0. Coqui checks for a ChatGPT account before each prompt. The provider controls plan limits, credits, its own instructions and account settings.
- `codex-cli/default` selects the php-agents adapter for a read-only, ephemeral `codex exec` process. Use `codex-cli/MODEL` to choose a model. Coqui checks `codex login status` for ChatGPT first and excludes billing key overrides from both Codex paths. This adapter replays conversation text. Choose `codex/default` for Coqui tools, background agents and native Codex thread resume.
- Other provider/model strings use php-agents, for example `ollama/qwen3:latest` or `openai/gpt-4.1`. Use process environment variables such as `OLLAMA_HOST` or `OPENAI_API_KEY`. Provider options live under `models.providers.PROVIDER`. The existing `claude-cli` adapter is text-only and has no subscription verification. Only the Codex path enforces ChatGPT sign-in.
- The workspace resolves from `--workspace`, `COQUI_WORKSPACE`, `agents.defaults.workspace`, then the default above. Relative paths use the work directory. The workspace holds session text and optional edit backups. Protect it as private data. Export provider credentials explicitly. [Package credentials](TOOLKITS.md#package-credentials) can also come from a workspace `.env`.
- Under `agents.defaults`, `mounts` accepts entries like `{"alias":"notes","path":"/absolute/path","access":"ro"}`. Mount aliases provide navigation. A read-only mount setting cannot restrict host access. Coqui ignores the legacy `shellAllowedCommands`, `allowSudo` and `blacklist` settings. `maxIterations` controls the native loop (default 25). Codex controls its own turn limit.
- See [toolkits](TOOLKITS.md) for extension settings. Restart after changing configuration. Start a new session when changing Codex tools because Codex restores the original thread's schemas.
