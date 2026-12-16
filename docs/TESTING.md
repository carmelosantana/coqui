---
title: Testing
description: "Offline tests, live subscription smoke test and startup measurement"
---

# Testing

Run from the checkout with dev dependencies installed.

```sh
composer test -- --compact
composer analyse
shellcheck scripts/build.sh scripts/ci-test.sh
```

The default suite runs offline. [Host tool tests](../tests/Integration/HostToolsTest.php) exercise PHP reloads, host paths and a fake sandbox that fails. [Package tests](../tests/Unit/Config/ToolkitDiscoveryTest.php) check missing credentials, redaction and rotation. [RootsTest](../tests/Integration/RootsTest.php) uses a fake Codex process for account checks, schema transfer, tool results, thread resume and concurrent child sessions. [API tests](../tests/Integration/ApiTest.php) start a loopback server and exercise retries, polling and sign-in failure. [Toolkit tests](../tests/Integration/OptionalToolkitsTest.php) exercise opt-in memory and personas. [ToolOnlyTest](../tests/Integration/ToolOnlyTest.php) inspects messages at the native provider boundary.

## Live ChatGPT smoke test

Sign into the Codex CLI with ChatGPT and confirm with `codex login status`. The following opt-in command consumes subscription usage. It sends a prompt about a random temporary file and checks the exact response. The test removes the temporary workspace. Codex may retain the thread.

```sh
COQUI_LIVE_CODEX=1 vendor/bin/pest tests/Integration/RootsTest.php --compact
```

## Startup

```sh
python3 scripts/benchmark-startup.py
find src -name '*.php' -exec cat {} + | wc -l
```

The optional benchmark uses Python's standard library. It primes a temporary workspace, then measures 11 fresh PHP processes from launch to the first `You:` prompt. Use the same script, machine and PHP configuration for comparisons. This excludes model latency and first-use initialization. The integration suite also enforces a production PHP ceiling of 44,152 lines, half of the 88,305 lines at revision `79d87b3`. Tests, docs and dependencies are outside that measure.
