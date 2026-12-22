"""Measure process launch to the first REPL prompt, including PHP startup."""

import os
from pathlib import Path
from statistics import median
from subprocess import PIPE, Popen
from tempfile import TemporaryDirectory
from time import monotonic


def first_prompt(directory):
    command = [
        "bin/coqui-console", "run", "--config", str(directory / "openclaw.json"),
        "--workspace", str(directory / "workspace"), "--workdir", str(directory), "--no-ansi",
    ]
    start = monotonic()
    with Popen(command, stdin=PIPE, stdout=PIPE, env={**os.environ, "HOME": str(directory)}) as process:
        try:
            output = bytearray()
            while not output.endswith(b"You:"):
                char = process.stdout.read(1)
                if not char:
                    raise RuntimeError(f"Exited before prompt: {output!r}")
                output.extend(char)
            return round((monotonic() - start) * 1000, 2)
        finally:
            process.terminate()


if __name__ == "__main__":
    with TemporaryDirectory() as temp:
        root = Path(temp)
        (root / "openclaw.json").write_text('{"agents":{"defaults":{"model":{"primary":"ollama/qwen3:latest"}}}}')
        first_prompt(root)  # Warm the workspace once, including on older builds.
        samples = [first_prompt(root) for _ in range(11)]
        print("Milliseconds:", samples)
        print("Median:", median(samples))
