<?php

declare(strict_types=1);

namespace Tests\Smoke;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * The plugin's ticket endpoints over HTTP against a real osTicket 1.18,
 * with osTicket's own dispatcher, API key check, parsers and ORM.
 */
#[CoversNothing]
final class TicketEndpointsSmokeTest extends SmokeTestCase
{
    /**
     * Ticket status IDs by name, as osTicket's installer created them
     *
     * @var array<string, int>|null
     */
    private static ?array $statusIds = null;

    /** The second department of a fresh osTicket 1.18.5; the first, Support, is the default */
    private const SALES = 2;

    // ---------------------------------------------------------------
    // Create
    // ---------------------------------------------------------------

    #[Test]
    public function createFromJsonReturns201WithTheTicketNumber(): void
    {
        $subject = self::uniqueSubject('Create JSON');
        $number = self::createTicket($subject, ['departmentId' => self::SALES]);

        $ticket = self::request('GET', "/tickets/{$number}.json", self::keyWithAllPermissions())->json();
        $this->assertSame($number, (string)$ticket['number']);
        $this->assertSame($subject, $ticket['subject']);
        $this->assertSame('Sales', $ticket['department']);
    }

    #[Test]
    public function createWithoutADepartmentUsesTheDefault(): void
    {
        $number = self::createTicket(self::uniqueSubject('Create default department'));

        $ticket = self::request('GET', "/tickets/{$number}.json", self::keyWithAllPermissions())->json();
        $this->assertSame('Support', $ticket['department']);
    }

    #[Test]
    public function markdownIsRefusedWhileTheRequiredMarkdownPluginIsMissing(): void
    {
        // This osTicket has no Markdown Support plugin
        self::pluginAction('set-config', 'require_markdown_plugin', '1');
        try {
            $response = self::request('POST', '/tickets.json', self::keyWithAllPermissions(), json_encode([
                'alert' => false,
                'autorespond' => false,
                'name' => 'Smoke Tester',
                'email' => 'smoke.tester@example.com',
                'subject' => self::uniqueSubject('Markdown required'),
                'message' => '**Created** by the smoke test.',
                'format' => 'markdown',
            ], JSON_THROW_ON_ERROR));
        } finally {
            self::pluginAction('set-config', 'require_markdown_plugin', '0');
        }

        self::assertJsonError(400, $response);
        $this->assertSame('Markdown Support plugin is required but not active', $response->json()['message']);
    }

    #[Test]
    public function createFromXmlReturns201WithTheTicketNumber(): void
    {
        $subject = self::uniqueSubject('Create XML');
        $body = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<ticket alert="false" autorespond="false" source="API">'
            . '<name>Smoke Tester</name>'
            . '<email>smoke.tester@example.com</email>'
            . '<subject>' . htmlspecialchars($subject, ENT_XML1) . '</subject>'
            . '<message type="text/plain">Created by the smoke test.</message>'
            . '<departmentId>' . self::SALES . '</departmentId>'
            . '</ticket>';

        $response = self::request('POST', '/tickets.xml', self::keyWithAllPermissions(), $body);

        $this->assertSame(201, $response->status, $response->body);
        $number = trim($response->body);
        $ticket = self::request('GET', "/tickets/{$number}.json", self::keyWithAllPermissions())->json();
        $this->assertSame($subject, $ticket['subject']);
        $this->assertSame('Sales', $ticket['department']);
    }

    #[Test]
    public function createWithoutKeyReturns401InTheFormatOfTheUrl(): void
    {
        $json = self::request('POST', '/tickets.json', null, '{"subject":"x"}');
        self::assertJsonError(401, $json);

        $xml = self::request('POST', '/tickets.xml', null, '<ticket><subject>x</subject></ticket>');
        self::assertXmlError(401, $xml);
    }

    #[Test]
    public function createWithAnUnknownKeyReturns401(): void
    {
        $response = self::request('POST', '/tickets.json', str_repeat('A', 32), '{"subject":"x"}');

        self::assertJsonError(401, $response);
    }

    #[Test]
    public function createWithAKeyWithoutPermissionReturns403(): void
    {
        $response = self::request('POST', '/tickets.json', self::keyWithoutPermissions(), json_encode([
            'name' => 'Smoke Tester',
            'email' => 'smoke.tester@example.com',
            'subject' => 'Not allowed',
            'message' => 'Must not be created.',
        ], JSON_THROW_ON_ERROR));

        self::assertJsonError(403, $response);

        $xml = self::request(
            'POST',
            '/tickets.xml',
            self::keyWithoutPermissions(),
            '<ticket><name>Smoke Tester</name><email>smoke.tester@example.com</email>'
                . '<subject>Not allowed</subject><message>Must not be created.</message></ticket>'
        );
        self::assertXmlError(403, $xml);
    }

