<?php

/*
 * This file is part of dpi/graph-console.
 *
 * SPDX-License-Identifier: BSD-3-Clause
 * License text: https://spdx.org/licenses/BSD-3-Clause.html
 */

declare(strict_types=1);

namespace Dpi\Graph\Console\Tests\Command;

use Doctrine\DBAL\DriverManager;
use Dpi\Graph\Adapter;
use Dpi\Graph\Adapter\Bridge\Doctrine;
use Dpi\Graph\AdapterGraphStore;
use Dpi\Graph\Console;
use Dpi\Graph\DependencyInjection;
use Dpi\Graph\Id;
use Dpi\Graph\Source;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function Safe\file_get_contents;
use function Safe\json_decode;
use function Safe\rmdir;
use function Safe\unlink;

use Symfony\Component\Console\Tester\CommandTester;

/**
 * Tests graph:bench, on file and SQLite connections.
 */
#[CoversClass(Console\Command\GraphBenchCommand::class)]
#[CoversClass(Console\Bench\PhaseBars::class)]
#[CoversClass(Console\Bench\BenchResult::class)]
#[CoversClass(Console\Bench\OperationResult::class)]
#[CoversClass(Console\Bench\FailedBench::class)]
final class GraphBenchCommandTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/graph-bench-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (['', '/bench'] as $sub) {
            foreach (['nodes.json', 'edges.json', 'paths.json'] as $file) {
                if (is_file($this->dir . $sub . '/' . $file)) {
                    unlink($this->dir . $sub . '/' . $file);
                }
            }
        }
        if (is_dir($this->dir . '/bench')) {
            rmdir($this->dir . '/bench');
        }
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
    }

    /**
     * The bench takes a source.
     */
    public function testSource(): void
    {
        $sources = new DependencyInjection\GraphSourceLocator([
            'demo' => static fn (): Source\DemoData => new Source\DemoData(),
            'generated' => static fn (): Source\Bench\GraphGenerator => new Source\Bench\GraphGenerator(50),
        ]);

        $store = new AdapterGraphStore(new Adapter\File\FileAdapter($this->dir . '/bench'));
        $bench = new CommandTester(new Console\Command\GraphBenchCommand($store, null, $sources));
        self::assertSame(0, $bench->execute(['--source' => 'demo', '--pairs' => '3', '--hops' => '3', '--only' => 'fewestHops']));
        self::assertStringContainsString('Imported demo: 16 nodes', $bench->getDisplay());
        self::assertNotNull($store->loadPath(Id\PathId::of('grand-tour')));
    }

    /**
     * The bench command runs on a file store, reusing the graph.
     */
    public function testSkipLoad(): void
    {
        Source\DemoData::load(new AdapterGraphStore(new Adapter\File\FileAdapter($this->dir)));

        $store = new AdapterGraphStore((new Adapter\File\FileAdapterFactory())->create(new Adapter\Factory\Dsn('file://' . $this->dir)));
        $tester = new CommandTester(new Console\Command\GraphBenchCommand($store));
        self::assertSame(0, $tester->execute(['--skip-load' => true, '--pairs' => '3', '--hops' => '2', '--only' => 'fewestHops,reachable']));

        self::assertStringNotContainsString('Importing', $tester->getDisplay());
        self::assertStringContainsString('fewestHops', $tester->getDisplay());
    }

    /**
     * --json writes the bench results to a JSON file.
     */
    public function testJson(): void
    {
        $store = new AdapterGraphStore(new Adapter\File\FileAdapter($this->dir . '/bench'));
        $sources = new DependencyInjection\GraphSourceLocator(['demo' => static fn (): Source\DemoData => new Source\DemoData()]);
        $tester = new CommandTester(new Console\Command\GraphBenchCommand($store, null, $sources));
        $json = $this->dir . '/bench.json';
        self::assertSame(0, $tester->execute(['--source' => 'demo', '--pairs' => '2', '--hops' => '2', '--only' => 'fewestHops', '--json' => $json]));

        try {
            $bench = json_decode(file_get_contents($json), true);
        } finally {
            unlink($json);
        }
        self::assertIsArray($bench);
        self::assertSame(Adapter\File\FileAdapter::class, $bench['store']);
        self::assertNull($bench['connection']);
        self::assertSame(['demo', 16, 2], [$bench['source'], $bench['nodes'], $bench['pairs']]);
        self::assertArrayHasKey('importSeconds', $bench);
        self::assertIsArray($bench['results']);
        $fewestHops = $bench['results']['fewestHops'] ?? null;
        self::assertIsArray($fewestHops);
        self::assertSame(['cold', 'coldPeakMb', 'p50', 'p95', 'max', 'load', 'peakMb', 'retainedMb', 'shmMb', 'failed', 'error'], array_keys($fewestHops));
        self::assertSame(0, $fewestHops['failed']);
    }

    /**
     * The bench ranks the connections, but not file connections.
     */
    public function testRankingSkipsFile(): void
    {
        $dir = $this->dir;
        $sqlite = static fn (): Doctrine\SqlAdapter => new Doctrine\SqlAdapter(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]));
        $adapters = new DependencyInjection\GraphAdapterLocator([
            'one' => $sqlite,
            'two' => $sqlite,
            'json' => static fn (): Adapter\File\FileAdapter => new Adapter\File\FileAdapter($dir . '/bench'),
        ]);
        $sources = new DependencyInjection\GraphSourceLocator(['demo' => static fn (): Source\DemoData => new Source\DemoData()]);
        $tester = new CommandTester(new Console\Command\GraphBenchCommand(new AdapterGraphStore(new Adapter\File\FileAdapter($dir)), $adapters, $sources));
        self::assertSame(0, $tester->execute(['--source' => 'demo', '--pairs' => '2', '--hops' => '2', '--only' => 'fewestHops,upsertNode', '--include-file' => true]));

        $display = $tester->getDisplay();
        $ranking = substr($display, (int) strpos($display, 'Ranking'));
        // fewestHops, its +filter, upsertNode
        self::assertStringContainsString('Ranking: 2 connections on 3 operations', $ranking);
        self::assertStringContainsString('Not ranked: 1 file or failed connection.', $ranking);
        self::assertMatchesRegularExpression('/^\s*1\s+(one|two)\s+\d+\.\d\dx/m', $ranking, 'a row per connection, by place');
        self::assertMatchesRegularExpression('/^\s*2\s+(one|two)\s+\d+\.\d\dx/m', $ranking);
        self::assertDoesNotMatchRegularExpression('/^\s*\d\s+json\s/m', $ranking);
        self::assertStringContainsString('Fastest: overall ', $ranking);
    }

    /**
     * The bench skips file connections unless asked or named.
     */
    public function testIncludeFile(): void
    {
        $dir = $this->dir;
        $adapters = new DependencyInjection\GraphAdapterLocator([
            'sqlite' => static fn (): Doctrine\SqlAdapter => new Doctrine\SqlAdapter(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true])),
            'json' => static fn (): Adapter\File\FileAdapter => new Adapter\File\FileAdapter($dir . '/bench'),
        ]);
        $sources = new DependencyInjection\GraphSourceLocator(['demo' => static fn (): Source\DemoData => new Source\DemoData()]);
        $tester = new CommandTester(new Console\Command\GraphBenchCommand(new AdapterGraphStore(new Adapter\File\FileAdapter($dir)), $adapters, $sources));
        $options = ['--source' => 'demo', '--pairs' => '2', '--hops' => '2', '--only' => 'fewestHops'];

        self::assertSame(0, $tester->execute($options));
        self::assertStringContainsString('Skipping the file connection json', $tester->getDisplay());
        self::assertMatchesRegularExpression('/^ sqlite\n/m', $tester->getDisplay());
        self::assertDoesNotMatchRegularExpression('/^ json\n/m', $tester->getDisplay());

        self::assertSame(0, $tester->execute(['connection' => 'json'] + $options));
        self::assertStringNotContainsString('Skipping', $tester->getDisplay());
        self::assertStringContainsString('Imported demo', $tester->getDisplay());
    }

    /**
     * The bench runs every connection and reports a connection that fails.
     */
    public function testConnectionFails(): void
    {
        $dir = $this->dir;
        $adapters = new DependencyInjection\GraphAdapterLocator([
            'file' => static fn (): Adapter\File\FileAdapter => new Adapter\File\FileAdapter($dir . '/bench'),
            'broken' => static fn (): Adapter\File\FileAdapter => throw new \RuntimeException('connection refused', 0, new \RuntimeException('port 6379 closed')),
        ]);
        $sources = new DependencyInjection\GraphSourceLocator(['demo' => static fn (): Source\DemoData => new Source\DemoData()]);
        $tester = new CommandTester(new Console\Command\GraphBenchCommand(new AdapterGraphStore(new Adapter\File\FileAdapter($dir)), $adapters, $sources));
        self::assertSame(1, $tester->execute(['--source' => 'demo', '--pairs' => '2', '--hops' => '2', '--only' => 'fewestHops', '--include-file' => true]));

        $display = $tester->getDisplay();
        // not a terminal: a line per connection and phase, no bars
        self::assertStringNotContainsString('[=', $display);
        self::assertMatchesRegularExpression('/^ file\n   Connecting\n/m', $display);
        self::assertMatchesRegularExpression('/^ broken\n   Connecting\n/m', $display);
        self::assertStringContainsString('Importing nodes', $display);
        self::assertStringContainsString('Imported demo: 16 nodes', $display);
        // with its cause
        self::assertStringContainsString('connection refused port 6379 closed', $display);
        self::assertStringNotContainsString('Ranking', $display, 'one connection left: nothing to rank it against');
        self::assertNotNull((new AdapterGraphStore(new Adapter\File\FileAdapter($dir . '/bench')))->loadPath(Id\PathId::of('grand-tour')));

        $this->expectExceptionMessage('The connection must be one of [file, broken], got "nope"');
        $tester->execute(['connection' => 'nope']);
    }
}
