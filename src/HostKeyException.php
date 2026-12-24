<?php

declare(strict_types=1);

namespace Lossik\Mikrotik\Ssh;

use Lossik\DeviceCommunication\ConnectionException;

/**
 * The server proved to hold a host key that is not one of SshOptions::$fingerprints: somebody else answered, or the
 * router has another key (a new one, or one of another type). The user name and password were not sent to it.
 */
final class HostKeyException extends ConnectionException
{
    /**
     * @param string $fingerprint of the key the server sent, as `ssh-keygen -l` prints it ('SHA256:<base64>')
     */
    public function __construct(string $message, public readonly string $fingerprint)
    {
        parent::__construct($message);
    }
}
