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

    /**
     * The smoke test installs the whole working tree; a new PHP file next to
     * plugin.php that the list misses would work there and be missing from
     * the release
     */
    #[Test]
    public function everyPhpFileInTheRootIsListed(): void
    {
        $paths = $this->listedPaths();
        $files = glob(self::ROOT . '*.php') ?: [];
        $this->assertNotEmpty($files);
        foreach ($files as $file) {
            $this->assertContains(basename($file), $paths);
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
