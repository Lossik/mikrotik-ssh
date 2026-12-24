<?php

declare(strict_types=1);

namespace Lossik\Mikrotik\Ssh\Tests\Docker;

use PHPUnit\Framework\Assert;

/**
 * The OpenSSH server started by tools/sshd/start.sh in the same container. The settings come from .cache/sshd/env; a
 * missing file is a failure, not a skip: a docker run that tests nothing must not look green.
 */
final class Sshd
{
    private const ENV_FILE = __DIR__ . '/../../.cache/sshd/env';

    private const LOG_FILE = __DIR__ . '/../../.cache/sshd/sshd.log';

    private const KEYS = [
        'SSHD_HOST',
        'SSHD_PORT',
        'SSHD_RSA_PORT',
        'SSHD_USER',
        'SSHD_PASS',
        'SSHD_SILENT_USER',
        'SSHD_SILENT_PASS',
        'SSHD_ED25519_SHA256',
        'SSHD_ED25519_HEX',
        'SSHD_RSA_SHA256',
    ];

    /**
     * @return array{
     *     SSHD_HOST: string,
     *     SSHD_PORT: string,
     *     SSHD_RSA_PORT: string,
     *     SSHD_USER: string,
     *     SSHD_PASS: string,
     *     SSHD_SILENT_USER: string,
     *     SSHD_SILENT_PASS: string,
     *     SSHD_ED25519_SHA256: string,
     *     SSHD_ED25519_HEX: string,
     *     SSHD_RSA_SHA256: string,
     * }
     */
    public static function settings(): array
    {
        $file = is_file(self::ENV_FILE) ? parse_ini_file(self::ENV_FILE, false, INI_SCANNER_RAW) : false;
        $values = [];
        foreach (self::KEYS as $key) {
            $value = is_array($file) ? ($file[$key] ?? null) : null;
            if (!is_string($value) || $value === '') {
                Assert::fail('.cache/sshd/env is missing or incomplete; run bash tools/sshd/start.sh first');
            }
            $values[$key] = $value;
        }

        return [
            'SSHD_HOST' => $values['SSHD_HOST'],
            'SSHD_PORT' => $values['SSHD_PORT'],
            'SSHD_RSA_PORT' => $values['SSHD_RSA_PORT'],
            'SSHD_USER' => $values['SSHD_USER'],
            'SSHD_PASS' => $values['SSHD_PASS'],
            'SSHD_SILENT_USER' => $values['SSHD_SILENT_USER'],
            'SSHD_SILENT_PASS' => $values['SSHD_SILENT_PASS'],
            'SSHD_ED25519_SHA256' => $values['SSHD_ED25519_SHA256'],
            'SSHD_ED25519_HEX' => $values['SSHD_ED25519_HEX'],
            'SSHD_RSA_SHA256' => $values['SSHD_RSA_SHA256'],
        ];
    }

    /** How long the log of sshd is now: what a test does next is logged after it. */
    public static function logSize(): int
    {
        clearstatcache();
        if (!is_file(self::LOG_FILE)) {
            Assert::fail('.cache/sshd/sshd.log is missing; run bash tools/sshd/start.sh first');
        }

        return (int) filesize(self::LOG_FILE);
    }

    /** The log of sshd from $offset on, as soon as it holds $needle (sshd writes it on its own time). */
    public static function logFrom(int $offset, string $needle): string
    {
        $deadline = hrtime(true) + 5_000_000_000;
        do {
            $log = (string) file_get_contents(self::LOG_FILE, false, null, $offset);
            if (str_contains($log, $needle)) {
                return $log;
            }
            usleep(20_000);
        } while (hrtime(true) < $deadline);
        Assert::fail(sprintf('sshd did not log "%s":\n%s', $needle, $log));
    }

    /**
     * The log from $offset on, once it holds the end of the first connection accepted after it: everything that
     * connection asked of sshd is in there.
     */
    public static function logOfClosedConnection(int $offset): string
    {
        $log = self::logFrom($offset, 'Connection from ');
        if (preg_match('/Connection from 127\.0\.0\.1 port (\d+)/', $log, $match) !== 1) {
            Assert::fail('sshd did not log the port of the connection: ' . $log);
        }

        return self::logFrom($offset, 'disconnect from 127.0.0.1 port ' . $match[1] . ':');
    }

    /**
     * @param resource $server
     */
    public static function port($server): int
    {
        $name = (string) stream_socket_get_name($server, false);

        return (int) substr($name, strrpos($name, ':') + 1);
    }
}
