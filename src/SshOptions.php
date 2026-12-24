<?php

declare(strict_types=1);

namespace Lossik\Mikrotik\Ssh;

/**
 * Connection options of SshTransport and FileTransfer. All times are in seconds.
 */
final class SshOptions
{
    public const PORT = 22;

    /**
     * The accepted SHA-256 fingerprints of the router's host key, as `ssh-keygen -l` prints them
     * ('SHA256:<base64>'); null = the host key is not verified.
     *
     * @var non-empty-list<string>|null
     */
    public readonly ?array $fingerprints;

    /**
     * @param int $port the SSH port
     * @param float $connectTimeout one budget for opening the TCP connection and receiving the SSH banner together;
     *                              the key exchange and the login then get their own limit of ceil(connectTimeout)
     * @param float|null $responseTimeout how long to wait for the output of each console command the transport runs
     *                                    (SshTransport), or for the reply to one SFTP request (FileTransfer); null
     *                                    = no limit. One execute() may run several console commands (the version
     *                                    query once per connection, the print, one retry without the proplist, one
     *                                    query per missing flag), each with the full limit, so it is not a limit of
     *                                    the whole execute(). 60 s by default: the RouterOS CLI answers within a
     *                                    fraction of a second, so the limit only guards against a device that went
     *                                    silent; raise it for commands that run long
     * @param string $charset SshTransport only: the charset of the text on the device. 'UTF-8' passes the bytes
     *                        unchanged; any other ASCII-compatible single-byte charset (e.g. 'windows-1250', the
     *                        default of 2.x) converts every value of a command and the whole output of it with iconv,
     *                        like ApiOptions::charset. FileTransfer ignores it: file names and contents are bytes
     * @param string|list<string>|null $fingerprint the SHA-256 fingerprint of the router's host key, or a list of
     *                                              accepted ones: 'SHA256:<base64>' as `ssh-keygen -l` prints it,
     *                                              or 64 hex digits. Any other key is refused before the user name
     *                                              and password are sent (HostKeyException). null = the host key is
     *                                              NOT verified: whoever is on the path can pose as the router
     * @throws \InvalidArgumentException $fingerprint is an empty list or holds something else than a fingerprint
     */
    public function __construct(
        public readonly int $port = self::PORT,
        public readonly float $connectTimeout = 10.0,
        public readonly ?float $responseTimeout = 60.0,
        public readonly string $charset = 'UTF-8',
        string|array|null $fingerprint = null,
    ) {
        $this->fingerprints = $fingerprint === null ? null : self::fingerprints((array) $fingerprint);
    }

    /**
     * @param array<mixed> $given
     * @return non-empty-list<string>
     */
    private static function fingerprints(array $given): array
    {
        $fingerprints = [];
        foreach ($given as $value) {
            $hash = null;
            if (is_string($value) && preg_match('/^SHA256:([A-Za-z0-9+\/]{43})=?$/D', $value, $match) === 1) {
                $hash = (string) base64_decode($match[1] . '=', true);
            } elseif (is_string($value) && preg_match('/^[0-9A-Fa-f]{64}$/D', $value) === 1) {
                $hash = (string) hex2bin($value);
            }
            if ($hash === null) {
                throw new \InvalidArgumentException(
                    'A host key fingerprint is "SHA256:<base64>" (ssh-keygen -l) or the 64 hex digits of the SHA-256',
                );
            }
            $fingerprints[] = 'SHA256:' . rtrim(base64_encode($hash), '=');
        }
        if ($fingerprints === []) {
            throw new \InvalidArgumentException('The list of host key fingerprints is empty');
        }

        return $fingerprints;
    }
}
