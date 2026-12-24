<?php

declare(strict_types=1);

namespace Lossik\Mikrotik\Ssh\Tests\Docker;

use phpseclib3\Net\SSH2;

/**
 * A session whose server sent a signature that does not verify, which phpseclib reports as `false`; OpenSSH cannot be
 * made to send one. It records whether it was asked to log in.
 */
final class UnprovenKeySsh extends SSH2
{
    public static bool $loggedIn = false;

    public function getServerPublicHostKey()
    {
        return false;
    }

    /**
     * @param string $username
     * @param mixed ...$args
     */
    public function login($username, ...$args)
    {
        self::$loggedIn = true;

        return true;
    }
}
