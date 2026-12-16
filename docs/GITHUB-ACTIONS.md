---
title: GitHub Actions
description: "CI gates, source releases and container smoke checks"
---

# GitHub Actions

- [CI](../.github/workflows/ci.yml) runs Pest and PHPStan on PHP 8.4 and 8.5, creates a coverage report and checks the remaining shell scripts. Live subscription tests stay off in CI.
- [Release](../.github/workflows/release.yml) tests version tags, exports the tracked tree, generates the documentation index, installs locked production dependencies and publishes archives.
- [Docker](../.github/workflows/docker.yml) checks the image's extensions and terminal startup on pull requests and builds published images on supported push events. The image has no bundled Codex CLI or login. Use an explicit model, for example `docker compose run --rm coqui -m ollama/qwen3:latest` with Ollama available on the host.
