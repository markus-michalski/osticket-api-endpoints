<?php

/**
 * Entry point of endpoint scripts left behind by plugin version 1.0.0
 *
 * Version 1.0.0 copied endpoint scripts into osTicket's /api/ directory;
 * the ticket scripts require this file and create an
 * ExtendedTicketApiController. The upgrade removes those scripts. One that
 * could not be removed answers 404 with a pointer to the new URLs instead
 * of serving requests.
 *
 * Only such a leftover script loads this file, so the global class name
 * below exists only in its request. The plugin's controller is
 * ApiEndpoints\Controllers\ExtendedTicketApiController in lib/Controllers/.
 */

declare(strict_types=1);

require_once __DIR__ . '/../lib/Http/ApiBootstrap.php';

class ExtendedTicketApiController
{
    public function __construct()
    {
        \ApiEndpoints\Http\ApiBootstrap::rejectLegacyScript();
    }
}
