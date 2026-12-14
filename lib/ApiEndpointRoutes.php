<?php

/**
 * The plugin's routes in osTicket's api dispatcher (api/http.php)
 *
 * All URLs are below /api/tickets, so the plugin needs no rewrite rule of
 * its own: osTicket's api/.htaccess sends every /api/ request to http.php.
 * On Nginx, the rule for osTicket's API must cover /api/tickets..., not
 * only /api/tickets.json.
 *
 * Rules of the core dispatcher (include/class.dispatcher.php) that shape
 * this table:
 * - A route matches one HTTP method (the method is compared as a string),
 *   so every method gets its own route.
 * - The first matching route wins. The fixed words (search, stats,
 *   statuses, attachments) come before the ticket-number routes, so they
 *   are never taken as ticket numbers.
 * - A known URL with an unsupported method would fall through to core's
 *   "400 URL not supported"; a catch-all route per URL answers 405 instead.
 *   Those for the fixed words sit in the table, the others behind all other
 *   routes (see buildFallbacks()).
 */

declare(strict_types=1);

namespace ApiEndpoints;

use UrlMatcher;

final class ApiEndpointRoutes
{
    private const NUMBER = '(?P<number>[^/.]+)';
    private const FORMAT = '\.(?P<format>json|xml)';
    private const OPTIONAL_FORMAT = '(?:\.(?P<format>json|xml))?';

    /**
     * URL patterns in match order, each with its HTTP methods and the
     * ApiEndpointHandlers method that serves them
     *
     * @return list<array{0: string, 1: array<string, string>}>
     */
    public static function definitions(): array
    {
        return [
            ['^/tickets/search' . self::OPTIONAL_FORMAT . '$', ['GET' => 'searchTickets']],
            ['^/tickets/stats' . self::OPTIONAL_FORMAT . '$', ['GET' => 'getTicketStats']],
            ['^/tickets/statuses' . self::OPTIONAL_FORMAT . '$', ['GET' => 'getTicketStatuses']],
            ['^/tickets/attachments/(?P<file_id>\d+)' . self::FORMAT . '$', ['GET' => 'downloadAttachment']],
            ['^/tickets/' . self::NUMBER . '/subtickets' . self::FORMAT . '$', [
                'GET' => 'listSubtickets',
                'POST' => 'linkSubticket',
            ]],
            ['^/tickets/' . self::NUMBER . '/parent' . self::FORMAT . '$', [
                'GET' => 'getParentTicket',
                'DELETE' => 'unlinkParent',
            ]],
            ['^/tickets/' . self::NUMBER . self::FORMAT . '$', [
                'GET' => 'getTicket',
                'PATCH' => 'updateTicket',
                'PUT' => 'updateTicket',
                'DELETE' => 'deleteTicket',
            ]],
        ];
    }

    /**
     * Dispatcher routes for the given handler object, in match order
     *
     * Besides one route per method, the URLs with a fixed word (search,
     * stats, statuses, attachments) get their 405 answer here: it has to
     * come before the ticket-number routes, which would otherwise take the
     * fixed word for a number. The 405 answers of the other URLs are in
     * buildFallbacks().
     *
     * @param object $handlers ApiEndpointHandlers or a stand-in with the same methods
     * @return list<UrlMatcher>
     */
    public static function build(object $handlers): array
    {
        $routes = [];
        foreach (self::definitions() as [$pattern, $methods]) {
            foreach ($methods as $method => $handler) {
                $routes[] = url($pattern, [$handlers, $handler], false, $method);
            }

            if (!self::hasNumber($pattern)) {
                $routes[] = self::methodNotAllowedRoute($handlers, $pattern, $methods);
            }
        }

        return $routes;
    }

    /**
     * The 405 answers for the URLs that contain a ticket number
     *
     * The dispatcher appends them behind all other routes: they match every
     * method, so in front they would hide a route another plugin adds for
     * the same URL with a method of its own.
     *
     * @param object $handlers ApiEndpointHandlers or a stand-in with the same methods
     * @return list<UrlMatcher>
     */
    public static function buildFallbacks(object $handlers): array
    {
        $routes = [];
        foreach (self::definitions() as [$pattern, $methods]) {
            if (self::hasNumber($pattern)) {
                $routes[] = self::methodNotAllowedRoute($handlers, $pattern, $methods);
            }
        }

        return $routes;
    }

    private static function hasNumber(string $pattern): bool
    {
        return str_contains($pattern, self::NUMBER);
    }

    /**
     * @param array<string, string> $methods
     */
    private static function methodNotAllowedRoute(object $handlers, string $pattern, array $methods): UrlMatcher
    {
        $allowed = array_keys($methods);

        // The dispatcher passes the URL parts positionally; the format, when
        // the URL has one, is the last of them
        return url($pattern, static function (...$parts) use ($handlers, $allowed) {
            $last = end($parts);
            $format = in_array($last, ['json', 'xml'], true) ? $last : 'json';

            return $handlers->methodNotAllowed($allowed, $format);
        });
    }
}
