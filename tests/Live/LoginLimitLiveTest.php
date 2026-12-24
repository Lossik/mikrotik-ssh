<?php

declare(strict_types=1);

namespace Lossik\Mikrotik\Ssh\Tests\Live;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Large;

/**
 * RouterOS 7 refuses further logins for a while once about a dozen of them failed within half a minute (measured on
 * 7.26rc4: the twelfth login through `none` was refused), so a login that succeeds must not count as one. Large:
 * sixteen logins take 5-40 s on an emulated router. The limit counts within half a minute, so on a router slower than
 * about 2.5 s per login this test cannot fail for it; tests/Docker/LoginTest checks the same without a router's speed.
 */
#[Group('live')]
#[Large]
final class LoginLimitLiveTest extends LiveTestCase
{
    public function testSixteenNewConnectionsInARowAllLogIn(): void
    {
        for ($login = 1; $login <= 16; $login++) {
            $transport = $this->env->connect();

            self::assertTrue($transport->isOpen(), 'login ' . $login);
            // closed at once: the router's SSH service takes 20 sessions at a time, and the shared one is open
            $transport->close();
        }
    }
}
