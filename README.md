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

This is a breaking redesign. The terminal and single-prompt command are the two entry points. The HTTP server, workers and prompt-based features are retired. Old workspace databases remain in place. See the [feature decisions and migration notes](docs/FEATURES.md) before switching an existing installation.

- [Commands](docs/COMMANDS.md) and [configuration](docs/CONFIGURATION.md)
- [Tools and approval policy](docs/TOOLKITS.md)
- [MCP and ACP research](docs/research/mcp-acp.md)
- [Testing and benchmarks](docs/TESTING.md) and [contributing](AGENTS.md)
