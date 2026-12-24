<?php

declare(strict_types=1);

namespace Lossik\Mikrotik\Ssh;

use phpseclib3\Net\SSH2;

/**
 * The console session: SSH2 that logs in with the password first.
 *
 * @internal
 */
final class PasswordFirstSsh2 extends SSH2
{
    use PasswordFirstLogin;
}
