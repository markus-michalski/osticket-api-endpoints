<?php

/**
 * For PHPStan only (phpstan.neon.dist): what osTicket defines at runtime and
 * the classes of other plugins the plugin uses when they are installed. Only
 * what the plugin uses is declared.
 */

// Defined by osTicket's bootstrap.php inside Bootstrap::defineTables()
define('API_KEY_TABLE', 'ost_api_key');

// API Key Wildcard plugin
class ApiKeyWildcardPlugin extends Plugin
{
    /** @return iterable<PluginInstance> */
    public function getActiveInstances()
    {
        return [];
    }
}

// Subticket Manager plugin (class.SubticketPlugin.php)
class SubticketPlugin extends Plugin
{
    /** @return array<int, array<string, mixed>> */
    public function getChildren($parentId): array
    {
        return [];
    }

    /** @return array<string, mixed>|null */
    public function getParent($childId): ?array
    {
        return null;
    }

    public function linkTicket($childId, $parentId): bool
    {
        return true;
    }

    public function unlinkTicket($childId): bool
    {
        return true;
    }
}

// Markdown Support plugin
class MarkdownThreadEntryBody extends ThreadEntryBody
{
}
