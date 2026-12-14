<?php

/**
 * Entry point of endpoint scripts left behind by plugin versions 2.x
 *
 * Versions 2.x copied endpoint scripts into osTicket's /api/ directory;
 * each requires this file and calls ApiBootstrap::initialize(). The
 * upgrade removes those scripts. One that could not be removed (for
 * example because /api/ was not writable) answers 404 with a pointer to
 * the new URLs instead of serving requests.
 *
 * Only such a leftover script loads this file, so the global class name
 * below exists only in its request. The plugin's own classes live in the
 * ApiEndpoints namespace.
 */

declare(strict_types=1);

require_once __DIR__ . '/Http/ApiBootstrap.php';

final class ApiBootstrap
{
    /**
     * @return never
     */
    public static function initialize(): never
    {
        \ApiEndpoints\Http\ApiBootstrap::rejectLegacyScript();
    }
}
