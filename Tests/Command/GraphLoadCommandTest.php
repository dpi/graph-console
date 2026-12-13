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
use Dpi\Graph\Console;
use Dpi\Graph\DependencyInjection;
use Dpi\Graph\Source;
use Dpi\Graph\Support;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function Safe\file_get_contents;
use function Safe\rmdir;
use function Safe\unlink;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Tests graph:load, on file connections.
 */
#[CoversClass(Console\Command\GraphLoadCommand::class)]
#[CoversClass(Console\Command\AbstractGraphLoadCommand::class)]
#[CoversClass(Console\Load\LoadReport::class)]
#[CoversClass(Console\Load\LoadResult::class)]
final class GraphLoadCommandTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/graph-commands-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (['nodes.json', 'edges.json', 'paths.json'] as $file) {
            if (is_file($this->dir . '/' . $file)) {
                unlink($this->dir . '/' . $file);
            }
        }
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
    }

    /**
     * The load command writes the files.
     */
    public function testLoad(): void
    {
        $dir = $this->dir;
        $command = new Console\Command\GraphLoadCommand(new DependencyInjection\GraphAdapterLocator(['file' => static fn (): Adapter\File\FileAdapter => new Adapter\File\FileAdapter($dir)]), self::sources());

        self::assertSame(0, (new CommandTester($command))->execute(['--reset' => true]));
        self::assertCount(16, $this->read('nodes.json'));
        self::assertCount(23, $this->read('edges.json'));
        self::assertCount(1, $this->read('paths.json'));
    }

    /**
     * The load command loads into a namespace.
     */
    public function testNamespace(): void
    {
        $dir = $this->dir;
        $command = new Console\Command\GraphLoadCommand(new DependencyInjection\GraphAdapterLocator(['file' => static fn (): Adapter\File\FileAdapter => new Adapter\File\FileAdapter($dir)]), self::sources());
        $tester = new CommandTester($command);

        self::assertSame(0, $tester->execute(['--namespace' => 'mine'], ['decorated' => false]));
        self::assertStringContainsString('namespace mine', $tester->getDisplay());
        self::assertCount(16, $this->read('mine/nodes.json'));
        self::assertFileDoesNotExist($this->dir . '/nodes.json');

        (new Adapter\File\FileAdapter($dir))->withNamespace('mine')->drop();
        self::assertDirectoryDoesNotExist($this->dir . '/mine');

        // the adapter of each connection refuses a namespace the adapter does
        // not accept, which fails the connection
        self::assertSame(1, $tester->execute(['--namespace' => 'Not one'], ['decorated' => false]));
        self::assertStringContainsString('A graph namespace here is', $tester->getDisplay());
    }

    /**
     * The load command loads into every connection, or the connection named.
     */
    public function testConnection(): void
    {
        $dir = $this->dir;
        $command = new Console\Command\GraphLoadCommand(new DependencyInjection\GraphAdapterLocator([
            'one' => static fn (): Adapter\File\FileAdapter => new Adapter\File\FileAdapter("{$dir}/one"),
            'two' => static fn (): Adapter\File\FileAdapter => (new Adapter\File\FileAdapterFactory())->create(new Adapter\Factory\Dsn("file://{$dir}/two")),
        ]), self::sources());
        $tester = new CommandTester($command);

        self::assertSame(0, $tester->execute(['connection' => 'two'], ['decorated' => false]));
        self::assertFileExists($this->dir . '/two/nodes.json');
        self::assertFileDoesNotExist($this->dir . '/one/nodes.json');

        // progress bars in a terminal; elsewhere no bars, since every redraw of
        // a bar would stay in the output: only the report, a row per connection
        self::assertSame(0, $tester->execute([], ['decorated' => true]));
        self::assertMatchesRegularExpression('/Connections 2\/2 \[=+\] 100%/', $tester->getDisplay());
        self::assertFileExists($this->dir . '/one/nodes.json');
        self::assertSame(0, $tester->execute([], ['decorated' => false]));
        self::assertStringNotContainsString('[=', $tester->getDisplay());
        self::assertMatchesRegularExpression('/^ +connection +source .+\n.+\n +one +demo +16 +23 +1 .+ ok +\n +two +demo +16 +23 +1 .+ ok +\n/m', $tester->getDisplay());
        self::assertStringContainsString('demo into one (FileAdapter), two (FileAdapter): 32 nodes', $tester->getDisplay());

        unlink($this->dir . '/one/nodes.json');
        unlink($this->dir . '/one/edges.json');
        unlink($this->dir . '/one/paths.json');
        rmdir($this->dir . '/one');
        unlink($this->dir . '/two/nodes.json');
        unlink($this->dir . '/two/edges.json');
        unlink($this->dir . '/two/paths.json');
        rmdir($this->dir . '/two');
    }

    /**
     * The load takes a source.
     */
    public function testSource(): void
    {
        $dir = $this->dir;
        $sources = new DependencyInjection\GraphSourceLocator([
            'demo' => static fn (): Source\DemoData => new Source\DemoData(),
            'generated' => static fn (): Source\Bench\GraphGenerator => new Source\Bench\GraphGenerator(50),
        ]);

        $seed = new CommandTester(new Console\Command\GraphLoadCommand(new DependencyInjection\GraphAdapterLocator(['file' => static fn (): Adapter\File\FileAdapter => new Adapter\File\FileAdapter($dir)]), $sources));
        self::assertSame(0, $seed->execute(['--source' => 'generated']));
        self::assertMatchesRegularExpression('/^ +generated +50 +200 +[\d.]+s +[\d,-]+ +ok/m', $seed->getDisplay());
        self::assertDoesNotMatchRegularExpression('/ paths /', $seed->getDisplay(), 'No paths, no column of them');
        self::assertStringContainsString('generated into file (FileAdapter): 50 nodes and 200 edges in', $seed->getDisplay());

        $this->expectExceptionMessage('The graph source must be one of [demo, generated], got "nope"');
        $seed->execute(['--source' => 'nope']);
    }

    /**
     * The data bar of a step source counts the steps, then the edges.
     */
    public function testSteps(): void
    {
        $dir = $this->dir;
        $sources = new DependencyInjection\GraphSourceLocator(['stepped' => static fn (): Console\Tests\Fixtures\StepDemoData => new Console\Tests\Fixtures\StepDemoData()]);
        $tester = new CommandTester(new Console\Command\GraphLoadCommand(new DependencyInjection\GraphAdapterLocator(['file' => static fn (): Adapter\File\FileAdapter => new Adapter\File\FileAdapter($dir)]), $sources));

        self::assertSame(0, $tester->execute(['--source' => 'stepped', '--reset' => true], ['decorated' => true]));
        $display = $tester->getDisplay();
        self::assertStringContainsString('stepped: loading cities', $display);
        // 4 steps and 23 edges, not the 1 node the source estimates, and the
        // total stays the same
        self::assertMatchesRegularExpression('/Data +0\/27 /', $display);
        self::assertMatchesRegularExpression('/Data +27\/27 \[=+\] 100%/', $display);
        self::assertDoesNotMatchRegularExpression('/Data +\d+\/(?!27 )\d+/', $display);
        self::assertCount(16, $this->read('nodes.json'));
    }

    /**
     * The load refuses files of the same format.
     */
    public function testSameFormat(): void
    {
        $dir = $this->dir;
        $sources = new DependencyInjection\GraphSourceLocator(['json' => static fn (): Source\File\FileSource => new Source\File\FileSource($dir)]);
        $seed = new CommandTester(new Console\Command\GraphLoadCommand(new DependencyInjection\GraphAdapterLocator(['json' => static fn (): Adapter\File\FileAdapter => new Adapter\File\FileAdapter($dir)]), $sources));

        self::assertSame(1, $seed->execute(['connection' => 'json', '--source' => 'json']));
        self::assertStringContainsString('Cannot seed a file connection from the json source: both are the same format', $seed->getDisplay());
    }

    /**
     * The load command rejects an unknown connection.
     */
    public function testUnknownConnection(): void
    {
        $dir = $this->dir;
        $command = new Console\Command\GraphLoadCommand(new DependencyInjection\GraphAdapterLocator(['file' => static fn (): Adapter\File\FileAdapter => new Adapter\File\FileAdapter($dir)]), self::sources());

        $this->expectExceptionMessage('The connection must be one of [file], got "nope"');
        (new CommandTester($command))->execute(['connection' => 'nope']);
    }

    /**
     * A command that routes the log messages has `--logs`.
     *
     * While the progress bars show, the log messages go to a section below the
     * bars with `--logs`, or are discarded without `--logs`, and are sent back
     * once the bars are done. Without bars, the command does not route the log
     * messages.
     */
    public function testLogs(): void
    {
        $dir = $this->dir;
        $adapters = new DependencyInjection\GraphAdapterLocator(['file' => static fn (): Adapter\File\FileAdapter => new Adapter\File\FileAdapter($dir)]);
        self::assertFalse((new Console\Command\GraphLoadCommand($adapters, self::sources()))->getDefinition()->hasOption('logs'));

        $command = new class($adapters) extends Console\Command\AbstractGraphLoadCommand {
            /**
             * @var list<string>
             */
            public array $calls = [];

            protected function source(InputInterface $input): Source\GraphSourceInterface
            {
                return new Source\DemoData();
            }

            protected function routesLogs(): bool
            {
                return true;
            }

            protected function logTo(?OutputInterface $logs): void
            {
                $this->calls[] = null === $logs ? 'nowhere' : 'section';
                $logs?->writeln('A log message.');
            }

            protected function restoreLogs(OutputInterface $output): void
            {
                $this->calls[] = 'restored';
            }
        };

        $tester = new CommandTester($command);
        self::assertSame(0, $tester->execute(['--reset' => true, '--logs' => true], ['decorated' => true, 'capture_stderr_separately' => true]));
        self::assertSame(['section', 'restored'], $command->calls);
        self::assertStringContainsString('A log message.', $tester->getDisplay());

        $command->calls = [];
        self::assertSame(0, $tester->execute(['--reset' => true], ['decorated' => true, 'capture_stderr_separately' => true]));
        self::assertSame(['nowhere', 'restored'], $command->calls);

        $command->calls = [];
        self::assertSame(0, $tester->execute(['--reset' => true, '--logs' => true]));
        self::assertSame([], $command->calls, 'No bars, nothing to keep the messages off');
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function read(string $file): array
    {
        return Support\Value::maps(json_decode(file_get_contents($this->dir . "/{$file}"), true, flags: \JSON_THROW_ON_ERROR));
    }

    private static function sources(): DependencyInjection\GraphSourceLocator
    {
        return new DependencyInjection\GraphSourceLocator(['demo' => static fn (): Source\DemoData => new Source\DemoData()]);
    }
}
