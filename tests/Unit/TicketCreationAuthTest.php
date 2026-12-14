<?php

use PHPUnit\Framework\TestCase;

/**
 * Regression: POST /tickets.json must authenticate before anything else
 *
 * The plugin's route replaces osTicket's own ticket-creation route and calls
 * create() with the key check skipped. handleTicketCreation() never checked
 * the key itself, so an unauthenticated request created a ticket, and its
 * validation errors told the caller which departments exist.
 */
class TicketCreationAuthTest extends TestCase
{
    private ApiEndpointsPlugin $plugin;
    private string $previousErrorLog;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../../class.ApiEndpointsPlugin.php';

        API::$mockData = [];
        Ticket::$mockData = [];
        Dept::$mockData = [];
        Http::reset();
        Http::$throwOnResponse = true;
        $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
        $_POST = [];
        $this->previousErrorLog = (string)ini_get('error_log');
        ini_set('error_log', '/dev/null');

        $this->plugin = new ApiEndpointsPlugin();
    }

    protected function tearDown(): void
    {
        API::$mockData = [];
        $_POST = [];
        Http::reset();
        ini_set('error_log', $this->previousErrorLog);
    }

    private function giveKey(bool $canCreate): void
    {
        API::$mockData['test-key'] = new API([
            'key' => 'test-key',
            'permissions' => ['can_create_tickets' => $canCreate],
        ]);
    }

    /** The Http mock throws where osTicket would exit */
    private function create(): array
    {
        try {
            $this->plugin->handleTicketCreation('json');
            $this->fail('no response was sent');
        } catch (RuntimeException $e) {
            // Http mock throws instead of exiting
        }

        return Http::$lastResponse;
    }

    public function testRequestWithoutKeyCreatesNoTicket(): void
    {
        $_POST = ['subject' => 'x', 'name' => 'a', 'email' => 'a@example.com', 'message' => 'm'];

        $this->assertSame(401, $this->create()['code']);
        $this->assertCount(0, Ticket::$mockData);
    }

    public function testKeyWithoutCreatePermissionIsRejected(): void
    {
        $this->giveKey(false);
        $_POST = ['subject' => 'x', 'name' => 'a', 'email' => 'a@example.com', 'message' => 'm'];

        $this->assertSame(403, $this->create()['code']);
        $this->assertCount(0, Ticket::$mockData);
    }

    public function testValidationErrorsAreNotShownWithoutKey(): void
    {
        $_POST = ['subject' => 'x', 'departmentId' => 999];

        $response = $this->create();

        $this->assertSame(401, $response['code']);
        $this->assertStringNotContainsString(
            'Department',
            (string)$response['content'],
            'A validation response leaked before authentication'
        );
    }

    public function testValidKeyReachesValidation(): void
    {
        $this->giveKey(true);
        $_POST = ['subject' => 'x', 'departmentId' => 999];

        $response = $this->create();

        $this->assertSame(400, $response['code']);
        $this->assertStringContainsString('Department not found', (string)$response['content']);
    }
}