    #[Test]
    public function createRejectedByOsTicketsValidationReturnsItsMessage(): void
    {
        // No email: osTicket's own validation refuses the ticket, with the
        // status osTicket gives it (500) and its message
        $response = self::request('POST', '/tickets.json', self::keyWithAllPermissions(), json_encode([
            'alert' => false,
            'autorespond' => false,
            'name' => 'Smoke Tester',
            'subject' => self::uniqueSubject('Invalid'),
            'message' => 'Missing email.',
        ], JSON_THROW_ON_ERROR));

        self::assertJsonError(500, $response);
        $this->assertStringContainsString('Unable to create new ticket', $response->json()['message']);

        $xml = self::request(
            'POST',
            '/tickets.xml',
            self::keyWithAllPermissions(),
            '<ticket alert="false" autorespond="false"><name>Smoke Tester</name>'
                . '<subject>' . htmlspecialchars(self::uniqueSubject('Invalid XML'), ENT_XML1) . '</subject>'
                . '<message>Missing email.</message></ticket>'
        );
        self::assertXmlError(500, $xml);
        $this->assertStringContainsString('Unable to create new ticket', (string)$xml->xml()->message);
    }

    #[Test]
    public function createFromAJsonBodySentAsFormContentType(): void
    {
        // What curl sends for a body without a content type, and so what
        // osTicket's own sample client (scripts/api_ticket_create.php) sends
        $subject = self::uniqueSubject('Create without content type');
        $response = self::request('POST', '/tickets.json', self::keyWithAllPermissions(), json_encode([
            'alert' => false,
            'autorespond' => false,
            'name' => 'Smoke Tester',
            'email' => 'smoke.tester@example.com',
            'subject' => $subject,
            'message' => 'Created by the smoke test.',
            'departmentId' => self::SALES,
        ], JSON_THROW_ON_ERROR), ['Content-Type' => 'application/x-www-form-urlencoded']);

        $this->assertSame(201, $response->status, $response->body);
        $ticket = self::request('GET', '/tickets/' . trim($response->body) . '.json', self::keyWithAllPermissions())->json();
        $this->assertSame($subject, $ticket['subject']);
        // The plugin's own parameter was read from the body
        $this->assertSame('Sales', $ticket['department']);
    }

    #[Test]
    public function createFromAForm(): void
    {
        $subject = self::uniqueSubject('Create form');
        $response = self::request('POST', '/tickets.json', self::keyWithAllPermissions(), http_build_query([
            'alert' => 0,
            'autorespond' => 0,
            'name' => 'Smoke Tester',
            'email' => 'smoke.tester@example.com',
            'subject' => $subject,
            'message' => 'Created by the smoke test.',
            'departmentId' => self::SALES,
        ]), ['Content-Type' => 'application/x-www-form-urlencoded']);

        $this->assertSame(201, $response->status, $response->body);
        $ticket = self::request('GET', '/tickets/' . trim($response->body) . '.json', self::keyWithAllPermissions())->json();
        $this->assertSame($subject, $ticket['subject']);
        $this->assertSame('Sales', $ticket['department']);
    }

    #[Test]
    public function createWithAnUnknownDepartmentReturns400(): void
    {
        $response = self::request('POST', '/tickets.json', self::keyWithAllPermissions(), json_encode([
            'name' => 'Smoke Tester',
            'email' => 'smoke.tester@example.com',
            'subject' => self::uniqueSubject('Unknown department'),
            'message' => 'Unknown department.',
            'departmentId' => 999999,
        ], JSON_THROW_ON_ERROR));

        self::assertJsonError(400, $response);
    }

    #[Test]
    public function createWithAnUnreadableBodyReturns400(): void
    {
        $json = self::request('POST', '/tickets.json', self::keyWithAllPermissions(), '{not json');
        self::assertJsonError(400, $json);

        $xml = self::request('POST', '/tickets.xml', self::keyWithAllPermissions(), '<ticket><subject>');
        self::assertXmlError(400, $xml);
    }

    // ---------------------------------------------------------------
    // Get
    // ---------------------------------------------------------------

