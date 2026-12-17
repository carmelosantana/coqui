<?php

declare(strict_types=1);

use CoquiBot\Coqui\Config\DocumentationIndex;

$projectRoot = dirname(__DIR__, 3);

it('indexes every docs/*.md that exists on disk', function () use ($projectRoot) {
    $onDisk = array_map(
        fn (string $path): string => 'docs/' . basename($path),
        glob($projectRoot . '/docs/*.md') ?: [],
    );
    sort($onDisk);

    $indexed = array_values(array_filter(
        array_column((new DocumentationIndex($projectRoot))->build()['files'], 'path'),
        fn (string $path): bool => str_starts_with($path, 'docs/'),
    ));
    sort($indexed);

    expect($indexed)->toBe($onDisk)->toContain('docs/COMMANDS.md');
});

it('includes README.md and AGENTS.md', function () use ($projectRoot) {
    $indexed = array_column((new DocumentationIndex($projectRoot))->build()['files'], 'path');

    expect($indexed)->toContain('README.md')->toContain('AGENTS.md');
});

it('gives every indexed doc a non-empty title and description', function () use ($projectRoot) {
    foreach ((new DocumentationIndex($projectRoot))->build()['files'] as $file) {
        expect($file['title'])->not->toBe('', "{$file['path']} has no title")
            ->and($file['description'])->not->toBe('', "{$file['path']} has no description");
    }
});

it('gives every docs/*.md frontmatter-sourced metadata', function () use ($projectRoot) {
    foreach (glob($projectRoot . '/docs/*.md') ?: [] as $path) {
        $content = file_get_contents($path);

        // Compare the first line, not a raw "---\n" prefix: the repo sets no
        // .gitattributes eol, so a Windows checkout yields CRLF and a literal
        // prefix match fails there while passing everywhere else.
        $firstLine = rtrim(strtok($content, "\n"), "\r");

        expect($firstLine)->toBe('---', basename($path) . ' is missing frontmatter');
    }
});
