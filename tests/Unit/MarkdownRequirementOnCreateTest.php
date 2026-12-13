<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The setting "Require Markdown Plugin" on ticket creation: with it, a
 * ticket in format=markdown is refused while the Markdown Support plugin is
 * not active; without it, the ticket is created.
 *
 * Each test runs in its own process: the plugin counts as active once its
 * class MarkdownThreadEntryBody exists, and another test may declare it.
 */
#[CoversClass(ApiEndpointsPlugin::class)]
class MarkdownRequirementOnCreateTest extends TestCase
{
    private function createMarkdownTicket(bool $requireMarkdownPlugin): void
    {
        require_once __DIR__ . '/../../class.ApiEndpointsPlugin.php';

        API::$mockData['test-key'] = new API(['key' => 'test-key', 'permissions' => ['can_create_tickets' => true]]);
        PluginManager::getInstance()->registerPlugin('markdown-support', null);
        ApiEndpointsPlugin::$cached_config = [
            'enabled' => true,
            'require_markdown_plugin' => $requireMarkdownPlugin,
        ];
        Http::reset();
        Http::$throwOnResponse = true;
        ini_set('error_log', '/dev/null');
        $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
        $_POST = [
            'subject' => 'Markdown ticket',
            'name' => 'Caller',
            'email' => 'caller@example.com',
            'message' => '**bold**',
            'format' => 'markdown',
        ];

        try {
            (new ApiEndpointsPlugin())->handleTicketCreation('json');
        } catch (RuntimeException $e) {
            // Http mock throws instead of exiting
        }
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function aRequiredButInactiveMarkdownPluginRefusesTheTicket(): void
    {
        $this->createMarkdownTicket(true);

        $this->assertSame(400, Http::$lastResponse['code'] ?? null);
        $this->assertSame(
            'Markdown Support plugin is required but not active',
            json_decode((string)Http::$lastResponse['content'], true)['message'] ?? null
        );
        $this->assertSame([], Ticket::$mockData, 'a ticket was created');
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function withoutTheRequirementTheTicketIsCreated(): void
    {
        $this->createMarkdownTicket(false);

        $this->assertNull(Http::$lastResponse, 'an error was sent');
        $this->assertSame(201, TicketApiController::$lastResponse['code'] ?? null);
        $this->assertCount(1, Ticket::$mockData);
    }
}
