<?php

declare(strict_types=1);

use ApiEndpoints\Services\AttachmentService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/Services/AttachmentService.php';

/**
 * Attachment download serves files attached to ticket thread entries only.
 */
#[CoversClass(AttachmentService::class)]
class AttachmentScopeTest extends TestCase
{
    /** file_id => objects the file is attached to ('ticket', 'task', 'faq') */
    private const ATTACHED_TO = [
        40 => ['ticket'],
        50 => ['faq'],
        60 => ['task'],
        70 => ['faq', 'ticket'],
    ];

    public static function defineTables(): void
    {
        foreach (
            [
            'ATTACHMENT_TABLE' => 'ost_attachment',
            'THREAD_ENTRY_TABLE' => 'ost_thread_entry',
            'THREAD_TABLE' => 'ost_thread',
            ] as $name => $table
        ) {
            if (!defined($name)) {
                define($name, $table);
            }
        }
    }

    /**
     * Answers the ownership query like the database would: a query limited to
     * ticket threads only finds ticket attachments, an unlimited one finds any.
     */
    public static function attachmentDb(array $attachedTo): callable
    {
        return function (string $sql) use ($attachedTo) {
            if (!preg_match('/file_id\s*=\s*(\d+)/', $sql, $m)) {
                return [];
            }
            $owners = $attachedTo[(int)$m[1]] ?? [];
            $ticketsOnly = (bool)preg_match("/object_type\s*=\s*'T'/", $sql);

            $found = $ticketsOnly ? in_array('ticket', $owners, true) : $owners !== [];

            return $found ? [['1' => 1]] : [];
        };
    }

    protected function setUp(): void
    {
        TestDb::reset();
        AttachmentFile::$mockData = [];
        foreach ([...array_keys(self::ATTACHED_TO), 51] as $id) {
            AttachmentFile::$mockData[$id] = new AttachmentFile([
                'id' => $id, 'name' => "file$id.txt", 'mime_type' => 'text/plain',
                'size' => 4, 'content' => 'data',
            ]);
        }
    }

    protected function tearDown(): void
    {
        TestDb::reset();
    }

    private function downloadCode(int $fileId): int
    {
        try {
            AttachmentService::getInstance()->downloadAttachment($fileId);
            return 200;
        } catch (Exception $e) {
            return $e->getCode();
        }
    }

    #[Test]
    public function ticketAttachmentIsServed(): void
    {
        self::defineTables();
        TestDb::$handler = self::attachmentDb(self::ATTACHED_TO);

        $this->assertSame(200, $this->downloadCode(40));
        $this->assertSame(200, $this->downloadCode(70));
    }

    #[Test]
    public function fileAttachedOnlyToOtherObjectsIsNotServed(): void
    {
        self::defineTables();
        TestDb::$handler = self::attachmentDb(self::ATTACHED_TO);

        $this->assertSame(403, $this->downloadCode(50));
        $this->assertSame(403, $this->downloadCode(60));
    }

    #[Test]
    public function ownershipQueryJoinsTheTicketThread(): void
    {
        self::defineTables();
        TestDb::$handler = self::attachmentDb(self::ATTACHED_TO);

        $this->downloadCode(40);

        $sql = TestDb::$queries[0];
        $this->assertStringContainsString('ost_thread_entry', $sql);
        $this->assertStringContainsString('ost_thread', $sql);
        $this->assertMatchesRegularExpression("/object_type\s*=\s*'T'/", $sql);
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function refusesWhenTableNamesAreUnknown(): void
    {
        $this->assertFalse(defined('ATTACHMENT_TABLE'));

        $this->assertSame(403, $this->downloadCode(51));
        $this->assertSame([], TestDb::$queries);
    }
}
