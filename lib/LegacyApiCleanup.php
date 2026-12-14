<?php

/**
 * Removes what earlier versions wrote into osTicket's /api/ directory
 *
 * Those versions copied their endpoint scripts into /api/ and inserted a
 * block of rewrite rules into /api/.htaccess. Every endpoint is now a route
 * of osTicket's api dispatcher, so both are left-overs.
 *
 * Only the plugin's own content is removed: scripts with the names the
 * plugin shipped that still carry its code, and the rewrite block between
 * its marker comment and its last tickets-*.php rule. Other files and lines
 * in /api/ stay untouched. Running it again changes nothing.
 */

declare(strict_types=1);

namespace ApiEndpoints;

final class LegacyApiCleanup
{
    /**
     * Endpoint scripts that earlier versions copied into /api/
     */
    public const SCRIPTS = [
        'tickets-attachment-download.php',
        'tickets-delete.php',
        'tickets-get.php',
        'tickets-search.php',
        'tickets-stats.php',
        'tickets-statuses.php',
        'tickets-subtickets-create.php',
        'tickets-subtickets-list.php',
        'tickets-subtickets-parent.php',
        'tickets-subtickets-unlink.php',
        'tickets-update.php',
    ];

    /**
     * Code every shipped script contains, in one of two forms; a same-named
     * file with neither is not the plugin's
     *
     * Scripts since v2.0.0 call ApiBootstrap::initialize(). The scripts of
     * v1.0.0 load the plugin's controllers by path instead.
     */
    private const SCRIPT_SIGNATURE = 'ApiBootstrap::initialize()';
    private const SCRIPT_LEGACY_PATH = 'plugins/api-endpoints/';
    private const SCRIPT_LEGACY_CONTROLLER = '/ExtendedTicketApiController|SubticketApiController/';

    private const BLOCK_START = "# =============================================================================\n"
        . '# API Endpoints Plugin - Apache Rewrite Rules';

    /**
     * Lines the old block consisted of besides its rules
     */
    private const BLOCK_LINE = '/^(?:\s*|#.*)$/';

    /**
     * The rules of the old block
     */
    private const BLOCK_RULE = '/^RewriteRule \^tickets-[a-z-]+\\\\\.php\S* - \[L\]$/';

    /**
     * @param string $apiDir osTicket's api directory, with trailing slash
     */
    public function __construct(private string $apiDir)
    {
    }

    /**
     * Remove the old scripts and the old rewrite block
     *
     * @param array<string> $errors Receives a message per failure
     * @return bool True when nothing of the old deployment is left
     */
    public function run(array &$errors): bool
    {
        $scripts = $this->removeScripts($errors);
        $htaccess = $this->removeHtaccessBlock($errors);

        return $scripts && $htaccess;
    }

    /**
     * @param array<string> $errors
     */
    private function removeScripts(array &$errors): bool
    {
        $success = true;
        foreach (self::SCRIPTS as $script) {
            $file = $this->apiDir . $script;
            if (!is_file($file) || !$this->isPluginScript($file)) {
                continue;
            }
            if (!@unlink($file)) {
                $errors[] = sprintf('Could not remove the old endpoint script /api/%s', $script);
                $success = false;
            }
        }

        return $success;
    }

    private function isPluginScript(string $file): bool
    {
        $content = @file_get_contents($file);
        if (!is_string($content)) {
            return false;
        }

        return str_contains($content, self::SCRIPT_SIGNATURE)
            || (str_contains($content, self::SCRIPT_LEGACY_PATH)
                && preg_match(self::SCRIPT_LEGACY_CONTROLLER, $content) === 1);
    }

    /**
     * @param array<string> $errors
     */
    private function removeHtaccessBlock(array &$errors): bool
    {
        $file = $this->apiDir . '.htaccess';
        if (!is_file($file)) {
            return true;
        }

        $content = @file_get_contents($file);
        if (!is_string($content)) {
            $errors[] = 'Could not read /api/.htaccess';
            return false;
        }

        $cleaned = self::withoutBlock($content);
        if ($cleaned === $content) {
            return true;
        }

        if (!$this->replaceFile($file, $cleaned)) {
            $errors[] = 'Could not remove the old rewrite rules from /api/.htaccess';
            return false;
        }

        return true;
    }

    /**
     * Replace a file's content in one step
     *
     * Apache reads /api/.htaccess on every API request, so a half-written
     * file, or two workers writing at once, must never be visible: the new
     * content goes to a temporary file in the same directory, which then
     * replaces the old one atomically. A file that is not writable stays as
     * it is.
     */
    private function replaceFile(string $file, string $content): bool
    {
        if (!is_writable($file)) {
            return false;
        }

        $temp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($temp, $content, LOCK_EX) !== strlen($content)) {
            @unlink($temp);
            return false;
        }

        @chmod($temp, (int)(@fileperms($file) & 0777));
        if (!@rename($temp, $file)) {
            @unlink($temp);
            return false;
        }

        return true;
    }

    /**
     * The .htaccess content without the old block
     *
     * The block runs from its marker comment to its last tickets-*.php rule.
     * Lines after that rule are kept, even comments. The blank lines the old
     * installer put around the block are removed with it, so a file with the
     * block before its closing </IfModule> gets back its original content.
     * A block the installer put behind the wildcard rule of the API Key
     * Wildcard plugin leaves one blank line more, which does no harm. Line endings (LF or
     * CRLF) are kept.
     */
    private static function withoutBlock(string $content): string
    {
        $crlf = str_contains($content, "\r\n");
        if ($crlf) {
            $content = str_replace("\r\n", "\n", $content);
        }

        $cleaned = self::withoutBlockLf($content);

        return $crlf ? str_replace("\n", "\r\n", $cleaned) : $cleaned;
    }

    private static function withoutBlockLf(string $content): string
    {
        $start = strpos($content, self::BLOCK_START);
        if ($start === false) {
            return $content;
        }

        $lines = explode("\n", substr($content, $start));
        $lastRule = null;
        foreach ($lines as $index => $line) {
            if (preg_match(self::BLOCK_RULE, $line)) {
                $lastRule = $index;
            } elseif (!preg_match(self::BLOCK_LINE, $line)) {
                break;
            }
        }
        if ($lastRule === null) {
            return $content;
        }

        $end = $start + strlen(implode("\n", array_slice($lines, 0, $lastRule + 1)));
        if (($content[$end] ?? '') === "\n") {
            $end++;
        }
        if ($start > 0 && $content[$start - 1] === "\n") {
            $start--;
        }

        $before = substr($content, 0, $start);
        $after = substr($content, $end);

        // The installer put a blank line on both sides of the block; one of
        // them is left when the block goes
        while (str_ends_with($before, "\n\n") && str_starts_with($after, "\n")) {
            $after = substr($after, 1);
        }

        return $before . $after;
    }
}