    #[Test]
    public function getReturnsTheTicketAsJsonAndXml(): void
    {
        $subject = self::uniqueSubject('Get');
        $number = self::createTicket($subject);

        $json = self::request('GET', "/tickets/{$number}.json", self::keyWithAllPermissions());
        $this->assertSame(200, $json->status, $json->body);
        $this->assertStringStartsWith('application/json', $json->contentType());
        $ticket = $json->json();
        $this->assertSame($number, (string)$ticket['number']);
        $this->assertSame('Open', $ticket['status']);
        $this->assertNotEmpty($ticket['thread']);

        $xml = self::request('GET', "/tickets/{$number}.xml", self::keyWithAllPermissions());
        $this->assertSame(200, $xml->status, $xml->body);
        $this->assertStringStartsWith('application/xml', $xml->contentType());
        $this->assertSame($number, (string)$xml->xml()->number);
        $this->assertSame($subject, (string)$xml->xml()->subject);
    }

    #[Test]
    public function getOfAnUnknownTicketReturns404InTheFormatOfTheUrl(): void
    {
        self::assertJsonError(404, self::request('GET', '/tickets/0000000.json', self::keyWithAllPermissions()));
        self::assertXmlError(404, self::request('GET', '/tickets/0000000.xml', self::keyWithAllPermissions()));
    }

    // ---------------------------------------------------------------
    // Update
    // ---------------------------------------------------------------

    #[Test]
    public function updateClosesAndReopensATicket(): void
    {
        $number = self::createTicket(self::uniqueSubject('Update'));

        $closed = self::request(
            'PATCH',
            "/tickets/{$number}.json",
            self::keyWithAllPermissions(),
            json_encode(['statusId' => self::statusId('Closed')], JSON_THROW_ON_ERROR)
        );
        $this->assertSame(200, $closed->status, $closed->body);
        $this->assertSame($number, trim($closed->body));
        $ticket = self::request('GET', "/tickets/{$number}.json", self::keyWithAllPermissions())->json();
        $this->assertSame('Closed', $ticket['status']);
        $this->assertNotNull($ticket['closed']);

        // Reopen through an XML body and PUT
        $reopened = self::request(
            'PUT',
            "/tickets/{$number}.xml",
            self::keyWithAllPermissions(),
            '<ticket><statusId>' . self::statusId('Open') . '</statusId>'
                . '<note>Reopened by the smoke test</note></ticket>'
        );
        $this->assertSame(200, $reopened->status, $reopened->body);
        $ticket = self::request('GET', "/tickets/{$number}.json", self::keyWithAllPermissions())->json();
        $this->assertSame('Open', $ticket['status']);
        $this->assertNull($ticket['closed']);
        $this->assertStringContainsString(
            'Reopened by the smoke test',
            json_encode($ticket['thread'], JSON_THROW_ON_ERROR)
        );
    }

    #[Test]
    public function updateFromAJsonBodySentAsFormContentType(): void
    {
        // What curl -X PATCH -d '{...}' sends without -H
        $number = self::createTicket(self::uniqueSubject('Update form content type'));

        $response = self::request(
            'PATCH',
            "/tickets/{$number}.json",
            self::keyWithAllPermissions(),
            json_encode(['statusId' => self::statusId('Closed')], JSON_THROW_ON_ERROR),
            ['Content-Type' => 'application/x-www-form-urlencoded']
        );

        $this->assertSame(200, $response->status, $response->body);
        $ticket = self::request('GET', "/tickets/{$number}.json", self::keyWithAllPermissions())->json();
        $this->assertSame('Closed', $ticket['status']);
    }

    #[Test]
    public function updateFromFormFields(): void
    {
        $number = self::createTicket(self::uniqueSubject('Update form fields'));

        $response = self::request(
            'PATCH',
            "/tickets/{$number}.json",
            self::keyWithAllPermissions(),
            http_build_query(['statusId' => self::statusId('Closed')]),
            ['Content-Type' => 'application/x-www-form-urlencoded']
        );

        $this->assertSame(200, $response->status, $response->body);
        $ticket = self::request('GET', "/tickets/{$number}.json", self::keyWithAllPermissions())->json();
        $this->assertSame('Closed', $ticket['status']);
    }

    #[Test]
    public function updateWithAnInvalidValueChangesNothing(): void
    {
        $number = self::createTicket(self::uniqueSubject('Update invalid'));

        // A valid status together with an unknown department: nothing is applied
        $response = self::request(
            'PATCH',
            "/tickets/{$number}.json",
            self::keyWithAllPermissions(),
            json_encode(['statusId' => self::statusId('Closed'), 'departmentId' => 999999], JSON_THROW_ON_ERROR)
        );

        self::assertJsonError(404, $response);
        $ticket = self::request('GET', "/tickets/{$number}.json", self::keyWithAllPermissions())->json();
        $this->assertSame('Open', $ticket['status']);
    }

