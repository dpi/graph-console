<?php

/*
 * This file is part of dpi/graph-console.
 *
 * SPDX-License-Identifier: BSD-3-Clause
 * License text: https://spdx.org/licenses/BSD-3-Clause.html
 */

declare(strict_types=1);

namespace Dpi\Graph\Console\Tests\Command;

use Dpi\Graph\Adapter;
use Dpi\Graph\AdapterGraphStore;
use Dpi\Graph\Console;
use Dpi\Graph\DependencyInjection;
use Dpi\Graph\Source;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function Safe\rmdir;
use function Safe\unlink;

use Symfony\Component\Console\Tester\CommandTester;

/**
 * Tests graph:reset, on file connections.
 */
#[CoversClass(Console\Command\GraphResetCommand::class)]
final class GraphResetCommandTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/graph-reset-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (['mine', ''] as $namespace) {
            $dir = rtrim("{$this->dir}/{$namespace}", '/');
            foreach (['nodes.json', 'edges.json', 'paths.json'] as $file) {
                if (is_file("{$dir}/{$file}")) {
                    unlink("{$dir}/{$file}");
                }
            }
            if (is_dir($dir)) {
                rmdir($dir);
            }
        }
    }

    /**
     * The reset deletes the graph of the connection.
     */
    public function testReset(): void
    {
        $this->seeded(null);
        $tester = new CommandTester($this->command());

        self::assertSame(0, $tester->execute(['connection' => 'file'], ['interactive' => false]));
        self::assertStringContainsString('Deleted the graph of file: 16 nodes and 23 edges.', $tester->getDisplay());
        self::assertSame(0, $this->counts(null)->nodes());
        self::assertSame(0, $this->counts(null)->edges());
    }

    /**
     * Deletes the graph of a namespace only.
     *
     * The graph of the default namespace is kept, and a namespace with no graph
     * fails.
     */
    public function testResetNamespace(): void
    {
        $this->seeded(null);
        $this->seeded('mine');
        $tester = new CommandTester($this->command());

        self::assertSame(0, $tester->execute(['connection' => 'file', '--namespace' => 'mine'], ['interactive' => false]));
        self::assertStringContainsString('Deleted the graph of file, namespace mine: 16 nodes and 23 edges.', $tester->getDisplay());
        self::assertSame(0, $this->counts('mine')->nodes());
        self::assertSame(16, $this->counts(null)->nodes());

        self::assertSame(1, $tester->execute(['connection' => 'file', '--namespace' => 'other'], ['interactive' => false]));
        self::assertStringContainsString('has no graph in the namespace other', $tester->getDisplay());
        self::assertSame(2, $tester->execute(['connection' => 'file', '--namespace' => 'Not one'], ['interactive' => false]));
        self::assertSame(16, $this->counts(null)->nodes());
    }

    /**
     * The reset asks first.
     */
    public function testConfirm(): void
    {
        $this->seeded(null);
        $tester = new CommandTester($this->command());

        $tester->setInputs(['no']);
        self::assertSame(1, $tester->execute(['connection' => 'file']));
        self::assertStringContainsString('Delete the graph of file (16 nodes and 23 edges)?', $tester->getDisplay());
        self::assertSame(16, $this->counts(null)->nodes());

        $tester->setInputs(['yes']);
        self::assertSame(0, $tester->execute(['connection' => 'file']));
        self::assertSame(0, $this->counts(null)->nodes());
    }

    /**
     * The reset needs a connection it has.
     */
    public function testUnknownConnection(): void
    {
        $tester = new CommandTester($this->command());

        self::assertSame(2, $tester->execute(['connection' => 'none'], ['interactive' => false]));
        self::assertStringContainsString("There is no connection 'none': file", $tester->getDisplay());
    }

    private function command(): Console\Command\GraphResetCommand
    {
        $dir = $this->dir;

        return new Console\Command\GraphResetCommand(new DependencyInjection\GraphAdapterLocator(['file' => static fn (): Adapter\File\FileAdapter => new Adapter\File\FileAdapter($dir)]));
    }

    /**
     * Loads the demo data into a namespace of the file connection.
     *
     * @param string|null $namespace
     *   null for the default namespace
     */
    private function seeded(?string $namespace): void
    {
        $graph = (new AdapterGraphStore(new Adapter\File\FileAdapter($this->dir)))->withNamespace($namespace);
        $graph->ensureSchema();
        Source\GraphSourceLoader::load(new Source\DemoData(), $graph);
    }

    /**
     * The counts of a namespace, read again from the files.
     */
    private function counts(?string $namespace): Adapter\GraphCounts
    {
        return (new Adapter\File\FileAdapter($this->dir))->withNamespace($namespace)->counts();
    }
}
