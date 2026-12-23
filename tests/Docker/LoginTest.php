<?php

declare(strict_types=1);

namespace Lossik\Mikrotik\Ssh\Tests\Docker;

use Lossik\Mikrotik\Ssh\FileTransfer;
use Lossik\Mikrotik\Ssh\SshOptions;
use Lossik\Mikrotik\Ssh\SshTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Medium;
use PHPUnit\Framework\TestCase;

/**
 * What a login asks the server for, read from the log of the OpenSSH of tools/sshd/start.sh. RouterOS 7 counts a
 * refused request as a failed login, the SSH method `none` that clients send ahead of the password included, and after
 * about a dozen of them refuses further logins (see PasswordFirstLogin and the live LoginLimitLiveTest).
 */
#[Group('docker')]
#[Medium]
final class LoginTest extends TestCase
{
    /**
     * @return iterable<string, array{class-string<SshTransport|FileTransfer>}>
     */
    public static function sessions(): iterable
    {
        yield 'console' => [SshTransport::class];
        yield 'files' => [FileTransfer::class];
    }

    /**
     * @param class-string<SshTransport|FileTransfer> $session
     */
    #[DataProvider('sessions')]
    public function testLoginWithTheRightPasswordAsksForNothingElse(string $session): void
    {
        $sshd = Sshd::settings();
        $before = Sshd::logSize();

        $session::connect(
            '127.0.0.1',
            $sshd['SSHD_USER'],
            $sshd['SSHD_PASS'],
            new SshOptions(port: (int) $sshd['SSHD_PORT']),
        )->close();

        preg_match_all(
            '/userauth-request for user \S+ service \S+ method (\S+)/',
            Sshd::logFrom($before, 'Accepted password for ' . $sshd['SSHD_USER']),
            $requests,
        );
        self::assertSame(['password'], $requests[1]);
    }
}
