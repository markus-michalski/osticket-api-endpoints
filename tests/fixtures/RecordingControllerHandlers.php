<?php

declare(strict_types=1);

use ApiEndpoints\ApiEndpointHandlers;
use ApiEndpoints\ApiRequestParser;
use ApiEndpoints\Controllers\ExtendedTicketApiController;
use ApiEndpoints\Controllers\SubticketApiController;

require_once __DIR__ . '/../../lib/ApiEndpointHandlers.php';
require_once __DIR__ . '/../../lib/Controllers/SubticketApiController.php';

/**
 * The real endpoint handlers, with controllers that only record the call
 *
 * Routes run through the real handler methods (signatures, request parsing,
 * response format); the controller methods they reach answer with
 * self::$result, or throw self::$failure.
 */
class RecordingControllerHandlers extends ApiEndpointHandlers
{
    /** @var list<array{0: string, 1: list<mixed>}> */
    public static array $calls = [];

    /** @var mixed What the controller doubles return */
    public static mixed $result = ['ok' => true];

    public static ?Throwable $failure = null;

    /** @var string|null Raw request body; null reads php://input */
    public static ?string $body = null;

    public static function reset(): void
    {
        self::$calls = [];
        self::$result = ['ok' => true];
        self::$failure = null;
        self::$body = null;
    }

    protected function requestParser(): ApiRequestParser
    {
        return self::$body === null
            ? parent::requestParser()
            : new ApiRequestParser(fn(): string => (string)self::$body);
    }

    /**
     * @param list<mixed> $args
     */
    public static function record(string $method, array $args): mixed
    {
        self::$calls[] = [$method, $args];
        if (self::$failure !== null) {
            throw self::$failure;
        }

        return self::$result;
    }

    protected function ticketController(): ExtendedTicketApiController
    {
        return new class (null) extends ExtendedTicketApiController {
            public function getTicket(string|int $ticketIdentifier): array
            {
                return (array)RecordingControllerHandlers::record('getTicket', [$ticketIdentifier]);
            }

            public function authorizeUpdate(): API
            {
                return new API(['key' => 'recording-key']);
            }

            public function update(string $ticketNumber, array $data, bool $skipPermissionCheck = false): Ticket
            {
                RecordingControllerHandlers::record('update', [$ticketNumber, $data]);
                return new Ticket(['id' => 10, 'number' => $ticketNumber]);
            }

            public function deleteTicket(string|int $ticketNumber): string
            {
                RecordingControllerHandlers::record('deleteTicket', [$ticketNumber]);
                return (string)$ticketNumber;
            }

            public function searchTickets(array $params): array
            {
                return (array)RecordingControllerHandlers::record('searchTickets', [$params]);
            }

            public function getTicketStats(): array
            {
                return (array)RecordingControllerHandlers::record('getTicketStats', []);
            }

            public function getTicketStatuses(): array
            {
                return (array)RecordingControllerHandlers::record('getTicketStatuses', []);
            }

            public function downloadAttachment(int $fileId): array
            {
                return (array)RecordingControllerHandlers::record('downloadAttachment', [$fileId]);
            }
        };
    }

    protected function subticketController(): SubticketApiController
    {
        return new class (null) extends SubticketApiController {
            public function requireSubticketPermission(): void
            {
            }

            public function getList(string $parentNumber): array
            {
                return (array)RecordingControllerHandlers::record('getList', [$parentNumber]);
            }

            public function createLink(string $parentNumber, string $childNumber): array
            {
                return (array)RecordingControllerHandlers::record('createLink', [$parentNumber, $childNumber]);
            }

            public function getParent(string $childNumber): array
            {
                return (array)RecordingControllerHandlers::record('getParent', [$childNumber]);
            }

            public function unlinkChild(string $childNumber): array
            {
                return (array)RecordingControllerHandlers::record('unlinkChild', [$childNumber]);
            }
        };
    }
}
