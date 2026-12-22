---
title: Commands
description: "Terminal, one-shot prompts, sessions and background agents"
---

# Commands

Run `bin/coqui` for the REPL. `run` and `--repl-only` are accepted as the first argument. Use `--help` for Symfony's console options and `--version` for the build version. Untagged source checkouts report `dev` unless a version is supplied.

| Command or flag | Effect |
| --- | --- |
| `/help`, `/tools` | List commands or inspect the current tool names and descriptions. Listing tools initializes enabled extensions. |
| `/sessions` | Show the 20 most recently updated local sessions, their models and timestamps. |
| `/jobs` | Show child turn IDs, status and results for this conversation. |
| `/new` | Start a fresh conversation with the same model on the next prompt. |
| `/quit`, `/exit`, EOF | End the REPL. |
| `-p TEXT`, `--prompt TEXT` | Send one nonempty prompt, print the result and exit. `--no-terminal` requires this option. |
| `-f json`, `--format json` | Emit one JSON object with `session`, `model` and `content` on one-shot success. Default is `text`. Check exit status before parsing. |
| `-s ID`, `--session ID` | Resume in the same workspace using the saved model. A missing ID fails. `--new` is the default and conflicts with `--session`. |
| `-m PROVIDER/MODEL`, `--model PROVIDER/MODEL` | Select a model for a new conversation. |
| `--workdir DIR`, `-c FILE`, `--config FILE`, `--workspace DIR` | Select [configuration and workspace](CONFIGURATION.md). |
| `--sandbox` | Force [read-only operation](TOOLKITS.md#request-a-sandbox) for this REPL or one-shot invocation. Pass again when resuming a session. |
| `bin/coqui api` | Start the [local HTTP API](API.md). Requires `COQUI_API_KEY`. |

## Background agents

Ask “Delegate a summary of the README to a background agent and let me keep talking.” After the parent replies, send another prompt while the child works. Use `/jobs` or ask the parent to check the result. A child receives its own task, the same model and read-only workspace tools. Each call uses provider capacity. Child sessions cannot be resumed directly or delegate again.

There is no always-running worker service. The launcher needs `/bin/sh` and PHP process functions. Jobs can continue after the terminal exits while the host remains running. Return with `-s` and the parent session ID to check the result.
