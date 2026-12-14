<?php

use ApiEndpoints\Controllers\ExtendedTicketApiController;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Detection of the Markdown Support plugin: active when its class
 * MarkdownThreadEntryBody exists, otherwise when PluginManager returns an
 * active plugin instance.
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

        $controller = $this->createController();
        PluginManager::getInstance()->registerPlugin('markdown-support', null);

        $this->assertTrue($controller->isMarkdownPluginActive());
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function returnsFalseWhenMarkdownPluginNotActive(): void
    {
        $this->assertFalse(class_exists('MarkdownThreadEntryBody', false));

        $controller = $this->createController();
        PluginManager::getInstance()->registerPlugin('markdown-support', null);

        $this->assertFalse($controller->isMarkdownPluginActive());
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function checksPluginManagerAsSecondOption(): void
    {
        $this->assertFalse(class_exists('MarkdownThreadEntryBody', false));

        $controller = $this->createController();
        $mockPlugin = new class {
            public function isActive()
            {
                return true;
            }
        };
        PluginManager::getInstance()->registerPlugin('markdown-support', $mockPlugin);

        $this->assertTrue($controller->isMarkdownPluginActive());
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function returnsFalseWhenPluginExistsButNotActive(): void
    {
        $this->assertFalse(class_exists('MarkdownThreadEntryBody', false));

        $controller = $this->createController();
        $mockPlugin = new class {
            public function isActive()
            {
                return false;
            }
        };
        PluginManager::getInstance()->registerPlugin('markdown-support', $mockPlugin);

        $this->assertFalse($controller->isMarkdownPluginActive());
    }

    private function createController(): ExtendedTicketApiController
    {
        require_once __DIR__ . '/../../lib/Controllers/ExtendedTicketApiController.php';
        return new ExtendedTicketApiController();
    }
}
