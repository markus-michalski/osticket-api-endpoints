<?php

declare(strict_types=1);

namespace Tests\Smoke;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;

/**
 * Disabling and uninstalling the plugin in osTicket: its routes go away and
 * osTicket's own API keeps working.
 *
 * Runs last (see phpunit.xml): the last test uninstalls the plugin.
 */
#[CoversNothing]
final class PluginStateSmokeTest extends SmokeTestCase
{
    #[Test]
    public function aDisabledPluginHasNoRoutesAndComesBackWhenEnabled(): void
    {
        $number = self::createTicket(self::uniqueSubject('Disable'));

        self::pluginAction('disable');
        try {
            // osTicket's own answer for a URL it does not know
            $response = self::request('GET', "/tickets/{$number}.json", self::keyWithAllPermissions());
            $this->assertSame(400, $response->status, $response->body);
            $this->assertStringContainsString('URL not supported', $response->body);
        } finally {
            self::pluginAction('enable');
        }

        $response = self::request('GET', "/tickets/{$number}.json", self::keyWithAllPermissions());
        $this->assertSame(200, $response->status, $response->body);
    }

    #[Test]
    public function osTicketCreatesTicketsItselfWhileThePluginIsDisabled(): void
    {
        self::pluginAction('disable');
        try {
            // osTicket's own create route, with osTicket's own permission check
            $response = self::request('POST', '/tickets.json', self::keyWithAllPermissions(), json_encode([
                'alert' => false,
                'autorespond' => false,
                'name' => 'Smoke Tester',
                'email' => 'smoke.tester@example.com',
                'subject' => self::uniqueSubject('Core create'),
                'message' => 'Created by osTicket itself.',
            ], JSON_THROW_ON_ERROR));
            $this->assertSame(201, $response->status, $response->body);
        } finally {
            self::pluginAction('enable');
        }
    }

    #[Test]
    public function anUninstalledPluginHasNoRoutes(): void
    {
        self::pluginAction('uninstall');

        $response = self::request('GET', '/tickets/statuses.json', self::keyWithAllPermissions());

        $this->assertSame(400, $response->status, $response->body);
        $this->assertStringContainsString('URL not supported', $response->body);
    }
}
