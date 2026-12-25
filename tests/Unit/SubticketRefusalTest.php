<?php

declare(strict_types=1);

use ApiEndpoints\Controllers\SubticketApiController;
use ApiEndpoints\Exceptions\ConflictException;
use ApiEndpoints\Exceptions\ValidationException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Links and unlinks the Subticket Manager plugin refuses: 422 with the
 * reason, while a real failure stays an internal error (500)
 */
#[CoversClass(SubticketApiController::class)]
class SubticketRefusalTest extends TestCase
{
    private const CANNOT_LINK = 'Merged tickets cannot be linked';

    protected function setUp(): void
    {
        $this->reset();
        PluginManager::$extraActive = [new NextSubticketPlugin()];
        TicketStatus::$mockData = [1 => new TicketStatus(['id' => 1, 'name' => 'Open'])];
    }

    protected function tearDown(): void
    {
        $this->reset();
    }

    private function reset(): void
    {
        Ticket::$mockData = [];
        Ticket::$mockDataByNumber = [];
        TicketStatus::$mockData = [];
        PluginManager::$extraActive = [];
        SubticketPlugin::$mockEnabled = true;
        SubticketPlugin::resetCallLog();
    }

    #[Test]
    #[DataProvider('mergeTypes')]
    public function linkingToAMergedParentIsRefused(string $mergeType): void
    {
        $this->mergeParent(100, null, $mergeType);
        $this->ticket(200);

        $this->assertConflict(self::CANNOT_LINK, fn() => $this->controller()->createLink('T100', 'T200'));
    }