    #[Test]
    public function mergedTicketsCannotBeLinkedThroughParentTicketNumber(): void
    {
        $subject = self::uniqueSubject('Merged');
        [$parent, $child, $other] = [
            self::createTicket($subject), self::createTicket($subject), self::createTicket($subject),
        ];
        self::pluginAction('merge', $parent, $child);
        $patch = static fn(string $number, array $data): Response => self::request(
            'PATCH',
            "/tickets/{$number}.json",
            self::keyWithAllPermissions(),
            json_encode($data, JSON_THROW_ON_ERROR)
        );

        $closed = self::statusId('Closed');
        foreach ([[$child, $other], [$parent, $other], [$other, $parent], [$other, $child]] as [$number, $newParent]) {
            $response = $patch($number, ['parentTicketNumber' => $newParent, 'statusId' => $closed]);
            self::assertJsonError(422, $response);
            $this->assertSame('Merged tickets cannot be linked', $response->json()['message']);
        }
        $ticket = self::request('GET', "/tickets/{$other}.json", self::keyWithAllPermissions())->json();
        $this->assertSame('Open', $ticket['status']);

        $body = '<ticket><name>Smoke Tester</name><email>smoke.tester@example.com</email>'
            . "<subject>{$subject}</subject><message>x</message>"
            . "<parentTicketNumber>{$parent}</parentTicketNumber></ticket>";
        self::assertXmlError(422, self::request('POST', '/tickets.xml', self::keyWithAllPermissions(), $body));

        // The parent it has is no change
        $response = $patch($child, ['parentTicketNumber' => $parent, 'note' => 'x']);
        $this->assertSame(200, $response->status, $response->body);
    }

    #[Test]
    public function updateWithoutKeyReturns401(): void
    {
        $number = self::createTicket(self::uniqueSubject('Update without key'));

        self::assertJsonError(401, self::request('PATCH', "/tickets/{$number}.json", null, '{}'));
        self::assertXmlError(401, self::request('PATCH', "/tickets/{$number}.xml", null, '<ticket/>'));
    }

    // ---------------------------------------------------------------
    // Search, statistics, statuses
    // ---------------------------------------------------------------

    #[Test]
    public function searchFindsATicketBySubject(): void
    {
        $subject = self::uniqueSubject('Search');
        $number = self::createTicket($subject);
        $query = '?query=' . rawurlencode($subject);

        $json = self::request('GET', '/tickets/search.json' . $query, self::keyWithAllPermissions());
        $this->assertSame(200, $json->status, $json->body);
        $this->assertContains($number, array_map('strval', array_column($json->json(), 'number')));

        $xml = self::request('GET', '/tickets/search.xml' . $query, self::keyWithAllPermissions());
        $this->assertSame(200, $xml->status, $xml->body);
        $this->assertStringContainsString($number, $xml->body);
    }

    #[Test]
    public function statsCountTheTickets(): void
    {
        self::createTicket(self::uniqueSubject('Stats'));

        $json = self::request('GET', '/tickets/stats.json', self::keyWithAllPermissions());
        $this->assertSame(200, $json->status, $json->body);
        $stats = $json->json();
        $this->assertGreaterThanOrEqual(1, $stats['total']);
        $this->assertGreaterThanOrEqual(1, $stats['open']);
        $this->assertArrayHasKey('by_department', $stats);

        $xml = self::request('GET', '/tickets/stats.xml', self::keyWithAllPermissions());
        $this->assertSame(200, $xml->status, $xml->body);
        $this->assertSame((string)$stats['total'], (string)$xml->xml()->total);
    }

    #[Test]
    public function statusesListOsTicketsStatuses(): void
    {
        $json = self::request('GET', '/tickets/statuses.json', self::keyWithAllPermissions());
        $this->assertSame(200, $json->status, $json->body);
        $this->assertContains('open', array_column($json->json(), 'state'));

        // The extension is optional for statuses
        $plain = self::request('GET', '/tickets/statuses', self::keyWithAllPermissions());
        $this->assertSame(200, $plain->status, $plain->body);
        $this->assertSame($json->json(), $plain->json());

        $xml = self::request('GET', '/tickets/statuses.xml', self::keyWithAllPermissions());
        $this->assertSame(200, $xml->status, $xml->body);
        $this->assertStringContainsString('<state>open</state>', $xml->body);
    }

    // ---------------------------------------------------------------
    // Delete
    // ---------------------------------------------------------------

