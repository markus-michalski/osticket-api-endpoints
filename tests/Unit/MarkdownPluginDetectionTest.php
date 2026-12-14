<?php

use ApiEndpoints\Controllers\ExtendedTicketApiController;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Detection of the Markdown Support plugin: active when its class
 * MarkdownThreadEntryBody exists. The plugin loads that class in bootstrap()
 * only while it is active and its "enabled" setting is on, so an installed
 * or active plugin without it cannot store Markdown.
 *
 * Each test runs in its own process: a declared class cannot be removed again,
 * so a test that declares MarkdownThreadEntryBody would decide the outcome of
 * every later test in the same process.
 */
class MarkdownPluginDetectionTest extends TestCase
{
    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function detectsMarkdownPluginWhenClassExists(): void
    {
        $this->assertFalse(class_exists('MarkdownThreadEntryBody', false));
        eval('class MarkdownThreadEntryBody {}');

        $this->assertTrue($this->createController()->isMarkdownPluginActive());
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function returnsFalseWhenMarkdownPluginNotActive(): void
    {
        $this->assertFalse(class_exists('MarkdownThreadEntryBody', false));

        $this->assertFalse($this->createController()->isMarkdownPluginActive());
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function anActivePluginWithoutItsBodyClassDoesNotCount(): void
    {
        $this->assertFalse(class_exists('MarkdownThreadEntryBody', false));
        $activePlugin = new class {
            public function isActive()
            {
                return true;
            }
        };
        PluginManager::getInstance()->registerPlugin('markdown-support', $activePlugin);
        PluginManager::$extraActive = [$activePlugin];

        $this->assertFalse($this->createController()->isMarkdownPluginActive());
    }

    private function createController(): ExtendedTicketApiController
    {
        require_once __DIR__ . '/../../lib/Controllers/ExtendedTicketApiController.php';
        return new ExtendedTicketApiController();
    }
}