    #[Test]
    #[DataProvider('mergeTypes')]
    public function linkingAMergedParentAsChildIsRefused(string $mergeType): void
    {
        $this->ticket(100);
        $this->mergeParent(200, null, $mergeType);

        $this->assertConflict(self::CANNOT_LINK, fn() => $this->controller()->createLink('T100', 'T200'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function mergeTypes(): iterable
    {
        yield 'combined threads' => ['combine'];
        yield 'separate threads' => ['separate'];
    }

    /**
     * osTicket stores the merge parent like a subticket's parent, so the
     * check for an existing parent sees the ticket first
     */
    #[Test]
    #[DataProvider('newParents')]
    public function linkingAMergedChildIsRefused(string $newParent, bool $next): void
    {
        $this->usePlugin($next);
        $this->ticket(100);
        $this->mergeParent(150);
        $this->ticket(200, 150, 'combine');

        $this->assertConflict(self::CANNOT_LINK, fn() => $this->controller()->createLink($newParent, 'T200'));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function newParents(): iterable
    {
        foreach (self::pluginVersions() as $version => [$next]) {
            yield "another ticket, {$version}" => ['T100', $next];
            yield "the ticket it was merged into, {$version}" => ['T150', $next];
        }
    }

    /**
     * A ticket others were merged into can be a subticket itself, and 2.1.1
     * links it: repeating that request must not claim the opposite
     */
    #[Test]
    #[DataProvider('pluginVersions')]
    public function linkingAMergedParentToItsOwnParentAgainReportsTheExistingLink(bool $next): void
    {
        $this->usePlugin($next);
        $this->ticket(100);
        $this->mergeParent(200, 100);

        $this->assertConflict(
            'Subticket relationship already exists',
            fn() => $this->controller()->createLink('T100', 'T200')
        );
    }

    /**
     * "already has a different parent" suggests to unlink first. After that,
     * only 2.1.1 would link the ticket again.
     */
    #[Test]
    #[DataProvider('pluginVersions')]
    public function movingAMergedParentIsRefusedWithTheReasonOfTheRelease(bool $next): void
    {
        $this->usePlugin($next);
        $this->ticket(100);
        $this->ticket(150);
        $this->mergeParent(200, 100);

        $this->assertConflict(
            $next ? self::CANNOT_LINK : 'Child ticket already has a different parent',
            fn() => $this->controller()->createLink('T150', 'T200')
        );
    }

    #[Test]
    #[DataProvider('pluginVersions')]
    public function aLinkThatWouldCreateALoopIsRefused(bool $next): void
    {
        $this->usePlugin($next);
        $this->ticket(100);
        $this->ticket(200, 100);
        $this->ticket(300, 200);

        foreach (['T200', 'T300'] as $descendant) {
            $this->assertConflict(
                'Link would create a loop',
                fn() => $this->controller()->createLink($descendant, 'T100')
            );
        }
    }

    /**
     * 2.1.1 looks at 10 levels only and would link this one
     */
    #[Test]
    public function aLoopInALongChainIsRefusedByLaterReleases(): void
    {
        $this->ticket(1);
        for ($id = 2; $id <= 15; $id++) {
            $this->ticket($id, $id - 1);
        }

        $this->assertConflict('Link would create a loop', fn() => $this->controller()->createLink('T15', 'T1'));
    }

    /**
     * A database that ignores case finds the same ticket for abc1 and ABC1
     */
    #[Test]
    public function twoSpellingsOfTheSameNumberAreALinkToItself(): void
    {
        $this->ticket(100);
        Ticket::$mockDataByNumber['t100'] = Ticket::lookup(100);

        $this->expectExceptionObject(new ValidationException('Cannot link ticket to itself'));
        $this->controller()->createLink('T100', 't100');
    }

    #[Test]
    public function unlinkingAMergedParentFromItsParentWorks(): void
    {
        $this->ticket(100);
        $this->mergeParent(200, 100);

        $this->assertTrue($this->controller()->unlinkChild('T200')['success']);
        $this->assertNull(Ticket::lookup(200)->getPid());
    }

    #[Test]
    public function aFailedUnlinkOfAMergedParentIsAnInternalError(): void
    {
        $this->ticket(100);
        $this->mergeParent(200, 100);
        SubticketPlugin::$failWrites = true;

        $this->expectExceptionObject(new RuntimeException('Failed to unlink subticket'));
        $this->controller()->unlinkChild('T200');
    }

    #[Test]
    public function unlinkingAMergedChildIsRefused(): void
    {
        $this->mergeParent(100, null, 'separate');
        $this->ticket(200, 100, 'separate');

        $this->assertConflict(
            'Merged tickets cannot be unlinked',
            fn() => $this->controller()->unlinkChild('T200')
        );
        $this->assertSame(100, Ticket::lookup(200)->getPid());
    }

    #[Test]
    #[DataProvider('pluginVersions')]
    public function aFailedLinkIsAnInternalError(bool $next): void
    {
        $this->usePlugin($next);
        $this->ticket(50);
        $this->ticket(100, 50);
        $this->ticket(200);
        SubticketPlugin::$failWrites = true;

        $this->expectExceptionObject(new RuntimeException('Failed to create subticket relationship'));
        $this->controller()->createLink('T100', 'T200');
    }

    /**
     * A loop that is already in the database must not hang the request
     */
    #[Test]
    public function aFailedLinkBelowAnExistingLoopIsAnInternalError(): void
    {
        $this->ticket(100, 150);
        $this->ticket(150, 100);
        $this->ticket(200);
        SubticketPlugin::$failWrites = true;

        $this->expectExceptionObject(new RuntimeException('Failed to create subticket relationship'));
        $this->controller()->createLink('T100', 'T200');
    }

    #[Test]
    #[DataProvider('pluginVersions')]
    public function aFailedUnlinkIsAnInternalError(bool $next): void
    {
        $this->usePlugin($next);
        $this->ticket(100);
        $this->ticket(200, 100);
        SubticketPlugin::$failWrites = true;

        $this->expectExceptionObject(new RuntimeException('Failed to unlink subticket'));
        $this->controller()->unlinkChild('T200');
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function pluginVersions(): iterable
    {
        yield 'Subticket Manager 2.1.1' => [false];
        yield 'later release' => [true];
    }

    #[Test]
    public function release211StillLinksAndUnlinksMergedTickets(): void
    {
        $this->usePlugin(false);
        $this->mergeParent(100);
        $this->ticket(200);
        $this->ticket(300, 100, 'combine');

        $this->assertTrue($this->controller()->createLink('T100', 'T200')['success']);
        $this->assertTrue($this->controller()->unlinkChild('T300')['success']);
    }

    /**
     * 2.1.1 never refuses a merged ticket, so its false is a real failure
     */
    #[Test]
    public function aFailureOfRelease211OnMergedTicketsIsAnInternalError(): void
    {
        $this->usePlugin(false);
        $this->mergeParent(100);
        $this->ticket(200);
        SubticketPlugin::$failWrites = true;

        $this->expectExceptionObject(new RuntimeException('Failed to create subticket relationship'));
        $this->controller()->createLink('T100', 'T200');
    }

    private function usePlugin(bool $next): void
    {
        PluginManager::$extraActive = $next ? [new NextSubticketPlugin()] : [];
    }

    private function assertConflict(string $message, callable $call): void
    {
        try {
            $call();
        } catch (Exception $e) {
            $this->assertSame([$message, 422], [$e->getMessage(), $e->getCode()]);
            $this->assertInstanceOf(ConflictException::class, $e);
            return;
        }
        $this->fail('Not refused');
    }

    private function ticket(int $id, ?int $pid = null, string $mergeType = 'visual'): void
    {
        $ticket = new Ticket(['id' => $id, 'number' => "T{$id}", 'pid' => $pid]);
        $ticket->mergeType = $mergeType;
        Ticket::$mockData[$id] = $ticket;
    }

    private function mergeParent(int $id, ?int $pid = null, string $mergeType = 'combine'): void
    {
        $this->ticket($id, $pid, $mergeType);
        Ticket::lookup($id)->mergeParent = true;
    }

    private function controller(): SubticketApiController
    {
        $controller = new SubticketApiController();
        $controller->setTestApiKey(new API(['key' => 'k', 'permissions' => ['can_manage_subtickets' => true]]));

        return $controller;
    }
}
