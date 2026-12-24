<?php

declare(strict_types=1);

namespace Lossik\Mikrotik\Ssh\Tests\Docker;

use Lossik\DeviceCommunication\ConnectionException;
use Lossik\Mikrotik\Ssh\Connector;
use Lossik\Mikrotik\Ssh\FileTransfer;
use Lossik\Mikrotik\Ssh\HostKeyException;
use Lossik\Mikrotik\Ssh\PasswordFirstSsh2;
use Lossik\Mikrotik\Ssh\SshOptions;
use Lossik\Mikrotik\Ssh\SshTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Medium;
use PHPUnit\Framework\TestCase;

/**
 * SshOptions::$fingerprints against the OpenSSH of tools/sshd/start.sh, which has keys of several types; phpseclib
 * negotiates the Ed25519 one. The expected fingerprints are what ssh-keygen says of the server's key files.
 */
#[Group('docker')]
#[Medium]
final class HostKeyTest extends TestCase
{
    private const FOREIGN = 'SHA256:ungWv48Bz+pBQUDeXa4iI7ADYaOWF3qctBD/YfIAFa0';

    /**
     * @return iterable<string, array{class-string<SshTransport|FileTransfer>, string}>
     */
    public static function refusedPins(): iterable
    {
        foreach (['console' => SshTransport::class, 'files' => FileTransfer::class] as $name => $session) {
            yield $name . ', a foreign key' => [$session, 'foreign'];
            yield $name . ', a key of the server that was not negotiated' => [$session, 'SSHD_RSA_SHA256'];
        }
    }

    /**
     * @param class-string<SshTransport|FileTransfer> $session
     */
    #[DataProvider('refusedPins')]
    public function testServerWithAnotherKeyIsGivenNeitherNameNorPassword(string $session, string $pin): void
    {
        $sshd = Sshd::settings();
        $options = new SshOptions(
            port: (int) $sshd['SSHD_PORT'],
            fingerprint: $pin === 'foreign' ? self::FOREIGN : $sshd[$pin],
        );
        $before = Sshd::logSize();

        try {
            $session::connect('127.0.0.1', $sshd['SSHD_USER'], $sshd['SSHD_PASS'], $options);
            self::fail('Connected to a server whose host key is not the pinned one');
        } catch (HostKeyException $e) {
            self::assertSame($sshd['SSHD_ED25519_SHA256'], $e->fingerprint);
            self::assertStringContainsString('ssh-ed25519 key ' . $sshd['SSHD_ED25519_SHA256'], $e->getMessage());
        }

        // every authentication request, `none` included, would be logged ahead of the end of the connection
        self::assertStringNotContainsString('userauth-request', Sshd::logOfClosedConnection($before));
    }

    /**
     * @return iterable<string, array{class-string<SshTransport|FileTransfer>, list<string>}>
     */
    public static function acceptedPins(): iterable
    {
        foreach (['console' => SshTransport::class, 'files' => FileTransfer::class] as $name => $session) {
            yield $name . ', as ssh-keygen prints it' => [$session, ['SSHD_ED25519_SHA256']];
            yield $name . ', hex' => [$session, ['SSHD_ED25519_HEX']];
            yield $name . ', the second of a list' => [$session, ['SSHD_RSA_SHA256', 'SSHD_ED25519_SHA256']];
        }
    }

    /**
     * @param class-string<SshTransport|FileTransfer> $session
     * @param list<string> $pins
     */
    #[DataProvider('acceptedPins')]
    public function testServerWithThePinnedKeyIsLoggedInTo(string $session, array $pins): void
    {
        $sshd = Sshd::settings();
        $options = new SshOptions(
            port: (int) $sshd['SSHD_PORT'],
            fingerprint: array_map(static fn (string $key): string => $sshd[$key], $pins),
        );

        $connected = $session::connect('127.0.0.1', $sshd['SSHD_USER'], $sshd['SSHD_PASS'], $options);

        self::assertTrue($connected->isOpen());
        $connected->close();
    }

    /** phpseclib checks an RSA signature along another path than an Ed25519 one. */
    public function testRsaHostKeyIsVerifiedToo(): void
    {
        $sshd = Sshd::settings();
        $options = new SshOptions(port: (int) $sshd['SSHD_RSA_PORT'], fingerprint: $sshd['SSHD_RSA_SHA256']);

        $transport = SshTransport::connect('127.0.0.1', $sshd['SSHD_USER'], $sshd['SSHD_PASS'], $options);

        self::assertTrue($transport->isOpen());
        $transport->close();
    }

    /**
     * phpseclib reconnects by itself (ping(), or a broken first packet of a login) and replays the login without the
     * check of the host key, so a session must have no way to open a second connection.
     */
    public function testSessionCannotReconnectPastTheCheck(): void
    {
        $sshd = Sshd::settings();
        $options = new SshOptions(port: (int) $sshd['SSHD_PORT'], fingerprint: $sshd['SSHD_ED25519_SHA256']);
        $before = Sshd::logSize();
        $ssh = Connector::open(PasswordFirstSsh2::class, '127.0.0.1', $sshd['SSHD_USER'], $sshd['SSHD_PASS'], $options);
        $ssh->disconnect();

        try {
            $reconnected = $ssh->ping();
        } catch (\RuntimeException) {
            $reconnected = false;
        }

        self::assertFalse($reconnected);
        // sshd logs a connection before it sends its banner: the one of open() is there, and a second one would be
        // too, whatever became of it
        self::assertSame(1, substr_count(Sshd::logFrom($before, 'Connection from '), 'Connection from '));
    }

    /** The key alone is public; only the signature shows that the server has its private half. */
    public function testServerThatCannotProveItHoldsThePinnedKeyGetsNoLogin(): void
    {
        $sshd = Sshd::settings();
        $options = new SshOptions(port: (int) $sshd['SSHD_PORT'], fingerprint: $sshd['SSHD_ED25519_SHA256']);
        UnprovenKeySsh::$loggedIn = false;

        try {
            Connector::open(UnprovenKeySsh::class, '127.0.0.1', $sshd['SSHD_USER'], $sshd['SSHD_PASS'], $options);
            self::fail('Connected without a verified signature');
        } catch (ConnectionException $e) {
            self::assertNotInstanceOf(HostKeyException::class, $e);
            self::assertStringContainsString('signature', $e->getMessage());
        }

        self::assertFalse(UnprovenKeySsh::$loggedIn);
    }
}
