---
title: Commands
description: "Terminal, one-shot prompts, sessions and approval behavior"
---

# Commands

Run `bin/coqui` for the REPL. `run` and `--repl-only` are accepted as the first argument. Use `--help` for Symfony's console options and `--version` for the build version. Untagged source checkouts report `dev` unless a version is supplied.

| Command or flag | Effect |
| --- | --- |
| `/help`, `/tools` | List commands or inspect the current tool names and descriptions. Listing tools initializes enabled extensions. |
| `/sessions` | Show the 20 most recently updated local sessions, their models and timestamps. |
| `/new` | Start a fresh conversation with the same model on the next prompt. |
| `/quit`, `/exit`, EOF | End the REPL. |
| `-p TEXT`, `--prompt TEXT` | Send one nonempty prompt, print the result and exit. `--no-terminal` requires this option. |
| `-f json`, `--format json` | Emit one JSON object with `session`, `model` and `content` on one-shot success. Default is `text`. Check exit status before parsing. |
| `-s ID`, `--session ID` | Resume in the same workspace using the saved model. A missing ID fails. `--new` is the default and conflicts with `--session`. |
| `-m PROVIDER/MODEL`, `--model PROVIDER/MODEL` | Select a model for a new conversation. |
| `--workdir DIR`, `-c FILE`, `--config FILE`, `--workspace DIR` | Select [configuration and workspace](CONFIGURATION.md). |
| `--auto-approve` | Explicitly approve gated tools, subject to the blacklist and sandbox. Use only in a trusted workspace. |

Without auto-approval, one-shot, piped and non-interactive runs deny gated calls. A model may still return an answer after denial. Use the [audit log](TOOLKITS.md) to inspect decisions.
