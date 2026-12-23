<?php

declare(strict_types=1);

namespace Lossik\Mikrotik\Ssh\Tests\Live;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Large;

/**
 * RouterOS 7 refuses further logins for a while once about a dozen of them failed within half a minute (measured on
 * 7.26rc4: the eleventh), so a login that succeeds must not count as one. Large: twenty logins take 6-30 s on an
 * emulated router.
 */
#[Group('live')]
#[Large]
final class LoginLimitLiveTest extends LiveTestCase
{
    public function testTwentyNewConnectionsInARowAllLogIn(): void
    {
        for ($login = 1; $login <= 20; $login++) {
            $transport = $this->env->connect();

            self::assertTrue($transport->isOpen(), 'login ' . $login);
            // closed at once: the router's SSH service takes 20 sessions at a time, and the shared one is open
            $transport->close();
        }
    }
}
