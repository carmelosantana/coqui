# Coqui

Coqui is a small PHP agent harness for the terminal. Start a conversation, give the model tools, and keep the session in a local SQLite database. Coqui supplies no system prompt.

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

Coqui starts with read-only file tools and background delegation. Enabled tools run without approval prompts or audit logging. Review the [feature decisions and migration notes](docs/FEATURES.md) before switching an existing installation.

- [Commands](docs/COMMANDS.md) and [configuration](docs/CONFIGURATION.md)
- [Tools, automatic memory and personas](docs/TOOLKITS.md)
- [MCP and ACP research](docs/research/mcp-acp.md) and [T3 Code’s frontend API](docs/research/t3-code-api.md)
- [Testing and benchmarks](docs/TESTING.md) and [contributing](AGENTS.md)
