<?php

declare(strict_types=1);

namespace Lossik\Mikrotik\Ssh;

use phpseclib3\Net\SFTP;

/**
 * The file session: SFTP that logs in with the password first.
 *
 * @internal
 */
final class PasswordFirstSftp extends SFTP
{
    use PasswordFirstLogin;
}
