<?php

/**
 * Loads the API exception classes (ApiEndpoints\Exceptions)
 */

declare(strict_types=1);

require_once __DIR__ . '/Exceptions/ApiException.php';
require_once __DIR__ . '/Exceptions/ValidationException.php';
require_once __DIR__ . '/Exceptions/UnauthorizedException.php';
require_once __DIR__ . '/Exceptions/ForbiddenException.php';
require_once __DIR__ . '/Exceptions/NotFoundException.php';
require_once __DIR__ . '/Exceptions/ConflictException.php';
require_once __DIR__ . '/Exceptions/UnavailableException.php';
