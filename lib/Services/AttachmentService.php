<?php

/**
 * Attachment Service
 *
 * Handles attachment download with security validation.
 * Serves a file only if it is attached to a thread entry of a ticket.
 */

declare(strict_types=1);

namespace ApiEndpoints\Services;

require_once __DIR__ . '/../Exceptions.php';

use ApiEndpoints\Exceptions\ForbiddenException;
use ApiEndpoints\Exceptions\NotFoundException;
use ApiEndpoints\Exceptions\ValidationException;
use AttachmentFile;
use RuntimeException;

class AttachmentService
{
    /**
     * Download attachment by file ID
     *
     * Security: Verifies the file belongs to a ticket attachment
     * before returning content. Prevents arbitrary file access.
     *
     * @param int $fileId The file ID from ost_file table
     * @return array {file_id, filename, mime_type, size, content (base64)}
     * @throws ValidationException 400 if file ID invalid
     * @throws ForbiddenException 403 if file not linked to a ticket attachment
     * @throws NotFoundException 404 if file not found
     * @throws RuntimeException if file content cannot be read (answered as 500)
     */
    public function downloadAttachment(int $fileId): array
    {
        if ($fileId < 1) {
            throw new ValidationException('Invalid file ID');
        }

        if (!$this->isTicketAttachment($fileId)) {
            throw new ForbiddenException('Attachment not accessible');
        }

        // Load file object
        $file = AttachmentFile::lookup($fileId);
        if (!$file) {
            throw new NotFoundException('File not found');
        }

        // Read file content (safe for files up to ~10 MB)
        $content = $file->getData();
        if ($content === false || $content === null) {
            throw new RuntimeException('Failed to read file content');
        }

        return [
            'file_id' => (int)$file->getId(),
            'filename' => $file->getName(),
            'mime_type' => $file->getMimeType(),
            'size' => (int)$file->getSize(),
            'content' => base64_encode($content),
        ];
    }

    /**
     * Whether the file is attached to a thread entry of a ticket
     *
     * Files attached to other objects (tasks, FAQs, canned responses) are
     * not served. Without the table names nothing can be verified, so the
     * check fails closed.
     *
     * @param int $fileId The file ID
     * @return bool
     */
    private function isTicketAttachment(int $fileId): bool
    {
        if (!defined('ATTACHMENT_TABLE') || !defined('THREAD_ENTRY_TABLE') || !defined('THREAD_TABLE')) {
            return false;
        }

        $sql = sprintf(
            "SELECT 1 FROM %s a"
            . " JOIN %s e ON e.id = a.object_id"
            . " JOIN %s t ON t.id = e.thread_id"
            . " WHERE a.file_id = %d AND a.type = 'H' AND t.object_type = 'T'"
            . " LIMIT 1",
            ATTACHMENT_TABLE,
            THREAD_ENTRY_TABLE,
            THREAD_TABLE,
            $fileId
        );
        $result = db_query($sql);

        return $result && db_fetch_array($result);
    }

    // =========================================================================
    // Singleton Pattern
    // =========================================================================

    private static ?self $instance = null;

    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }
}
