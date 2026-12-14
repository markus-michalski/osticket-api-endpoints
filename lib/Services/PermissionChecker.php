<?php

/**
 * Permission Checker Service
 *
 * Centralizes API key permission checking logic.
 * Extracted from ExtendedTicketApiController to improve separation of concerns.
 */

declare(strict_types=1);

namespace ApiEndpoints\Services;

require_once __DIR__ . '/../Enums/Permission.php';
require_once __DIR__ . '/../Exceptions.php';

use ApiEndpoints\Enums\Permission;
use ApiEndpoints\Exceptions\ForbiddenException;
use API;

class PermissionChecker
{
    /**
     * Check if API key has a specific permission
     *
     * @param API $apiKey The API key object
     * @param Permission $permission The permission to check
     * @return bool True if permission granted
     */
    public function has(API $apiKey, Permission $permission): bool
    {
        $column = $permission->value;

        // Check in ht array (osTicket's API class stores data in ht array)
        if (isset($apiKey->ht[$column]) && $apiKey->ht[$column]) {
            return true;
        }

        // Check fallback permission if defined
        $fallback = $permission->fallback();
        if ($fallback !== null) {
            return $this->has($apiKey, $fallback);
        }

        return false;
    }

    /**
     * Require permission or throw exception
     *
     * @param API $apiKey The API key object
     * @param Permission $permission The required permission
     * @param string $context Additional context for error message
     * @throws ForbiddenException If permission not granted (the key itself is valid)
     */
    public function require(API $apiKey, Permission $permission, string $context = ''): void
    {
        if (!$this->has($apiKey, $permission)) {
            $message = $context !== ''
                ? $permission->unauthorizedMessage($context)
                : $permission->unauthorizedMessage();

            throw new ForbiddenException($message);
        }
    }

    /**
     * Singleton instance for convenience
     *
     * @var self|null
     */
    private static ?self $instance = null;

    /**
     * Get singleton instance
     *
     * @return self
     */
    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }
}
