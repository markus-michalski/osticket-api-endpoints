<?php
/**
 * Handlers of the plugin's api dispatcher routes
 *
 * ApiEndpointRoutes maps each URL and HTTP method to one method of this
 * class. osTicket's dispatcher passes the URL parts positionally: first the
 * ticket number or file ID, then the format. A route with an optional format
 * passes no format when the URL has none, hence the 'json' defaults.
 *
 * Every handler sends the response and ends the request (Http::response()
 * exits). Authentication and permission checks are done by the controllers.
 */

declare(strict_types=1);

require_once __DIR__ . '/ApiBootstrap.php';

class ApiEndpointHandlers
{
    /**
     * Defaults of the search parameters that the query string can override
     */
    private const SEARCH_DEFAULTS = [
        'limit' => 20,
        'offset' => 0,
        'sort' => 'created',
        'email' => null,
    ];

    /**
     * GET /tickets/{number}.{format}
     */
    public function getTicket(string $number, string $format = 'json'): void
    {
        ApiBootstrap::forFormat($format)->execute(
            fn() => $this->ticketController()->getTicket($number)
        );
    }

    /**
     * PATCH|PUT /tickets/{number}.{format}
     *
     * Answers with the ticket number as plain text.
     */
    public function updateTicket(string $number, string $format = 'json'): void
    {
        $api = ApiBootstrap::forFormat($format);
        $data = $api->parseJsonBody(required: true);

        $api->execute(
            fn() => $this->ticketController()->update($number, $data)->getNumber()
        );
    }

    /**
     * DELETE /tickets/{number}.{format}
     *
     * Answers with the deleted ticket number as plain text.
     */
    public function deleteTicket(string $number, string $format = 'json'): void
    {
        ApiBootstrap::forFormat($format)->execute(
            fn() => $this->ticketController()->deleteTicket($number)
        );
    }

    /**
     * GET /tickets/search[.{format}]?query=...
     */
    public function searchTickets(string $format = 'json'): void
    {
        $api = ApiBootstrap::forFormat($format);
        $params = $api->parseQueryParams(self::SEARCH_DEFAULTS);

        $api->execute(fn() => $this->ticketController()->searchTickets($params));
    }

    /**
     * GET /tickets/stats[.{format}]
     */
    public function getTicketStats(string $format = 'json'): void
    {
        ApiBootstrap::forFormat($format)->execute(
            fn() => $this->ticketController()->getTicketStats()
        );
    }

    /**
     * GET /tickets/statuses[.{format}]
     */
    public function getTicketStatuses(string $format = 'json'): void
    {
        ApiBootstrap::forFormat($format)->execute(
            fn() => $this->ticketController()->getTicketStatuses()
        );
    }

    /**
     * GET /tickets/attachments/{fileId}.{format}
     */
    public function downloadAttachment(string $fileId, string $format = 'json'): void
    {
        ApiBootstrap::forFormat($format)->execute(
            fn() => $this->ticketController()->downloadAttachment((int)$fileId)
        );
    }

    /**
     * GET /tickets/{number}/subtickets.{format}
     */
    public function listSubtickets(string $number, string $format = 'json'): void
    {
        ApiBootstrap::forFormat($format)->execute(
            fn() => $this->subticketController()->getList($number)
        );
    }

    /**
     * POST /tickets/{number}/subtickets.{format} with body {"childId": "..."}
     */
    public function linkSubticket(string $number, string $format = 'json'): void
    {
        $api = ApiBootstrap::forFormat($format);
        $data = $api->parseJsonBody(required: true);

        $childNumber = isset($data['childId']) && is_scalar($data['childId'])
            ? (string)$data['childId']
            : '';
        if ($childNumber === '') {
            ApiBootstrap::sendErrorResponse(400, 'Missing childId in request body');
        }

        $api->execute(
            fn() => $this->subticketController()->createLink($number, $childNumber)
        );
    }

    /**
     * GET /tickets/{number}/parent.{format}
     */
    public function getParentTicket(string $number, string $format = 'json'): void
    {
        ApiBootstrap::forFormat($format)->execute(
            fn() => $this->subticketController()->getParent($number)
        );
    }

    /**
     * DELETE /tickets/{number}/parent.{format}
     */
    public function unlinkParent(string $number, string $format = 'json'): void
    {
        ApiBootstrap::forFormat($format)->execute(
            fn() => $this->subticketController()->unlinkChild($number)
        );
    }

    /**
     * A known URL requested with a method it does not support
     *
     * @param list<string> $allowed Methods the URL supports
     * @return never
     */
    public function methodNotAllowed(array $allowed): never
    {
        $methods = implode(', ', $allowed);
        if (!headers_sent()) {
            header('Allow: ' . $methods);
        }
        ApiBootstrap::sendErrorResponse(405, 'Method Not Allowed. Use ' . $methods);
    }

    protected function ticketController(): ExtendedTicketApiController
    {
        require_once __DIR__ . '/../controllers/ExtendedTicketApiController.php';

        return new ExtendedTicketApiController(null);
    }

    protected function subticketController(): SubticketApiController
    {
        require_once __DIR__ . '/../controllers/SubticketApiController.php';

        return new SubticketApiController(null);
    }
}
