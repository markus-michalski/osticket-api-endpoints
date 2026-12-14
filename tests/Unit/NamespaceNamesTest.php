<?php

declare(strict_types=1);

use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Inside a namespace, a class name without a leading backslash or a `use`
 * line means a class of that namespace, never a global one. A missing
 * import does not fail where the name is declared: `catch (Exception $e)`
 * and `instanceof` simply never match, `new` and `extends` are fatal only
 * when they run. This test resolves every class name of the plugin's files
 * the way PHP does and checks that the class exists.
 */
class NamespaceNamesTest extends TestCase
{
    /**
     * @return list<string>
     */
    private function pluginFiles(): array
    {
        $root = dirname(__DIR__, 2);
        $files = [$root . '/class.ApiEndpointsPlugin.php', $root . '/config.php'];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/lib'));
        foreach ($iterator as $file) {
            if ($file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function everyClassNameOfThePluginResolvesToAClass(): void
    {
        $root = dirname(__DIR__, 2);
        require_once $root . '/class.ApiEndpointsPlugin.php';
        require_once $root . '/config.php';
        foreach ($this->pluginFiles() as $file) {
            // The global entry point for leftover scripts of 2.x declares a
            // global class of its own; it is checked by its own test
            if ($file !== $root . '/lib/ApiBootstrap.php') {
                require_once $file;
            }
        }

        // Classes of other plugins, written with a leading backslash and
        // loaded only when that plugin is active
        $optional = ['WildcardApiController'];

        $parser = (new ParserFactory())->createForHostVersion();
        $unresolved = [];
        foreach ($this->pluginFiles() as $file) {
            $traverser = new NodeTraverser();
            $traverser->addVisitor(new NameResolver());
            $collector = new class extends NodeVisitorAbstract {
                /** @var list<array{string, int}> */
                public array $names = [];

                public function enterNode(Node $node)
                {
                    // The name of a function call or constant is no class name
                    if (
                        ($node instanceof Node\Expr\FuncCall || $node instanceof Node\Expr\ConstFetch)
                        && $node->name instanceof Node\Name
                    ) {
                        $node->name->setAttribute('notAClass', true);
                    }
                    if ($node instanceof Node\Name\FullyQualified && !$node->getAttribute('notAClass')) {
                        $this->names[] = [$node->toString(), $node->getStartLine()];
                    }

                    return null;
                }
            };
            $traverser->addVisitor($collector);
            $traverser->traverse($parser->parse((string)file_get_contents($file)));

            foreach ($collector->names as [$name, $line]) {
                if (in_array(strtolower($name), ['self', 'static', 'parent'], true) || in_array($name, $optional, true)) {
                    continue;
                }
                if (!class_exists($name) && !interface_exists($name) && !enum_exists($name) && !trait_exists($name)) {
                    $unresolved[] = sprintf('%s:%d %s', substr($file, strlen($root) + 1), $line, $name);
                }
            }
        }

        $this->assertSame([], $unresolved, "Class names that do not resolve (missing `use` line?):\n" . implode("\n", $unresolved));
    }
}
