<?php

declare(strict_types=1);

namespace Lossik\Mikrotik\Ssh\Tests\Live;

use Lossik\DeviceCommunication\TrapException;
use Lossik\Mikrotik\Ssh\SshTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Large;

/**
 * Textual `/export` on the router named by the environment. Large: a root export takes 6–30 s on the emulated
 * router, and creating 300 address-list items is the same fixture as PrintManyRowsLiveTest.
 *
 * The class calls export() with no menu once (the whole configuration). It does not ask the router its version
 * and does not compare two exports.
 */
#[Group('live')]
#[Large]
final class ExportLiveTest extends LiveTestCase
{
    private const NAME = 'lossik-export-user';

    private const PASSWORD = 'z9-export-secret';

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function shapes(): iterable
    {
        yield 'plain' => [false, false];
        yield 'verbose' => [true, false];
        yield 'terse' => [false, true];
        yield 'verbose and terse' => [true, true];
    }

    #[DataProvider('shapes')]
    public function testPppSecretExportHidesThePasswordUnlessAsked(bool $verbose, bool $terse): void
    {
        $this->client()->menu('/ppp/secret')->add([
            'name' => self::NAME,
            'password' => self::PASSWORD,
            'comment' => self::TAG,
        ]);
        $transport = $this->transport();
        if ($terse && version_compare($this->env->chrVersion, '6.40', '<')) {
            // `terse` came with 6.40: the older console refuses the line and the session stays usable
            try {
                $transport->export('/ppp/secret', $verbose, $terse);
                self::fail('TrapException expected');
            } catch (TrapException $e) {
                self::assertStringContainsString('expected end of command', $e->getMessage());
                self::assertTrue($transport->isOpen());
            }

            return;
        }

        $hidden = self::unwrapped($transport->export('/ppp/secret', $verbose, $terse));
        $shown = self::unwrapped($transport->export('/ppp/secret', $verbose, $terse, showSensitive: true));

        self::assertStringContainsString(self::NAME, $hidden);
        self::assertStringNotContainsString(self::PASSWORD, $hidden);
        self::assertStringContainsString(self::PASSWORD, $shown);
    }

    public function testWholeConfigurationStartsWithTheHeaderAndHidesThePassword(): void
    {
        $this->client()->menu('/ppp/secret')->add([
            'name' => self::NAME,
            'password' => self::PASSWORD,
            'comment' => self::TAG,
        ]);

        $text = self::unwrapped($this->patient()->export());

        self::assertStringStartsWith('# ', $text);
        self::assertStringContainsString(self::NAME, $text);
        self::assertStringNotContainsString(self::PASSWORD, $text);
    }

    public function testUnknownMenuIsATrapAndTheNextExportWorks(): void
    {
        $transport = $this->transport();
        try {
            $transport->export('/lossik/nonsense');
            self::fail('TrapException expected');
        } catch (TrapException) {
            self::assertTrue($transport->isOpen());
        }

        $text = $transport->export('/system/identity');

        self::assertStringStartsWith('# ', $text);
    }

    public function testExportOfThreeHundredAddressListItemsContainsEach(): void
    {
        $this->execRaw(
            ':for i from=1 to=300 do={ /ip firewall address-list add list=' . self::LIST
            . ' address=("10.99." . ($i / 250) . "." . ($i % 250 + 1)) comment=("row " . $i) }',
        );
        try {
            $text = self::unwrapped($this->patient()->export('/ip/firewall/address-list'));
        } finally {
            $this->execRaw('/ip firewall address-list remove [find where list=' . self::LIST . ']');
        }

        for ($i = 1; $i <= 300; $i++) {
            self::assertStringContainsString('"row ' . $i . '"', $text);
        }
    }

    /**
     * A session with a longer limit of a reply: the default of the live tests (8 s) is shorter than the export of
     * the whole configuration or of 300 items on the emulated router.
     */
    private function patient(): SshTransport
    {
        return $this->transport(options: $this->env->options(50.0));
    }

    /**
     * The console wraps a long line with `\` and four spaces; joined again, so that a password cut in two is still
     * found and "does not contain" means what it says.
     */
    private static function unwrapped(string $export): string
    {
        return str_replace("\\\r\n    ", '', $export);
    }
}
