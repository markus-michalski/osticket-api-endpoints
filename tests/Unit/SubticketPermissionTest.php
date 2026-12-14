<?php

use ApiEndpoints\Controllers\SubticketApiController;
use PHPUnit\Framework\TestCase;

/**
 * RED Phase: Subticket Permission Tests
 *
 * Tests für can_manage_subtickets Permission-Check
 * Tests für Subticket-Plugin-Erkennung
 *
 * EXPECTATION: ALL TESTS MUST FAIL (RED PHASE)
 * Implementation kommt in GREEN Phase
 */
class SubticketPermissionTest extends TestCase
{
    protected $controller;

    protected function setUp(): void
    {
        parent::setUp();

        // Reset mock data
        API::$mockData = [];
        Ticket::$mockData = [];
        Ticket::$mockDataByNumber = [];

        // Reset PluginManager
        $pluginManager = PluginManager::getInstance();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        // Clean up
        API::$mockData = [];
        Ticket::$mockData = [];
        Ticket::$mockDataByNumber = [];
    }

    /**
     * Test: Permission-Check funktioniert wenn can_manage_subtickets = true
     *
     * Expected: Method hasSubticketPermission() returns true
     * Implementation: SubticketApiController->hasSubticketPermission()
     */
    public function testRequiresSubticketPermission(): void
    {
        // Arrange: Create API key WITH subticket permission
        $apiKey = new API([
            'key' => 'test-key-with-permission',
            'permissions' => [
                'can_create_tickets' => true,
                'can_manage_subtickets' => true, // NEW PERMISSION
            ]
        ]);

        API::$mockData['test-key-with-permission'] = $apiKey;

        // Act: Check permission
        $controller = $this->createSubticketController();
        $controller->setTestApiKey($apiKey); // Set test API key
        $hasPermission = $controller->hasSubticketPermission();

        // Assert: Permission should be granted
        $this->assertTrue(
            $hasPermission,
            'API key with can_manage_subtickets should have permission'
        );
    }

    /**
     * Test: Throws Exception wenn Permission fehlt
     *
     * Expected: Method requireSubticketPermission() throws Exception with code 403
     * Implementation: SubticketApiController->requireSubticketPermission()
     */
    public function testThrowsExceptionWhenPermissionMissing(): void
    {
        // Arrange: Create API key WITHOUT subticket permission
        $apiKey = new API([
            'key' => 'test-key-no-permission',
            'permissions' => [
                'can_create_tickets' => true,
                'can_manage_subtickets' => false, // NO PERMISSION
            ]
        ]);

        API::$mockData['test-key-no-permission'] = $apiKey;

        // Expect Exception
        $this->expectException(Exception::class);
        $this->expectExceptionCode(403);
        $this->expectExceptionMessage('API key not authorized for subticket operations');

        // Act: Try to require permission
        $controller = $this->createSubticketController();
        $controller->setTestApiKey($apiKey); // Set test API key
        $controller->requireSubticketPermission();
    }

    /**
     * Test: API-Key Mock hat can_manage_subtickets Property
     *
     * Expected: API mock should have can_manage_subtickets in ht array
     * Implementation: API class mock in tests/bootstrap.php
     */
    public function testApiKeyMockHasSubticketPermissionProperty(): void
    {
        // Arrange: Create API key with subticket permission
        $apiKey = new API([
            'key' => 'test-key',
            'permissions' => [
                'can_manage_subtickets' => true,
            ]
        ]);

        // Assert: ht array should contain can_manage_subtickets
        $this->assertArrayHasKey(
            'can_manage_subtickets',
            $apiKey->ht,
            'API mock should have can_manage_subtickets in ht array'
        );

        $this->assertTrue(
            $apiKey->ht['can_manage_subtickets'],
            'can_manage_subtickets should be true when set in permissions'
        );
    }

    /**
     * Helper: Create SubticketApiController instance
     *
     * @return object SubticketApiController instance
     */
    private function createSubticketController()
    {
        // This will fail in RED phase because file doesn't exist yet
        require_once __DIR__ . '/../../lib/Controllers/SubticketApiController.php';
        return new SubticketApiController();
    }
}
