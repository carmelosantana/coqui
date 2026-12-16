# Coqui

Coqui is a small PHP agent harness for the terminal. Start a conversation, give the model tools, and keep the session in a local SQLite database. Coqui supplies no system prompt.

**Default access is your OS account.** The agent can edit files outside the workspace and run PHP and shell commands without confirmation or audit logging. Use `bin/coqui --sandbox` for [read-only execution](docs/TOOLKITS.md#request-a-sandbox).

## Start with a ChatGPT subscription

Use PHP 8.4+, mbstring, PDO SQLite, Composer and the [Codex CLI](https://developers.openai.com/codex/auth/). Choose ChatGPT when signing in. Run these commands from the checkout.

```sh
composer install
codex login
bin/coqui
```

Try `/tools`, then ask “What files are here?” The default workspace is `~/.coqui/.workspace`. Use `--workspace PATH` to select another trusted directory.

```sh
bin/coqui -p 'List the files here' -f json
bin/coqui --session SESSION_ID
bin/coqui --model ollama/qwen3:latest
```

The last example needs a local Ollama server with that model. Configured models take precedence over the Codex default. Coqui never switches from a failed subscription request to a paid API key.

## What changed

Ask Coqui to delegate a read-only task and keep chatting. Use `/jobs` to see results. Frontends can start a separate [local HTTP server](docs/API.md) with `bin/coqui api`.

Review the [feature decisions and migration notes](docs/FEATURES.md) before switching an existing installation.

- [Commands](docs/COMMANDS.md) and [configuration](docs/CONFIGURATION.md)
- [PHP, shell and toolkits](docs/TOOLKITS.md) and [code tool research](docs/research/code-tools.md)
- [MCP and ACP research](docs/research/mcp-acp.md) and [T3 Code’s frontend API](docs/research/t3-code-api.md)
- [Testing and benchmarks](docs/TESTING.md) and [contributing](AGENTS.md)
