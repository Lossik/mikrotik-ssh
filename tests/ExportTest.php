<?php

declare(strict_types=1);

namespace Lossik\Mikrotik\Ssh\Tests;

use Lossik\DeviceCommunication\ConnectionException;
use Lossik\DeviceCommunication\ProtocolException;
use Lossik\DeviceCommunication\TrapException;
use Lossik\DeviceCommunication\UnsupportedOperationException;
use Lossik\Mikrotik\Ssh\IncompleteExportException;
use Lossik\Mikrotik\Ssh\SshTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `/export` against a fake channel. The fixtures are the console text with LF and the probe marker on the last line;
 * the test turns them into CRLF and uses the transport's marker.
 */
final class ExportTest extends TestCase
{
    private const MARKER = 'probe';

    private const VERSION = ':put [/system resource get version]';

    /**
     * @return iterable<string, array{?string, bool, bool, string, string}>
     */
    public static function exports(): iterable
    {
        yield 'whole configuration' => [null, false, false, '/export hide-sensitive', '7.24.5-export'];
        yield 'slash is the whole configuration' => ['/', false, false, '/export hide-sensitive', '7.24.5-export'];
        yield 'menu written with spaces' => [
            'ppp secret',
            false,
            false,
            '/ppp secret export hide-sensitive',
            '7.24.5-export-ppp-secret',
        ];
        yield 'verbose and terse' => [
            '/ppp/secret',
            true,
            true,
            '/ppp secret export verbose terse hide-sensitive',
            '7.24.5-export-ppp-secret',
        ];
    }

    #[DataProvider('exports')]
    public function testExportReturnsTheConsoleTextWithoutTheMarkerLine(
        ?string $menu,
        bool $verbose,
        bool $terse,
        string $line,
        string $fixture,
    ): void {
        [$output, $text] = self::recorded($fixture);
        $ssh = new FakeSsh([$output]);

        self::assertSame($text, self::transport($ssh)->export($menu, $verbose, $terse));
        self::assertSame([$line . '; :put "probe"'], $ssh->commands);
    }

