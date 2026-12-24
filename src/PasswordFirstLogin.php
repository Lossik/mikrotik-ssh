<?php

declare(strict_types=1);

namespace Lossik\Mikrotik\Ssh;

/**
 * phpseclib asks for the method `none` before it sends the password. RouterOS 7 counts that refused request as a failed
 * login, so every login with the right password was one, and after about a dozen within half a minute the router
 * refused the next ones (measured on 7.26rc4, see README). Here the password goes first and `none` only after it was
 * refused: an account with an empty password still logs in with any password (RouterOS 7 refuses a wrong one over the
 * password method).
 *
 * SSH2::login() sends its `none` by calling sublogin() without a credential; login() itself stays in charge of what
 * it remembers for a reconnect.
 *
 * @internal
 */
trait PasswordFirstLogin
{
    /**
     * @param string $username
     * @param string|array<array<mixed>>|\phpseclib3\Crypt\Common\PrivateKey|\phpseclib3\System\SSH\Agent|null ...$args
     * @return bool
     */
    protected function sublogin($username, ...$args)
    {
        if ($args === []) {
            return false;
        }

        return parent::sublogin($username, ...$args) || ($this->isConnected() && parent::sublogin($username));
    }
}