    #[Test]
    public function deleteRemovesTheTicket(): void
    {
        $number = self::createTicket(self::uniqueSubject('Delete'));

        $response = self::request('DELETE', "/tickets/{$number}.json", self::keyWithAllPermissions());

        $this->assertSame(200, $response->status, $response->body);
        $this->assertSame($number, trim($response->body));
        self::assertJsonError(404, self::request('GET', "/tickets/{$number}.json", self::keyWithAllPermissions()));
    }

    #[Test]
    public function deleteThroughThePostMethodOverride(): void
    {
        $number = self::createTicket(self::uniqueSubject('Delete override'));

        // Clients that cannot send DELETE send POST with _method
        $response = self::request(
            'POST',
            "/tickets/{$number}.xml",
            self::keyWithAllPermissions(),
            '_method=DELETE',
            ['Content-Type' => 'application/x-www-form-urlencoded']
        );

        $this->assertSame(200, $response->status, $response->body);
        self::assertXmlError(404, self::request('GET', "/tickets/{$number}.xml", self::keyWithAllPermissions()));
    }

    // ---------------------------------------------------------------
    // Permissions and methods
    // ---------------------------------------------------------------

    /**
     * @return iterable<string, array{string, string, ?string}>
     */
    public static function endpointsOfAKey(): iterable
    {
        yield 'get' => ['GET', '/tickets/%s.json', null];
        yield 'update' => ['PATCH', '/tickets/%s.json', '{"note":"smoke-note-that-must-not-be-saved"}'];
        yield 'delete' => ['DELETE', '/tickets/%s.json', null];
        yield 'search' => ['GET', '/tickets/search.json?query=x', null];
        yield 'stats' => ['GET', '/tickets/stats.json', null];
        yield 'statuses' => ['GET', '/tickets/statuses.json', null];
    }

    #[Test]
    #[DataProvider('endpointsOfAKey')]
    public function aKeyWithoutPermissionGets403(string $method, string $path, ?string $body): void
    {
        $number = self::createTicket(self::uniqueSubject('Permission'));

        $response = self::request($method, sprintf($path, $number), self::keyWithoutPermissions(), $body);

        self::assertJsonError(403, $response);
        // The ticket is untouched: it exists, and the note of the update is not in it
        $ticket = self::request('GET', "/tickets/{$number}.json", self::keyWithAllPermissions());
        $this->assertSame(200, $ticket->status);
        $this->assertStringNotContainsString(
            'smoke-note-that-must-not-be-saved',
            json_encode($ticket->json()['thread'], JSON_THROW_ON_ERROR)
        );
    }

    #[Test]
    #[DataProvider('endpointsOfAKey')]
    public function noKeyGets401(string $method, string $path, ?string $body): void
    {
        self::assertJsonError(401, self::request($method, sprintf($path, '0000000'), null, $body));
    }

    #[Test]
    public function aWrongMethodReturns405WithTheAllowedMethods(): void
    {
        $number = self::createTicket(self::uniqueSubject('Method'));

        $search = self::request('POST', '/tickets/search.json', self::keyWithAllPermissions(), '');
        self::assertJsonError(405, $search);
        $this->assertSame('GET', $search->headers['allow'] ?? null);

        $ticket = self::request('POST', "/tickets/{$number}.xml", self::keyWithAllPermissions(), '');
        self::assertXmlError(405, $ticket);
        $this->assertSame('GET, PATCH, PUT, DELETE', $ticket->headers['allow'] ?? null);
    }

    #[Test]
    public function subticketsWithoutTheSubticketPluginReturn500WithItsMessage(): void
    {
        $number = self::createTicket(self::uniqueSubject('Subtickets'));

        $json = self::request('GET', "/tickets/{$number}/subtickets.json", self::keyWithAllPermissions());
        self::assertJsonError(500, $json);
        $this->assertStringContainsString('Subticket', $json->json()['message']);

        self::assertXmlError(500, self::request('GET', "/tickets/{$number}/parent.xml", self::keyWithAllPermissions()));
    }

    #[Test]
    public function anUnknownUrlGetsOsTicketsOwnAnswer(): void
    {
        // A URL neither the plugin nor osTicket knows
        $response = self::request('GET', '/no-such-endpoint.json', self::keyWithAllPermissions());

        $this->assertSame(400, $response->status, $response->body);
        $this->assertStringContainsString('URL not supported', $response->body);
    }

    private static function statusId(string $name): int
    {
        if (self::$statusIds === null) {
            $statuses = self::request('GET', '/tickets/statuses.json', self::keyWithAllPermissions())->json();
            self::$statusIds = array_column($statuses, 'id', 'name');
        }

        return (int)(self::$statusIds[$name] ?? self::fail("No ticket status '{$name}'"));
    }
}
