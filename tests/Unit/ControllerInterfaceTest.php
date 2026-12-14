<?php

declare(strict_types=1);

use ApiEndpoints\Controllers\ExtendedTicketApiController;
use ApiEndpoints\Controllers\SubticketApiController;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The controllers keep core's ApiController setup: osTicket asks isCli()
 * when it reads a request body or reports an error, and that needs the
 * interface the constructor stores.
 */
#[CoversClass(ExtendedTicketApiController::class)]
#[CoversClass(SubticketApiController::class)]
class ControllerInterfaceTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../../lib/Controllers/SubticketApiController.php';
    }

    #[Test]
    public function aTicketControllerForAWebRequestIsNotCli(): void
    {
        $this->assertFalse((new ExtendedTicketApiController(null))->isCli());
    }

    #[Test]
    public function aSubticketControllerForAWebRequestIsNotCli(): void
    {
        $this->assertFalse((new SubticketApiController(null))->isCli());
    }

    #[Test]
    public function theInterfaceGivenToTheControllerIsKept(): void
    {
        $this->assertTrue((new ExtendedTicketApiController('cli'))->isCli());
    }
}
