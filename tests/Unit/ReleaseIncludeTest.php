<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A release ZIP holds only the paths listed in .releaseinclude.
 */
#[CoversNothing]
class ReleaseIncludeTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../';

    /** @return list<string> */
    private function listedPaths(): array
    {
        $lines = file(self::ROOT . '.releaseinclude', FILE_IGNORE_NEW_LINES) ?: [];

        return array_values(array_filter(
            array_map('trim', $lines),
            fn(string $line) => $line !== '' && !str_starts_with($line, '#')
        ));
    }

    #[Test]
    public function everyListedPathExists(): void
    {
        foreach ($this->listedPaths() as $path) {
            $this->assertFileExists(self::ROOT . rtrim($path, '/'), $path);
        }
    }

    #[Test]
    public function everyRuntimeDirectoryIsListed(): void
    {
        $paths = $this->listedPaths();
        foreach (['controllers/', 'lib/'] as $dir) {
            $this->assertContains($dir, $paths);
        }
    }
}