    public function testSecretsAreHiddenWithoutAskingForTheVersion(): void
    {
        $ssh = new FakeSsh(["# \r\nprobe\r\n"]);

        self::transport($ssh)->export();

        self::assertSame(['/export hide-sensitive; :put "probe"'], $ssh->commands);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function shownSecrets(): iterable
    {
        yield '6.x has no flag for it' => ['6.49.18 (stable)', '/export; :put "probe"'];
        yield '7.x' => ['7.24.5 (stable)', '/export show-sensitive; :put "probe"'];
        yield 'unreadable version' => ['not a version', '/export show-sensitive; :put "probe"'];
    }

    #[DataProvider('shownSecrets')]
    public function testShownSecretsFollowTheVersionWhichIsAskedOnce(string $version, string $line): void
    {
        $reply = "# \r\nprobe\r\n";
        $ssh = new FakeSsh([$version . "\r\n", $reply, $reply]);
        $transport = self::transport($ssh);

        $transport->export(showSensitive: true);
        $transport->export(showSensitive: true);

        self::assertSame([self::VERSION, $line, $line], $ssh->commands);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusals(): iterable
    {
        yield 'bad command name' => [
            "bad command name lossik (line 1 column 2)\r\n",
            'bad command name lossik (line 1 column 2)',
        ];
        yield 'expected end of command' => [
            "expected end of command (line 1 column 9)\r\n",
            'expected end of command (line 1 column 9)',
        ];
    }

    #[DataProvider('refusals')]
    public function testRefusedLineIsATrapAndTheTransportStaysOpen(string $output, string $message): void
    {
        $ssh = new FakeSsh([$output]);
        $transport = self::transport($ssh);
        try {
            $transport->export();
            self::fail('TrapException expected');
        } catch (TrapException $e) {
            self::assertSame($message, $e->getMessage());
            self::assertNotInstanceOf(IncompleteExportException::class, $e);
            self::assertTrue($transport->isOpen());
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unfinished(): iterable
    {
        $cut = 'The export ended before the marker';
        yield 'the header line only' => ["# 2026-12-23 19:31:28 by RouterOS 7.24.5\r\n", $cut];
        yield 'more lines than a refusal has' => ["warning\r\nsecret=hidden\r\n", $cut];
        yield 'empty' => ['', $cut];
        yield 'the marker alone' => ["probe\r\n", 'The export has no header'];
    }

    /** The message is fixed: a part of an export can hold secrets. */
    #[DataProvider('unfinished')]
    public function testReplyThatIsNotAWholeExportClosesTheTransport(string $output, string $message): void
    {
        $transport = self::transport(new FakeSsh([$output]));
        try {
            $transport->export();
            self::fail('ProtocolException expected');
        } catch (ProtocolException $e) {
            self::assertSame($message, $e->getMessage());
            self::assertFalse($transport->isOpen());
        }
    }

    public function testErrorExportingLinesMakeTheExportIncomplete(): void
    {
        $first = '#error exporting "/ip/address" (timeout)';
        $second = '#error exporting "/system/script" (timeout)';
        $partial = "# 2026-12-23 19:31:28 by RouterOS 7.24.5\r\n"
            . $first . "\r\n"
            . "/ip service\r\n"
            . "set api disabled=no\r\n"
            . $second . "\r\n";
        $transport = self::transport(new FakeSsh([$partial . "probe\r\n"]));
        try {
            $transport->export();
            self::fail('IncompleteExportException expected');
        } catch (IncompleteExportException $e) {
            self::assertSame($first . "\n" . $second, $e->getMessage());
            self::assertSame([['message' => $first], ['message' => $second]], $e->traps());
            self::assertSame($partial, $e->export);
            self::assertTrue($transport->isOpen());
        }
    }

    public function testTheSameWordsInAWrappedValueAreNotAnError(): void
    {
        $export = "# 2026-12-23 19:31:28 by RouterOS 7.24.5\r\n"
            . "/ip firewall address-list\r\n"
            . "add comment=\"see \\\r\n"
            . "    #error exporting \\\"/ip/address\\\" (timeout)\" list=lossik\r\n";

        self::assertSame($export, self::transport(new FakeSsh([$export . "probe\r\n"]))->export());
    }

    public function testMenuThatCannotBeALineSendsNothing(): void
    {
        $ssh = new FakeSsh(["7.24.5 (stable)\r\n", "probe\r\n"]);
        $transport = self::transport($ssh);
        try {
            $transport->export('not a menu!', showSensitive: true);
            self::fail('UnsupportedOperationException expected');
        } catch (UnsupportedOperationException) {
            self::assertSame([], $ssh->commands);
            self::assertTrue($transport->isOpen());
        }
    }

    public function testClosedTransportThrowsBeforeAnythingIsSent(): void
    {
        $ssh = new FakeSsh(["probe\r\n"]);
        $transport = self::transport($ssh);
        $transport->close();
        try {
            $transport->export('/ip/address', showSensitive: true);
            self::fail('ConnectionException expected');
        } catch (ConnectionException) {
            self::assertSame([], $ssh->commands);
        }
    }

    /** @return array{string, string} the console reply, and the export text it carries */
    private static function recorded(string $name): array
    {
        $path = __DIR__ . '/Fixtures/console/' . $name . '.txt';
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new \RuntimeException('Missing fixture ' . $path);
        }
        $end = "lossik-probe-end\n";
        if (!str_ends_with($raw, $end)) {
            throw new \RuntimeException('Fixture ' . $name . ' does not end with the probe marker');
        }
        $text = str_replace("\n", "\r\n", substr($raw, 0, -strlen($end)));

        return [$text . self::MARKER . "\r\n", $text];
    }

    private static function transport(FakeSsh $ssh): SshTransport
    {
        $reflection = new \ReflectionClass(SshTransport::class);
        $transport = $reflection->newInstanceWithoutConstructor();
        foreach (['ssh' => $ssh, 'marker' => self::MARKER, 'charset' => 'UTF-8'] as $name => $value) {
            $property = $reflection->getProperty($name);
            $property->setValue($transport, $value);
        }

        return $transport;
    }
}
